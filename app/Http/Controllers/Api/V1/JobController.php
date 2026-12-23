<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\JobStatus;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\CustomerProduct;
use App\Models\JobPart;
use App\Models\JobVisit;
use App\Models\ServiceJob;
use App\Models\User;
use App\Services\EnquiryService;
use App\Services\JobService;
use App\Services\Reports\LocationAnalysis;
use App\Support\Money;
use App\Support\QrCode;
use App\Support\TenantContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class JobController extends Controller
{
    public function __construct(private JobService $jobs) {}

    public function index(Request $request): JsonResponse
    {
        $query = $this->filtered($request)
            ->withExists('visits')
            // For the list's part badge on part pending jobs. Returned and cancelled parts aren't coming, so they don't count.
            ->withCount(['parts' => fn ($q) => $q->whereNotIn('status', JobPart::CLOSED), 'parts as parts_to_order_count' => fn ($q) => $q->where('status', 'to_order'),
                'parts as parts_waiting_count' => fn ($q) => $q->whereNotIn('status', ['received', ...JobPart::CLOSED])])
            ->with([
                'customer:id,name,phone,alt_phone,address,city,pincode,lat,lng', 'technician:id,name', 'branch:id,name', 'serviceLocation:id,name',
                'complaintType:id,name', 'customerProduct:id,product_id,model_no,brand_id,category_id,serial_no,purchase_date,warranty_type,warranty_expiry', 'customerProduct.product:id,model_name,brand_id',
                'customerProduct.product.brand:id,name', 'customerProduct.brand:id,name', 'customerProduct.category:id,name',
                'review', // a portal rating counts as the customer's feedback in the list's badge
            ]);

        $sort = $request->string('sort')->toString();
        match ($sort) {
            'scheduled' => $query->orderByRaw('scheduled_at IS NULL')->orderBy('scheduled_at'),
            // The technician's "All" list: jobs still to work on first (by visit date), completed and cancelled after.
            'work' => $query->orderByRaw("status IN ('completed', 'cancelled')")->orderByRaw('scheduled_at IS NULL')->orderBy('scheduled_at')->latest('id'),
            'oldest' => $query->oldest('id'),
            'priority' => $query->orderByRaw("FIELD(priority, 'high', 'medium', 'low')")->latest('id'),
            default => $query->latest('id'),
        };

        return $this->paginated($query->paginate($this->perPage($request)), function (ServiceJob $job) {
            $job->customerProduct?->setAttribute('under_warranty', $job->customerProduct->isUnderWarranty());

            return $job;
        });
    }

    /** Status counters (technician dashboard FR-3.1 and board header). */
    public function counts(Request $request): JsonResponse
    {
        $counts = $this->filtered($request, ignoreStatus: true)
            ->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return $this->ok(collect(JobStatus::cases())->mapWithKeys(fn ($s) => [$s->value => (int) ($counts[$s->value] ?? 0)]));
    }

    /** How many jobs each one-click filter would show, within the other filters in use. */
    public function quickCounts(Request $request): JsonResponse
    {
        $tz = app(TenantContext::class)->tenant()->timezone;

        return $this->ok(collect(['unassigned', 'overdue', 'today', 'high', 'aged', 'no_location', 'feedback_pending', 'part_to_order'])->mapWithKeys(
            fn ($name) => [$name => $this->filtered($request, ignoreStatus: true, ignoreQuick: true)->quick($name, $tz)->count()]
        ));
    }

    /** Service-location allocation and analysis for a period (default: this month). */
    public function locationAnalysis(Request $request, LocationAnalysis $analysis): JsonResponse
    {
        abort_if($request->user()->isTechnician(), 403);
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'branch_id' => ['nullable', 'integer'],
        ]);
        $tz = app(TenantContext::class)->tenant()->timezone;
        $from = $request->filled('from') ? $request->date('from', null, $tz)->startOfDay() : now($tz)->startOfMonth();
        $to = ($request->filled('to') ? $request->date('to', null, $tz) : now($tz))->endOfDay();

        $branchId = $request->integer('branch_id') ?: null;
        $from->utc();
        $to->utc();

        return $this->ok($analysis->report($tz, $branchId, $from, $to, $request->user()->can('invoices.view'))
            + ['aged_days' => ServiceJob::agedDays(), 'trend' => $analysis->trend($tz, $branchId, $from, $to)]);
    }

    /** Calendar view: jobs scheduled within a date range. */
    public function calendar(Request $request): JsonResponse
    {
        $request->validate(['from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from']]);
        $tz = app(TenantContext::class)->tenant()->timezone;
        $from = $request->date('from', null, $tz)->startOfDay()->utc();
        $to = $request->date('to', null, $tz)->endOfDay()->utc();
        abort_if($from->diffInDays($to) > 62, 422, 'Range too large.');

        $jobs = $this->filtered($request)
            ->whereBetween('scheduled_at', [$from, $to])
            ->with(['customer:id,name', 'technician:id,name'])
            ->orderBy('scheduled_at')
            ->limit(1000)
            ->get(['id', 'crm_call_id', 'status', 'priority', 'scheduled_at', 'customer_id', 'assigned_technician_id']);

        return $this->ok($jobs);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(), self::EXTERNAL_CALL_ID_MESSAGES);
        $this->assertProductBelongsToCustomer($data);
        $autoAssign = (bool) ($data['auto_assign'] ?? false);
        unset($data['auto_assign']);
        if ($autoAssign) {
            unset($data['assigned_technician_id']);
        }
        // Booked from an enquiry: that enquiry is converted to this job.
        $enquiryId = $request->validate(['enquiry_id' => ['nullable', 'integer', Rule::exists('enquiries', 'id')->where('tenant_id', app(TenantContext::class)->id())]])['enquiry_id'] ?? null;
        $job = $this->jobs->create($data, $request->user());
        if ($enquiryId) {
            app(EnquiryService::class)->jobCreated((int) $enquiryId, $job, $request->user());
        }

        $message = "Job {$job->crm_call_id} created.";
        $meta = [];
        if ($autoAssign) {
            $meta['auto_assign'] = $result = $this->jobs->autoAssign($job, $request->user());
            $message = $result['assigned']
                ? "Job {$job->crm_call_id} created and auto-assigned to {$result['technician']['name']}."
                : "Job {$job->crm_call_id} created but not assigned: {$result['reason']}";
        }

        return $this->ok($job->fresh()->load(['customer:id,name,phone', 'technician:id,name', 'serviceLocation:id,name']), $message, 201, $meta);
    }

    /** Printable job card (A4 PDF): what to do, for whom, on which unit – with space for work done and signatures. */
    public function jobCard(Request $request, int $id): Response
    {
        $job = ServiceJob::with([
            'customer', 'branch:id,name', 'serviceLocation:id,name', 'complaintType:id,name', 'complaintSummary:id,name',
            'customerProduct.product.brand:id,name', 'customerProduct.product.category:id,name', 'customerProduct.dealer:id,name',
            'customerProduct.brand:id,name', 'customerProduct.category:id,name',
            'technician:id,name,phone', 'creator:id,name', 'visits.technician:id,name', 'visits.actionTaken:id,name',
            'visits.inventoryUsage.item:id,code,name,unit_of_measure', 'invoices:id,job_id,invoice_number,total_amount,paid_amount,balance_amount',
        ])->findOrFail($id);
        $this->authorizeView($request->user(), $job);

        $tenant = app(TenantContext::class)->tenant();
        $logo = $tenant->logo_path && Storage::disk('private')->exists($tenant->logo_path)
            ? 'data:image/png;base64,'.base64_encode(Storage::disk('private')->get($tenant->logo_path)) : null;

        // Scan to track: opens the company's customer portal.
        $trackUrl = rtrim((string) config('app.frontend_url'), '/').'/portal/'.$tenant->slug;

        return Pdf::loadView('pdf.job-card', [
            'job' => $job,
            'tenant' => $tenant,
            'logo' => $logo,
            'qr' => QrCode::pngDataUri($trackUrl, 3),
            'tz' => $tenant->timezone,
            'money' => fn (int $v) => Money::format($v, $tenant->currency),
        ])->setPaper('a4')->stream("JobCard-{$job->crm_call_id}.pdf");
    }

    /** FR-5.3 full job context. */
    public function show(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        // by_office: the office made or edited it, so a visit's charges go on another bill.
        $bill = fn ($q) => $q->withExists('items as by_office')->with('payments.collector:id,name', 'items:id,invoice_id,type,item_id,description,hsn_code,quantity,unit_price,gst_rate,total');
        $job = ServiceJob::with([
            // A technician's timeline holds what they did, plus the notes the office wrote for them. The office's own
            // activity (assigning, edits, parts, photos…) and other technicians' entries stay with the office.
            'statusHistory' => fn ($q) => $q->when($user->isTechnician(), fn ($q) => $q->where(fn ($w) => $w->where('changed_by', $user->id)
                ->orWhere(fn ($n) => $n->where('status', 'note')->whereHas('user', fn ($u) => $u->where('role', '!=', Role::Technician->value))))),
            'customer', 'branch:id,name', 'serviceLocation:id,name', 'complaintType:id,name', 'complaintSummary:id,name',
            'customerProduct.product.brand:id,name', 'customerProduct.product.category:id,name', 'customerProduct.dealer:id,name', 'customerProduct.brand:id,name', 'customerProduct.category:id,name',
            'technician:id,name,phone', 'creator:id,name', 'cancelRequester:id,name', 'feedbackTaker:id,name',
            'visits.technician:id,name', 'visits.actionTaken:id,name', 'visits.assistedStaff:id,name',
            'visits.inventoryUsage.item:id,code,name,type,unit_of_measure', 'visits.charges',
            'images', 'voiceNotes.uploader:id,name', 'statusHistory.user:id,name', 'parts',
            'invoice' => $bill, 'invoices' => $bill, 'review', 'parent:id,crm_call_id,status', 'followUps:id,parent_job_id,crm_call_id,status,scheduled_at',
        ])->findOrFail($id);

        $this->authorizeView($request->user(), $job);
        $job->customerProduct?->setAttribute('under_warranty', $job->customerProduct->isUnderWarranty());

        return $this->ok($job);
    }

    /** Loaded when the technician asks to see them, not with every job they open. */
    public function previousServicesList(Request $request, int $id): JsonResponse
    {
        $job = ServiceJob::findOrFail($id);
        $this->authorizeView($request->user(), $job);

        return $this->ok($this->previousServices($job));
    }

    /**
     * Earlier finished visits for the same product (or, with no product, the same customer) on other jobs,
     * so whoever opens the job can see what was done last time.
     */
    private function previousServices(ServiceJob $job): array
    {
        return JobVisit::query()
            ->whereIn('status', ['completed', 'pending', 'part_pending'])
            ->whereHas('job', fn ($q) => $q->whereKeyNot($job->id)->where('customer_id', $job->customer_id)
                ->when($job->customer_product_id, fn ($q) => $q->where('customer_product_id', $job->customer_product_id)))
            ->with(['job:id,crm_call_id,complaint_type_id', 'job.complaintType:id,name', 'technician:id,name', 'actionTaken:id,name'])
            ->latest('start_time')->limit(3)
            ->get()
            ->map(fn (JobVisit $v) => [
                'job_id' => $v->job_id,
                'crm_call_id' => $v->job?->crm_call_id,
                'date' => $v->start_time,
                'status' => $v->status,
                'complaint' => $v->job?->complaintType?->name,
                'action_taken' => $v->actionTaken?->name,
                'summary' => $v->service_summary,
                'technician' => $v->technician?->name,
                'total_charge' => $v->total_charge,
            ])->all();
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $job = ServiceJob::findOrFail($id);
        // A completed job's details (serial, model, dates, notes) are corrected in place, with a reason; reopening is for more work.
        $correcting = $job->status === JobStatus::Completed;
        if ($job->status->isFinal() && ! $correcting) {
            throw ValidationException::withMessages(['status' => 'Closed jobs cannot be edited.']);
        }
        $rules = collect($this->rules())->except(['customer_id', 'assigned_technician_id', 'auto_assign'])
            ->map(fn ($rules) => array_map(fn ($r) => $r === 'required' ? 'sometimes' : $r, $rules))->all();
        // The External CRM call ID can be added or corrected (e.g. the brand's number arrived after the job was logged).
        // The job's own number (crm_call_id) never changes.
        $rules['external_call_id'] = ['sometimes', ...$this->externalCallIdRules($job->id)];
        if ($correcting) {
            $rules['reason'] = ['required', 'string', 'max:400'];
        }
        $data = $request->validate($rules, self::EXTERNAL_CALL_ID_MESSAGES + ['reason.required' => 'Say why the completed job is being edited.']);
        $reason = Arr::pull($data, 'reason');
        if (array_key_exists('scheduled_at', $data) && blank($data['scheduled_at']) && $job->assigned_technician_id && ! $job->status->isFinal()) {
            throw ValidationException::withMessages(['scheduled_at' => 'A job with a technician needs a visit date. Remove the technician first to clear it.']);
        }
        $data['customer_id'] = $job->customer_id;
        $this->assertProductBelongsToCustomer($data);
        unset($data['customer_id']);
        DB::transaction(function () use ($job, $data, $reason, $request) {
            $job->update($data);
            if ($reason) {
                $this->jobs->history($job, $job->status, $request->user()->id, "Edited after completion: $reason");
            }
        });

        return $this->ok($job, 'Job updated.');
    }

    /** The office sets a job's status itself (Settings → Preferences → Jobs), saying why. */
    public function setStatus(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['open', 'pending', 'part_pending', 'completed', 'cancelled'])],
            'reason' => ['required', 'string', 'max:400'],
        ], ['reason.required' => 'Say why the status is being changed.']);
        $job = $this->jobs->setStatus(ServiceJob::findOrFail($id), JobStatus::from($data['status']), $data['reason'], $request->user());

        return $this->ok($job, 'Job is now '.str_replace('_', ' ', $job->status->value).'.');
    }

    /** Assign an existing job to the least-loaded technician for its location. */
    public function autoAssign(Request $request, int $id): JsonResponse
    {
        $job = ServiceJob::findOrFail($id);
        $result = $this->jobs->autoAssign($job, $request->user());
        if (! $result['assigned']) {
            throw ValidationException::withMessages(['technician' => $result['reason']]);
        }

        return $this->ok($job->fresh()->load('technician:id,name'), "Auto-assigned to {$result['technician']['name']} ({$result['open_jobs']} open jobs).", 200, ['auto_assign' => $result]);
    }

    public function assign(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'technician_id' => ['required', 'integer'],
            'scheduled_at' => ['nullable', 'date'],
        ]);
        $job = $this->jobs->assign(ServiceJob::findOrFail($id), $data['technician_id'], $data['scheduled_at'] ?? null, $request->user());

        return $this->ok($job->load('technician:id,name'), 'Technician assigned.');
    }

    public function unassign(Request $request, int $id): JsonResponse
    {
        $job = $this->jobs->unassign(ServiceJob::findOrFail($id), $request->user());

        return $this->ok($job->load('technician:id,name'), 'Technician removed from the job.');
    }

    public function reschedule(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'scheduled_at' => ['required', 'date'],
            'reason' => ['nullable', 'string', 'max:300'],
        ]);
        $job = $this->jobs->reschedule(ServiceJob::findOrFail($id), $data['scheduled_at'], $data['reason'] ?? null, $request->user());

        return $this->ok($job, 'Job rescheduled.');
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']], ['reason.required' => 'Write the reason for cancelling.']);
        $job = $this->jobs->cancel(ServiceJob::findOrFail($id), $data['reason'], $request->user());

        return $this->ok($job, 'Job cancelled.');
    }

    public function approveCancel(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']], ['reason.required' => 'Write the reason for cancelling.']);
        $job = $this->jobs->approveCancel(ServiceJob::findOrFail($id), $data['reason'], $request->user());

        return $this->ok($job, 'Job cancelled.');
    }

    public function rejectCancel(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']], ['note.required' => 'Tell the technician why the job stays open.']);
        $job = $this->jobs->rejectCancel(ServiceJob::findOrFail($id), $data['note'], $request->user());

        return $this->ok($job, 'Cancellation rejected. The job stays open.');
    }

    public function approveResume(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $job = $this->jobs->approveResume(ServiceJob::findOrFail($id), $request->user(), $data['note'] ?? null);

        return $this->ok($job, 'Approved. The technician can start the job again.');
    }

    public function rejectResume(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']], ['note.required' => 'Tell the technician why not yet.']);
        $job = $this->jobs->rejectResume(ServiceJob::findOrFail($id), $data['note'], $request->user());

        return $this->ok($job, 'Not approved. The technician has been told.');
    }

    public function partPending(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']], ['note.required' => 'Say which part the job is waiting for.']);
        $job = $this->jobs->markPartPending(ServiceJob::findOrFail($id), $data['note'], $request->user());

        return $this->ok($job, 'Job marked as part pending.');
    }

    /** Reopening a completed job needs the user's own password: it changes a closed record. */
    public function reopen(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in([JobStatus::PartPending->value, JobStatus::Pending->value])],
            'note' => ['required', 'string', 'max:500'],
            'password' => ['required', 'string', 'current_password'],
        ], ['password.current_password' => 'That is not your password.', 'note.required' => 'Say why the job is being reopened.']);
        $job = ServiceJob::findOrFail($id);
        $this->authorizeView($request->user(), $job);
        $job = $this->jobs->reopen($job, JobStatus::from($data['status']), $data['note'], $request->user());

        return $this->ok($job, 'Job reopened as '.str_replace('_', ' ', $job->status->value).'.');
    }

    public function partReceived(Request $request, int $id): JsonResponse
    {
        $job = $this->jobs->partReceived(ServiceJob::findOrFail($id), $request->user());

        return $this->ok($job, 'Part received. The job is ready for a visit.');
    }

    /**
     * The customer's feedback on a completed job. The technician enters the Customer Satisfaction Code;
     * The technician enters the satisfaction code on site during visit completion; the office then
     * contacts the customer, records their feedback here and marks it as collected.
     * Only then the job hides from the technician's app.
     */
    public function feedback(Request $request, int $id): JsonResponse
    {
        $job = ServiceJob::findOrFail($id);
        $user = $request->user();
        $this->authorizeView($user, $job);
        abort_unless($user->can('jobs.manage'), 403);
        $data = $request->validate([
            'customer_satisfaction_code' => ['nullable', 'string', 'max:50'],
            'note' => ['nullable', 'string', 'max:500'],
            // The brand's complaint number is often what the office is chasing while taking feedback, so it can be set here too.
            'external_call_id' => ['sometimes', ...$this->externalCallIdRules($job->id)],
        ], self::EXTERNAL_CALL_ID_MESSAGES);
        if ($job->status !== JobStatus::Completed) {
            throw ValidationException::withMessages(['customer_satisfaction_code' => 'Feedback is taken once the job is completed.']);
        }
        $externalChanged = array_key_exists('external_call_id', $data) && $data['external_call_id'] !== $job->external_call_id;
        if ($externalChanged) {
            $job->external_call_id = $data['external_call_id'];
        }

        $code = trim((string) ($data['customer_satisfaction_code'] ?? ''));
        if ($code !== '') {
            $job->customer_satisfaction_code = $code;
        }
        $job->feedback_taken_at ??= now();
        $job->feedback_taken_by ??= $user->id;
        $job->feedback_note = trim((string) ($data['note'] ?? '')) ?: $job->feedback_note;
        $job->save();
        $this->jobs->addNote($job, 'Customer feedback collected'.($code !== '' ? " · code {$code}" : '').(! empty($data['note']) ? " – {$data['note']}" : '').($externalChanged ? ' · External CRM call ID '.($job->external_call_id ?: 'removed') : '').'.', $user);

        return $this->ok($job->load('feedbackTaker:id,name'), 'Feedback saved.');
    }

    /** The job's photos in one ZIP file, no sub-folders: each file is named after its photo section. Signatures are left out. */
    public function photosZip(Request $request, int $id): BinaryFileResponse
    {
        $job = ServiceJob::with(['images' => fn ($q) => $q->where('type', '!=', 'signature')->orderBy('id')])->findOrFail($id);
        $this->authorizeView($request->user(), $job);
        abort_if($job->images->isEmpty(), 404, 'This job has no photos yet.');
        abort_unless(class_exists(\ZipArchive::class), 501, 'ZIP downloads are not available on this server.');

        $tenant = app(TenantContext::class)->tenant();
        $labels = array_column($tenant->photoTypes(), 'label', 'key') + $tenant->setting('photo_labels', []);
        $disk = Storage::disk('private');
        $dir = storage_path('app/tmp');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $path = $dir.'/photos-'.$job->id.'-'.bin2hex(random_bytes(6)).'.zip';
        $zip = new \ZipArchive;
        abort_unless($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true, 500, 'The ZIP file could not be created.');
        $counter = [];
        foreach ($job->images as $image) {
            if (! $disk->exists($image->file_path)) {
                continue;
            }
            $section = preg_replace('/[^A-Za-z0-9 _-]+/', '', (string) ($labels[$image->type] ?? $image->type)) ?: 'Photos';
            $n = $counter[$section] = ($counter[$section] ?? 0) + 1;
            $ext = strtolower(pathinfo($image->file_path, PATHINFO_EXTENSION)) ?: 'jpg';
            $file = sprintf('%s-%02d.%s', $section, $n, $ext);
            $zip->addFromString($file, $disk->get($image->file_path));
            // Photos are already compressed: storing them as they are keeps the download quick.
            $zip->setCompressionName($file, \ZipArchive::CM_STORE);
        }
        $added = $zip->numFiles;
        $zip->close();
        if (! $added) {
            @unlink($path);
            abort(404, 'The photo files are no longer on the server.');
        }
        $name = 'Photos-'.preg_replace('/[^A-Za-z0-9_-]+/', '-', $job->crm_call_id).'.zip';

        return response()->download($path, $name, ['Content-Type' => 'application/zip'])->deleteFileAfterSend(true);
    }

    /**
     * The office adds a photo to the job: the technician forgot it, or the customer had the document only later.
     * Allowed in any status, completed included. The job's activity records who added it.
     */
    public function addPhoto(Request $request, int $id): JsonResponse
    {
        $job = ServiceJob::findOrFail($id);
        $tenant = app(TenantContext::class)->tenant();
        $data = $request->validate([
            'type' => ['required', Rule::in($tenant->acceptedPhotoTypes())],
            'image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:25600', 'dimensions:max_width=12000,max_height=12000'],
        ], [
            'type.in' => 'Pick the photo section.',
            'image.max' => 'The photo is too large (over 25 MB).',
            'image.mimes' => 'Add a JPG, PNG or WebP photo.',
            'image.image' => 'Add a JPG, PNG or WebP photo.',
        ]);
        if ($job->images()->where('type', '!=', 'signature')->count() >= self::MAX_JOB_PHOTOS) {
            throw ValidationException::withMessages(['image' => 'This job already has '.self::MAX_JOB_PHOTOS.' photos. Remove one first.']);
        }
        $image = DB::transaction(function () use ($job, $data, $request) {
            $image = app(\App\Services\VisitService::class)->addOfficeImage($job, $data['type'], $data['image'], $request->user());
            $this->jobs->history($job, $job->status, $request->user()->id, 'Photo added from the office: '.$this->photoLabel($data['type']));

            return $image;
        });

        return $this->created($image, 'Photo added.');
    }

    public function removePhoto(Request $request, int $id, int $imageId): JsonResponse
    {
        $job = ServiceJob::findOrFail($id);
        $image = $job->images()->findOrFail($imageId);
        DB::transaction(function () use ($job, $image, $request) {
            app(\App\Services\VisitService::class)->removeOfficeImage($image);
            $this->jobs->history($job, $job->status, $request->user()->id, 'Photo removed from the office: '.$this->photoLabel($image->type));
        });

        return $this->ok(null, 'Photo removed.');
    }

    /** Enough for every visit of a long job, small enough that the ZIP download stays quick. */
    private const MAX_JOB_PHOTOS = 60;

    private function photoLabel(string $type): string
    {
        $tenant = app(TenantContext::class)->tenant();
        $labels = array_column($tenant->photoTypes(), 'label', 'key') + $tenant->setting('photo_labels', []);

        return (string) ($labels[$type] ?? ucfirst(str_replace('_', ' ', $type)));
    }

    /** FR-5.6 reminder / 2nd service call. */
    /** Adds an update to the job's timeline: its technician, or anyone in the office who manages jobs. */
    public function addNote(Request $request, int $id): JsonResponse
    {
        $job = ServiceJob::findOrFail($id);
        $this->authorizeView($request->user(), $job);
        abort_unless($request->user()->isTechnician() || $request->user()->can('jobs.manage'), 403);
        $data = $request->validate(['note' => ['required', 'string', 'max:500']], ['note.required' => 'Write the update first.']);

        return $this->created($this->jobs->addNote($job, trim($data['note']), $request->user()), 'Update added.');
    }

    public function followUp(Request $request, int $id): JsonResponse
    {
        $parent = ServiceJob::findOrFail($id);
        $data = $request->validate([
            'scheduled_at' => ['nullable', 'date'],
            'complaint_details' => ['nullable', 'string', 'max:2000'],
            'assigned_technician_id' => ['nullable', 'integer'],
            'priority' => ['nullable', Rule::in(['low', 'medium', 'high'])],
        ]);
        $job = $this->jobs->createFollowUp($parent, $data, $request->user());

        return $this->created($job, "Follow-up {$job->crm_call_id} created.");
    }

    private function filtered(Request $request, bool $ignoreStatus = false, bool $ignoreQuick = false): Builder
    {
        $user = $request->user();
        $tz = app(TenantContext::class)->tenant()->timezone;

        return ServiceJob::query()
            ->when($user->isTechnician(), fn ($q) => $q->where('assigned_technician_id', $user->id)->closedRecently())
            ->when(! $ignoreStatus && $request->filled('status'), fn ($q) => $q->whereIn('status', explode(',', $request->string('status'))))
            ->when($request->filled('technician_id'), fn ($q) => $request->input('technician_id') === 'unassigned'
                ? $q->whereNull('assigned_technician_id')
                : $q->where('assigned_technician_id', $request->integer('technician_id')))
            ->when($request->filled('branch_id'), fn ($q) => $q->where('branch_id', $request->integer('branch_id')))
            ->when($request->filled('service_location_id'), fn ($q) => $request->input('service_location_id') === 'none'
                ? $q->whereNull('service_location_id')
                : $q->where('service_location_id', $request->integer('service_location_id')))
            ->when($request->filled('call_type'), fn ($q) => $q->where('call_type', $request->string('call_type')))
            ->when($request->filled('priority'), fn ($q) => $q->where('priority', $request->string('priority')))
            ->when($request->filled('complaint_type_id'), fn ($q) => $q->where('complaint_type_id', $request->integer('complaint_type_id')))
            ->when($request->filled('brand_id'), fn ($q) => $q->whereHas('customerProduct', fn ($p) => $p->where('brand_id', $request->integer('brand_id'))))
            ->when($request->filled('customer_id'), fn ($q) => $q->where('customer_id', $request->integer('customer_id')))
            // "under": the unit is covered today. "out": its cover has ended or it is marked out of warranty.
            ->when($request->input('warranty') === 'under', fn ($q) => $q->whereHas('customerProduct', fn ($p) => $p->underWarranty(now($tz)->toDateString())))
            ->when($request->input('warranty') === 'out', fn ($q) => $q->whereHas('customerProduct', fn ($p) => $p->outOfWarranty(now($tz)->toDateString())))
            ->when($request->filled('from'), fn ($q) => $q->where('created_at', '>=', $request->date('from', null, $tz)->startOfDay()->utc()))
            ->when($request->filled('to'), fn ($q) => $q->where('created_at', '<=', $request->date('to', null, $tz)->endOfDay()->utc()))
            // Technicians asking to go back to a job they left pending (Manager app approvals).
            ->when($request->boolean('resume_requested'), fn ($q) => $q->whereNotNull('resume_requested_at'))
            ->when($request->boolean('today'), fn ($q) => $q->whereBetween('scheduled_at', [now($tz)->startOfDay()->utc(), now($tz)->endOfDay()->utc()]))
            // Same rule as the dashboard's "overdue" count: still open, visit date before today.
            ->when($request->boolean('overdue'), fn ($q) => $q->whereIn('status', ['open', 'pending'])->where('scheduled_at', '<', now($tz)->startOfDay()->utc()))
            ->when($request->filled('part_order'), fn ($q) => $q->partOrder($request->string('part_order')->toString()))
            ->when(! $ignoreQuick && $request->filled('quick'), fn ($q) => $q->quick($request->string('quick')->toString(), $tz))
            ->search($request->string('search')->toString());
    }

    private function authorizeView(User $user, ServiceJob $job): void
    {
        if ($user->isTechnician() && $job->assigned_technician_id !== $user->id) {
            abort(404);
        }
    }

    private const EXTERNAL_CALL_ID_MESSAGES = ['external_call_id.unique' => 'Another job already has this External CRM call ID.'];

    /** The brand's complaint number: optional, and not on two jobs of the company. */
    private function externalCallIdRules(?int $ignoreJobId = null): array
    {
        return ['nullable', 'string', 'max:50',
            Rule::unique('service_jobs', 'external_call_id')->where('tenant_id', app(TenantContext::class)->id())->ignore($ignoreJobId)];
    }

    private function rules(): array
    {
        $tenantId = app(TenantContext::class)->id();
        $exists = fn (string $t) => Rule::exists($t, 'id')->where('tenant_id', $tenantId);

        return [
            'customer_id' => ['required', 'integer', $exists('customers')->whereNull('deleted_at')],
            'customer_product_id' => ['nullable', 'integer', $exists('customer_products')],
            'external_call_id' => $this->externalCallIdRules(),
            'branch_id' => ['nullable', 'integer', $exists('branches')],
            'complaint_type_id' => ['nullable', 'integer', $exists('complaint_types')],
            'complaint_summary_id' => ['nullable', 'integer', $exists('complaint_summaries')],
            'complaint_details' => ['nullable', 'string', 'max:10000'], // formatted HTML from the editor
            'product_category' => ['nullable', 'string', 'max:100'],
            'customer_satisfaction_code' => ['nullable', 'string', 'max:50'],
            'priority' => ['required', Rule::in(['low', 'medium', 'high'])],
            'call_type' => ['required', Rule::in(['crm_call', 'walk_in', 'referral'])],
            'scheduled_at' => ['nullable', 'date'],
            'assigned_technician_id' => ['nullable', 'integer'],
            'service_location_id' => ['nullable', 'integer', $exists('service_locations')],
            'auto_assign' => ['sometimes', 'boolean'],
        ];
    }

    private function assertProductBelongsToCustomer(array $data): void
    {
        if (! empty($data['customer_product_id'])
            && ! CustomerProduct::where('customer_id', $data['customer_id'])->whereKey($data['customer_product_id'])->exists()) {
            throw ValidationException::withMessages(['customer_product_id' => 'This product does not belong to the selected customer.']);
        }
    }
}
