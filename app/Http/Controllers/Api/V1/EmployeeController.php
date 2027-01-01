<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\EmployeeDocument;
use App\Models\EmployeeProfile;
use App\Models\Payslip;
use App\Models\SalaryAdvance;
use App\Models\SalaryComponent;
use App\Models\SalaryRevision;
use App\Models\User;
use App\Services\EmployeeService;
use App\Services\LeaveService;
use App\Services\Reports\ReportExporter;
use App\Services\Reports\ReportResult;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** HR → Employees: details, salary, documents and the way in and out of the company. */
class EmployeeController extends Controller
{
    public const STAGES = ['onboarding', 'active', 'notice', 'exited'];

    public const EMPLOYMENT_TYPES = ['full_time', 'part_time', 'contract', 'trainee'];

    public const EXIT_TYPES = ['resigned', 'terminated', 'contract_ended', 'absconded', 'other'];

    public function __construct(private EmployeeService $employees, private LeaveService $leaves) {}

    public function index(Request $request): JsonResponse
    {
        [$base, $inStage] = $this->listQuery($request);
        $users = $base()->with(['branch:id,name', 'employeeProfile', 'serviceLocations:id,name'])
            ->when($request->filled('stage'), fn ($q) => $inStage($q, (string) $request->string('stage')))
            ->orderBy('name')->paginate($this->perPage($request, 50));

        $advances = SalaryAdvance::whereIn('user_id', collect($users->items())->pluck('id'))->owed()->get()->groupBy('user_id')->map->sum('outstanding');
        $expiring = $this->employees->expiringDocuments();
        $names = User::inTenant()->whereIn('id', $expiring->pluck('user_id'))->pluck('name', 'id');

        return $this->paginated($users, fn (User $u) => [
            'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'phone' => $u->phone, 'role' => $u->role->value,
            'extra_roles' => $u->extra_roles, 'punch_status' => $u->punch_status, 'last_login_at' => $u->last_login_at,
            'service_locations' => $u->serviceLocations->map->only(['id', 'name']),
            'status' => $u->status, 'branch' => $u->branch?->name, 'profile' => $u->employeeProfile,
            'stage' => $this->stageOf($u), 'advance_outstanding' => (int) ($advances[$u->id] ?? 0),
        ], [
            'stages' => collect(self::STAGES)->mapWithKeys(fn ($s) => [$s => $inStage($base(), $s)->count()]),
            'expiring_documents' => $expiring->map(fn (EmployeeDocument $d) => ['user_id' => $d->user_id, 'name' => $names[$d->user_id] ?? '', 'type_label' => $d->type_label, 'expires_on' => $d->expires_on->toDateString()])->values(),
        ]);
    }

    /** The employee list as Excel or PDF, with the same search and filters as the screen. */
    public function export(Request $request, ReportExporter $exporter): Response
    {
        $format = $request->validate(['format' => ['required', Rule::in(['xlsx', 'pdf'])]])['format'];
        [$base, $inStage] = $this->listQuery($request);
        $users = $base()->with(['branch:id,name', 'employeeProfile'])
            ->when($request->filled('stage'), fn ($q) => $inStage($q, (string) $request->string('stage')))
            ->orderBy('name')->limit(2000)->get();
        $tenant = app(TenantContext::class)->tenant();

        $result = new ReportResult([
            'code' => ['Code'], 'name' => ['Name'], 'role' => ['Role'], 'designation' => ['Designation'], 'department' => ['Department'],
            'branch' => ['Branch'], 'phone' => ['Phone'], 'joined' => ['Joined', 'date'], 'stage' => ['Stage'], 'salary' => ['Monthly salary', 'money'],
        ], $users->map(fn (User $u) => [
            'code' => $u->employeeProfile?->employee_code, 'name' => $u->name, 'role' => str($u->role->value)->replace('_', ' ')->title()->toString(),
            'designation' => $u->employeeProfile?->designation, 'department' => $u->employeeProfile?->department, 'branch' => $u->branch?->name,
            'phone' => $u->phone, 'joined' => $u->employeeProfile?->date_of_joining?->toDateString(), 'stage' => ucfirst($this->stageOf($u)),
            'salary' => $u->employeeProfile?->monthly_salary ?: null,
        ])->all());
        $result->title = 'Employees';
        $result->subtitle = $users->count().' people'.($request->filled('stage') ? ' · '.$request->string('stage') : '');

        return response($exporter->render($result, $tenant, $format), 200, [
            'Content-Type' => $format === 'xlsx' ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$exporter->filename($result, $format).'"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    private function stageOf(User $u): string
    {
        return $u->status === 'inactive' ? 'exited' : ($u->employeeProfile?->stage ?? 'active');
    }

    /** @return array{0: \Closure, 1: \Closure} the list's base query (search, role, sign-in status) and its stage filter */
    private function listQuery(Request $request): array
    {
        $request->validate(['stage' => ['nullable', Rule::in([...self::STAGES, 'current'])], 'status' => ['nullable', Rule::in(['active', 'invited', 'inactive'])]]);
        $this->employees->applyDue();
        // Someone with no HR details yet counts as a current employee, unless their login is already switched off.
        $inStage = fn ($q, string $stage) => match ($stage) {
            'active' => $q->where(fn ($w) => $w->whereHas('employeeProfile', fn ($p) => $p->where('stage', 'active'))->orWhereDoesntHave('employeeProfile'))->where('status', '!=', 'inactive'),
            'current' => $q->where('status', '!=', 'inactive')->whereDoesntHave('employeeProfile', fn ($p) => $p->where('stage', 'exited')),
            'exited' => $q->where(fn ($w) => $w->where('status', 'inactive')->orWhereHas('employeeProfile', fn ($p) => $p->where('stage', 'exited'))),
            default => $q->whereHas('employeeProfile', fn ($p) => $p->where('stage', $stage))->where('status', '!=', 'inactive'),
        };
        $base = fn () => User::inTenant()->where('role', '!=', Role::Customer->value)
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', $like = $this->like($request->string('search')))
                ->orWhere('phone', 'like', $like)->orWhere('email', 'like', $like)->orWhereHas('employeeProfile', fn ($p) => $p->where('employee_code', 'like', $like)->orWhere('designation', 'like', $like))))
            ->when($request->filled('role'), fn ($q) => $q->where('role', $request->string('role')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')));

        return [$base, $inStage];
    }

    public function show(int $userId): JsonResponse
    {
        $this->employees->applyDue([$userId]);

        return $this->ok($this->detail($this->staff($userId)));
    }

    private function detail(User $user): array
    {
        $profile = EmployeeProfile::with('shift:id,name')->where('user_id', $user->id)->first();
        $view = $profile ?? new EmployeeProfile(['user_id' => $user->id, 'monthly_salary' => 0]);
        $view->stage ??= 'active';

        return [
            'user' => [
                'id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'phone' => $user->phone, 'role' => $user->role->value, 'status' => $user->status,
                'branch_id' => $user->branch_id, 'branch' => $user->branch?->name, 'last_login_at' => $user->last_login_at, 'created_at' => $user->created_at,
            ],
            'profile' => $view,
            'checklist' => $this->employees->checklist($user, $view),
            'balances' => $this->leaves->balances($user, (int) $this->now()->year),
            'revisions' => SalaryRevision::where('user_id', $user->id)->with('creator:id,name')->orderByDesc('effective_from')->get(),
            'documents' => EmployeeDocument::where('user_id', $user->id)->with('uploader:id,name')->latest('id')->get(),
            'document_types' => EmployeeDocument::TYPES,
            'advances' => SalaryAdvance::where('user_id', $user->id)->with('decider:id,name')->latest('id')->get(),
            'payslips' => Payslip::where('user_id', $user->id)->with('run:id,month,status')->latest('id')->limit(24)->get(),
            'assets' => Asset::where('assigned_to', $user->id)->where('status', 'assigned')->orderBy('name')->get(['id', 'asset_code', 'name', 'category', 'serial_no']),
        ];
    }

    public function update(Request $request, int $userId): JsonResponse
    {
        $user = $this->staff($userId);
        $profile = EmployeeProfile::where('user_id', $user->id)->first();
        $tenant = app(TenantContext::class)->tenant();
        $today = $this->now()->toDateString();
        foreach (['ifsc', 'pan', 'blood_group'] as $field) {
            if ($request->filled($field)) {
                $request->merge([$field => strtoupper(preg_replace('/\s+/', '', (string) $request->input($field)))]);
            }
        }
        // Checked only when typed now: details saved before this check can still be kept.
        $format = fn (string $field, string $regex) => ($tenant->currency ?? 'INR') === 'INR' && $request->input($field) !== $profile?->$field ? ["regex:$regex"] : [];
        $data = $request->validate([
            'employee_code' => ['nullable', 'string', 'max:30', ...($request->input('employee_code') !== $profile?->employee_code
                ? [Rule::unique('employee_profiles', 'employee_code')->where('tenant_id', $tenant->id)->ignore($profile?->id)] : [])],
            'designation' => ['nullable', 'string', 'max:100'],
            'department' => ['nullable', 'string', 'max:100'],
            'employment_type' => ['nullable', Rule::in(self::EMPLOYMENT_TYPES)],
            'date_of_joining' => ['nullable', 'date'],
            'probation_ends_on' => ['nullable', 'date', 'after_or_equal:date_of_joining'],
            'date_of_leaving' => ['nullable', 'date', 'after_or_equal:date_of_joining'],
            'monthly_salary' => ['sometimes', 'required', 'integer', 'min:0', 'max:100000000'],
            'components' => ['nullable', 'array', 'max:20'],
            'components.*.name' => ['required', 'string', 'max:60'],
            'components.*.type' => ['required', Rule::in(['earning', 'deduction'])],
            'components.*.amount' => ['required', 'integer', 'min:0', 'max:100000000'],
            'track_attendance' => ['sometimes', 'boolean'],
            'weekly_offs' => ['nullable', 'array', 'max:6'],
            'weekly_offs.*' => ['integer', 'between:1,7'],
            'shift_id' => ['nullable', 'integer', Rule::exists('shifts', 'id')->where('tenant_id', $tenant->id)],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'bank_account' => ['nullable', 'string', 'max:40', ...$format('bank_account', '/^[0-9 ]{6,24}$/')],
            'ifsc' => ['nullable', 'string', 'max:20', ...$format('ifsc', '/^[A-Z]{4}0[A-Z0-9]{6}$/')],
            'pan' => ['nullable', 'string', 'max:20', ...$format('pan', '/^[A-Z]{5}[0-9]{4}[A-Z]$/')],
            'uan' => ['nullable', 'string', 'max:30', ...$format('uan', '/^[0-9]{12}$/')],
            'esi_no' => ['nullable', 'string', 'max:30'],
            'date_of_birth' => ['nullable', 'date', 'before:'.$this->now()->subYears(14)->toDateString(), 'after:1920-01-01'],
            'personal_email' => ['nullable', 'email:rfc', 'max:150'],
            'address' => ['nullable', 'string', 'max:500'],
            'blood_group' => ['nullable', Rule::in(['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'])],
            'emergency_name' => ['nullable', 'string', 'max:100', 'required_with:emergency_phone'],
            'emergency_relation' => ['nullable', 'string', 'max:50'],
            'emergency_phone' => ['nullable', 'string', 'regex:/^\+?[0-9 \-]{7,20}$/'],
        ], [
            'employee_code.unique' => 'Another employee has this code.',
            'ifsc.regex' => 'An IFSC has 11 characters, like SBIN0001234.',
            'pan.regex' => 'A PAN has 10 characters, like ABCDE1234F.',
            'uan.regex' => 'A UAN has 12 digits.',
            'bank_account.regex' => 'An account number has only digits.',
            'date_of_birth.before' => 'Check the date of birth.',
            'emergency_phone.regex' => 'Enter a valid phone number.',
            'emergency_name.required_with' => 'Whose number is it?',
        ]);
        $salary = null;
        if (array_key_exists('monthly_salary', $data)) {
            $earnings = collect($data['components'] ?? [])->where('type', 'earning')->sum('amount');
            if ($earnings > $data['monthly_salary']) {
                throw ValidationException::withMessages(['components' => 'Earning components add up to more than the monthly gross salary.']);
            }
            $salary = ['basic_salary' => null, 'monthly_salary' => $data['monthly_salary'], 'components' => $data['components'] ?? null];
        }
        unset($data['monthly_salary'], $data['components']);
        $profile = $this->employees->profile($user);
        // Forms from before stages existed set the last day directly.
        if (array_key_exists('date_of_leaving', $data)) {
            $left = $data['date_of_leaving'];
            $data['stage'] = match (true) {
                ! $left && in_array($profile->stage, ['notice', 'exited'], true) => 'active',
                $left && $left >= $today && $profile->stage !== 'exited' => 'notice',
                $left && $profile->stage !== 'notice' => 'exited',
                default => $profile->stage,
            };
        }
        $profile->update($data);
        if ($salary && ($salary['monthly_salary'] !== $profile->monthly_salary || $salary['components'] != $profile->components)) {
            $this->employees->setSalary($user, $salary, $today, null, $request->user());
        }

        return $this->ok($profile->fresh(), 'Employee details saved.');
    }

    /** Basic pay + allowances − deductions, from a month onwards. ?preview only works it out. */
    public function salary(Request $request, int $userId): JsonResponse
    {
        $user = $this->staff($userId);
        $data = $request->validate([
            'basic_salary' => ['required', 'integer', 'min:100', 'max:100000000'],
            'components' => ['present', 'array', 'max:20'],
            'components.*.name' => ['required', 'string', 'max:60', 'distinct:ignore_case'],
            'components.*.type' => ['required', Rule::in(['earning', 'deduction'])],
            'components.*.calc' => ['nullable', Rule::in(SalaryComponent::CALCS)],
            'components.*.amount' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'components.*.percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'effective_from' => ['required', 'date_format:Y-m', 'after:2000-01', 'before:'.$this->now()->addYears(2)->format('Y-m')],
            'reason' => ['nullable', 'string', 'max:200'],
        ], [
            'basic_salary.min' => 'Enter the basic pay.',
            'components.*.name.required' => 'Name every component.',
            'components.*.name.distinct' => 'The same component is listed twice.',
        ]);
        $salary = $this->employees->compute($data['basic_salary'], $data['components']);
        $locked = $this->employees->setSalary($user, $salary, $data['effective_from'].'-01', $data['reason'] ?? null, $request->user());
        $label = fn (string $m) => CarbonImmutable::parse($m.'-01')->format('M Y');

        return $this->ok($this->detail($user->refresh()), $locked
            ? 'Salary saved. Payroll for '.implode(', ', array_map($label, $locked)).' is already finalized and stays as it was.'
            : 'Salary saved from '.$label($data['effective_from']).'.');
    }

    public function dropSalary(int $userId, int $revisionId): JsonResponse
    {
        $this->employees->dropRevision(SalaryRevision::where('user_id', $this->staff($userId)->id)->findOrFail($revisionId));

        return $this->ok(null, 'Planned salary change removed.');
    }

    public function stage(Request $request, int $userId): JsonResponse
    {
        $user = $this->staff($userId);
        $action = $request->validate(['action' => ['required', Rule::in(['onboard', 'activate', 'start_exit', 'cancel_exit', 'complete_exit', 'rejoin'])]])['action'];
        $data = $request->validate(match ($action) {
            'activate' => ['date_of_joining' => ['nullable', 'date_format:Y-m-d']],
            'rejoin' => ['date_of_joining' => ['required', 'date_format:Y-m-d']],
            'start_exit' => [
                'exit_type' => ['required', Rule::in(self::EXIT_TYPES)],
                'resigned_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:date_of_leaving'],
                'date_of_leaving' => ['required', 'date_format:Y-m-d'],
                'exit_reason' => ['nullable', 'string', 'max:500'],
            ],
            'complete_exit' => ['force' => ['boolean']],
            default => [],
        }, ['resigned_on.before_or_equal' => 'The resignation date is after the last working day.']);
        $this->employees->move($user, $action, $data, $request->user());
        $user->refresh();

        return $this->ok($this->detail($user), match ($action) {
            'onboard' => 'Onboarding started.',
            'activate' => "{$user->name} is now an active employee.",
            'start_exit' => 'Exit started. Work through the checklist before the last day.',
            'cancel_exit' => 'Exit cancelled.',
            'complete_exit' => $user->status === 'inactive' ? "{$user->name} has left. Their login is off." : "{$user->name} has left. An admin was asked to switch off the login.",
            'rejoin' => 'Welcome back! Onboarding started.'.($user->status === 'inactive' ? ' Activate the login under Team.' : ''),
        });
    }

    public function tick(Request $request, int $userId): JsonResponse
    {
        $data = $request->validate(['key' => ['required', 'string', 'max:30'], 'done' => ['required', 'boolean']]);
        $user = $this->staff($userId);
        $profile = $this->employees->tick($user, $data['key'], $data['done'], $request->user());

        return $this->ok($this->employees->checklist($user, $profile));
    }

    public function addDocument(Request $request, int $userId): JsonResponse
    {
        $user = $this->staff($userId);
        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx', 'max:10240'],
            'type' => ['required', Rule::in(array_keys(EmployeeDocument::TYPES))],
            'title' => ['nullable', 'string', 'max:100', 'required_if:type,other'],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
        ], [
            'file.mimes' => 'Choose a PDF, a photo or a Word file.', 'file.max' => 'The file is over 10 MB.',
            'file.uploaded' => 'The file could not be uploaded. It may be too large.', 'title.required_if' => 'Say what this document is.',
        ]);
        unset($data['file']);

        return $this->created($this->employees->addDocument($user, $request->file('file'), $data, $request->user()), 'Document added.');
    }

    public function document(int $userId, int $documentId): StreamedResponse
    {
        $document = EmployeeDocument::where('user_id', $this->staff($userId)->id)->findOrFail($documentId);
        abort_unless(Storage::disk('private')->exists($document->path), 404, 'The file is missing.');

        return Storage::disk('private')->download($document->path, preg_replace('/[^\w.\- ]+/u', '_', $document->filename), [
            'Content-Type' => $document->mime, 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function removeDocument(int $userId, int $documentId): JsonResponse
    {
        $this->employees->removeDocument(EmployeeDocument::where('user_id', $this->staff($userId)->id)->findOrFail($documentId));

        return $this->ok(null, 'Document deleted.');
    }

    // ---- Salary components (the master list) ----------------------------------------

    public function components(): JsonResponse
    {
        return $this->ok(SalaryComponent::orderByDesc('type')->orderBy('name')->get());
    }

    public function saveComponent(Request $request, ?int $id = null): JsonResponse
    {
        $component = $id ? SalaryComponent::findOrFail($id) : new SalaryComponent(['is_active' => true]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', Rule::notIn(['Basic salary', 'Loss of pay', 'Salary advance']),
                Rule::unique('salary_components', 'name')->where('tenant_id', app(TenantContext::class)->id())->ignore($id)],
            'type' => ['required', Rule::in(['earning', 'deduction'])],
            'calc' => ['required', Rule::in($request->input('type') === 'earning' ? ['fixed', 'percent_basic'] : SalaryComponent::CALCS)],
            'amount' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'percent' => ['exclude_if:calc,fixed', 'required', 'numeric', 'gt:0', 'max:100'],
            'is_active' => ['boolean'],
        ], ['name.unique' => 'This component is already in the list.', 'name.not_in' => 'Payroll adds this line itself.']);
        $fixed = $data['calc'] === 'fixed';
        $component->fill(['amount' => $fixed ? (int) ($data['amount'] ?? 0) : 0, 'percent' => $fixed ? 0 : $data['percent']] + $data)->save();

        return $id ? $this->ok($component, 'Component saved. Salaries already set keep their amounts.') : $this->created($component, 'Component added.');
    }

    /** Salaries keep their own copy of each line, so a component can go without touching them. */
    public function removeComponent(int $id): JsonResponse
    {
        SalaryComponent::findOrFail($id)->delete();

        return $this->ok(null, 'Component removed. Salaries that use it are unchanged.');
    }

    private function staff(int $id): User
    {
        return User::inTenant()->where('role', '!=', Role::Customer->value)->with('branch:id,name')->findOrFail($id);
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now(app(TenantContext::class)->tenant()->timezone);
    }
}
