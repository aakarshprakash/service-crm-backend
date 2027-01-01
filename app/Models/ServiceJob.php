<?php

namespace App\Models;

use App\Enums\JobStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\StoresUtc;
use App\Services\AutoAssigner;
use App\Support\RichText;
use App\Support\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A customer complaint / service call ("job" in the SRS). Named ServiceJob to avoid
 * clashing with Laravel's queue `jobs` table.
 */
class ServiceJob extends Model
{
    use Auditable, BelongsToTenant, StoresUtc;

    protected $fillable = [
        'crm_call_id', 'external_call_id', 'customer_id', 'customer_product_id', 'branch_id', 'service_location_id', 'complaint_type_id', 'complaint_summary_id',
        'complaint_details', 'product_category', 'customer_satisfaction_code', 'priority', 'call_type', 'status', 'service_type', 'scheduled_at', 'assigned_technician_id',
        'created_by', 'parent_job_id', 'completed_at', 'cancelled_at', 'cancel_reason',
    ];

    protected $appends = ['call_age_days', 'needs_resume_approval', 'feedback_pending'];

    /** The customer's share-location link is handed out by the office, never in job payloads. */
    protected $hidden = ['location_token'];

    protected function casts(): array
    {
        return [
            'status' => JobStatus::class,
            'scheduled_at' => 'datetime',
            'part_pending_at' => 'datetime',
            'cancel_requested_at' => 'datetime',
            'resume_requested_at' => 'datetime',
            'resume_approved_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'feedback_taken_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // The satisfaction code is collected by the technician on site, but feedback is "taken" only
        // when the office reviews it and explicitly marks it as collected from the web.
    }

    /** Completed, and the customer's feedback (satisfaction code, portal rating or the office's tick) is still to come. */
    public function getFeedbackPendingAttribute(): bool
    {
        if (! array_key_exists('status', $this->attributes) || ! array_key_exists('feedback_taken_at', $this->attributes)) {
            return false;
        }

        return $this->status === JobStatus::Completed && $this->feedback_taken_at === null;
    }

    /**
     * Details may arrive as formatted HTML (web editor) or plain text (apps, portal). Formatted input is
     * sanitised into complaint_details_html and complaint_details always holds the plain-text version.
     */
    public function setComplaintDetailsAttribute(?string $value): void
    {
        if ($value !== null && RichText::isHtml($value)) {
            $html = RichText::clean($value);
            $text = RichText::toText($html);
            $this->attributes['complaint_details_html'] = $text === '' ? null : $html;
            $this->attributes['complaint_details'] = $text === '' ? null : mb_substr($text, 0, 5000);

            return;
        }
        $this->attributes['complaint_details_html'] = null;
        $this->attributes['complaint_details'] = $value === null || trim($value) === '' ? null : $value;
    }

    /** FR-5.5: days since creation (frozen once the job is closed). */
    public function getCallAgeDaysAttribute(): ?int
    {
        // Partial selects (e.g. "job:id,crm_call_id") don't carry the dates: skip.
        foreach (['created_at', 'completed_at', 'cancelled_at'] as $column) {
            if (! array_key_exists($column, $this->attributes)) {
                return null;
            }
        }
        if (! $this->created_at) {
            return 0;
        }
        $end = $this->completed_at ?? $this->cancelled_at ?? now();
        // Calendar days where the company is: a job logged at 2 am in India is not "1 day old" at 6 am.
        $tz = app(TenantContext::class)->tenant()?->timezone ?? config('app.timezone');

        return (int) $this->created_at->copy()->timezone($tz)->startOfDay()->diffInDays($end->copy()->timezone($tz)->startOfDay());
    }

    /**
     * Left pending or part pending by a technician: the next visit needs the office's go-ahead
     * (Settings → Technician app). A job that was never visited, e.g. parked for a part before anyone went, doesn't.
     */
    public function getNeedsResumeApprovalAttribute(): bool
    {
        if (! array_key_exists('status', $this->attributes) || ! array_key_exists('resume_approved_at', $this->attributes)) {
            return false;
        }
        if (! in_array($this->status, [JobStatus::Pending, JobStatus::PartPending], true) || $this->resume_approved_at) {
            return false;
        }
        if (! (app(TenantContext::class)->tenant()?->setting('jobs.resume_needs_approval') ?? true)) {
            return false;
        }

        // Lists load `visits_exists` with the jobs, so this doesn't run a query per job.
        if (array_key_exists('visits_exists', $this->attributes)) {
            return (bool) $this->attributes['visits_exists'];
        }

        return $this->relationLoaded('visits') ? $this->visits->isNotEmpty() : $this->visits()->exists();
    }

    /** An unfinished job this many days old counts as an old job (Settings → Preferences). */
    public static function agedDays(): int
    {
        return (int) (app(TenantContext::class)->tenant()?->setting('jobs.age_old') ?? 7);
    }

    /** Created before this moment means at least agedDays() calendar days old where the company is. */
    public static function agedBefore(string $tz): CarbonInterface
    {
        return now($tz)->startOfDay()->subDays(self::agedDays() - 1)->utc();
    }

    /** The Jobs list's one-click filters. An unknown name filters nothing. */
    public function scopeQuick(Builder $query, ?string $name, string $tz): Builder
    {
        $unfinished = AutoAssigner::ACTIVE_STATUSES;

        return match ($name) {
            'unassigned' => $query->whereNull('assigned_technician_id')->whereIn('status', ['open', 'pending']),
            'overdue' => $query->whereIn('status', ['open', 'pending'])->where('scheduled_at', '<', now($tz)->startOfDay()->utc()),
            'today' => $query->whereBetween('scheduled_at', [now($tz)->startOfDay()->utc(), now($tz)->endOfDay()->utc()]),
            'high' => $query->where('priority', 'high')->whereIn('status', $unfinished),
            'aged' => $query->whereIn('status', $unfinished)->where('created_at', '<', self::agedBefore($tz)),
            'no_location' => $query->whereNull('service_location_id')->whereIn('status', $unfinished),
            'feedback_pending' => $query->feedbackPending(),
            'part_to_order' => $query->partOrder('not_ordered'),
            default => $query,
        };
    }

    /**
     * Part pending jobs by where their parts are: not_ordered (none added, or one still to order),
     * ordered (all ordered, some still to come) or arrived (every part in). An unknown state filters nothing.
     * Returned and cancelled parts aren't coming, so they don't count: a job whose only part was cancelled is "not ordered".
     */
    public function scopePartOrder(Builder $query, string $state): Builder
    {
        $live = fn ($p) => $p->whereNotIn('status', JobPart::CLOSED);
        $notArrived = fn ($p) => $p->whereNotIn('status', ['received', ...JobPart::CLOSED]);

        return match ($state) {
            'not_ordered' => $query->where('status', 'part_pending')
                ->where(fn ($q) => $q->whereDoesntHave('parts', $live)->orWhereHas('parts', fn ($p) => $p->where('status', 'to_order'))),
            'ordered' => $query->where('status', 'part_pending')
                ->whereDoesntHave('parts', fn ($p) => $p->where('status', 'to_order'))->whereHas('parts', $notArrived),
            'arrived' => $query->where('status', 'part_pending')->whereHas('parts', $live)->whereDoesntHave('parts', $notArrived),
            default => $query,
        };
    }

    /**
     * For the technician's app: completed and cancelled jobs drop out after the days set in Settings → Technician app.
     * A completed job first waits for the customer's feedback (Settings → Technician app), however long that takes.
     * They stay on record (reports, the office, the customer's history); 0 days keeps them in the app.
     */
    public function scopeClosedRecently(Builder $query): Builder
    {
        $tenant = app(TenantContext::class)->tenant();
        $days = (int) ($tenant?->setting('jobs.tech_hide_closed_after_days') ?? 2);
        if ($days <= 0) {
            return $query;
        }
        $since = now()->subDays($days);
        $waitForFeedback = (bool) ($tenant?->setting('jobs.tech_keep_until_feedback') ?? true);

        return $query->where(fn (Builder $q) => $q->whereNotIn('status', [JobStatus::Completed->value, JobStatus::Cancelled->value])
            ->orWhere('completed_at', '>=', $since)
            ->orWhere('cancelled_at', '>=', $since)
            ->when($waitForFeedback, fn (Builder $q) => $q->orWhere(fn (Builder $q) => $q->where('status', JobStatus::Completed->value)->whereNull('feedback_taken_at'))));
    }

    /**
     * The office's "Feedback pending" filter: completed jobs where nobody has recorded the customer's feedback.
     * Collected means a staff member marked it (feedback_taken_by) or the customer rated the job on the portal.
     * Jobs completed before feedback was tracked carry a feedback_taken_at (so they stay out of the technician's app)
     * but no one recorded anything, so they count as pending here. The technician app's own wait is by feedback_taken_at.
     */
    public function scopeFeedbackPending(Builder $query): Builder
    {
        return $query->where('status', JobStatus::Completed->value)
            ->whereNull('feedback_taken_by')
            ->whereDoesntHave('review');
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        if (! $term = trim((string) $term)) {
            return $query;
        }
        $escape = fn (string $s) => '%'.str_replace(['%', '_'], ['\%', '\_'], $s).'%';
        $like = $escape($term);
        // CRM numbers are typed with or without their dashes, spaces and slashes ("SC261100069", "sc 2611 69"):
        // compare them with those taken out on both sides, so any part of the number finds the job.
        $compact = preg_replace('/[\s\-\/._]+/', '', $term);
        $bare = fn (string $column) => "REPLACE(REPLACE(REPLACE(REPLACE({$column}, '-', ''), ' ', ''), '/', ''), '.', '') LIKE ?";

        // Customers and units are matched in sub-queries the database runs once (IN), rather than once per job
        // row (whereHas → correlated EXISTS), which is what makes searching a large job list slow.
        $customers = Customer::withTrashed()->select('id')->where(fn ($c) => $c->where('phone', 'like', $like)
            ->orWhere('alt_phone', 'like', $like)
            // The customer's CRM ID: any part of it, with or without separators.
            ->orWhere('crm_id', 'like', $like)
            ->when($compact !== '', fn ($w) => $w->orWhereRaw($bare('crm_id'), [$escape($compact)]))
            ->orWhere('name', 'like', $like));
        $units = CustomerProduct::query()->select('id')->where(fn ($p) => $p->where('serial_no', 'like', $like)
            ->orWhere('outdoor_serial_no', 'like', $like)
            ->orWhere('model_no', 'like', $like));
        // A spare part ordered for the job, by its part code (with or without separators).
        $parts = JobPart::query()->select('job_id')->whereNotNull('part_code')->where(fn ($p) => $p->where('part_code', 'like', $like)
            ->when($compact !== '', fn ($w) => $w->orWhereRaw($bare('part_code'), [$escape($compact)])));

        return $query->where(function (Builder $q) use ($like, $compact, $escape, $bare, $customers, $units, $parts) {
            $q->where($q->qualifyColumn('crm_call_id'), 'like', $like)
                ->when($compact !== '', fn ($w) => $w->orWhereRaw($bare($q->qualifyColumn('crm_call_id')), [$escape($compact)]))
                // The brand's complaint number (External CRM call ID), the same way.
                ->orWhere($q->qualifyColumn('external_call_id'), 'like', $like)
                ->when($compact !== '', fn ($w) => $w->orWhereRaw($bare($q->qualifyColumn('external_call_id')), [$escape($compact)]))
                ->orWhere($q->qualifyColumn('product_category'), 'like', $like)
                ->orWhere($q->qualifyColumn('customer_satisfaction_code'), 'like', $like)
                ->orWhereIn($q->qualifyColumn('customer_id'), $customers)
                ->orWhereIn($q->qualifyColumn('customer_product_id'), $units)
                ->orWhereIn($q->qualifyColumn('id'), $parts);
        });
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function customerProduct(): BelongsTo
    {
        return $this->belongsTo(CustomerProduct::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function serviceLocation(): BelongsTo
    {
        return $this->belongsTo(ServiceLocation::class);
    }

    public function complaintType(): BelongsTo
    {
        return $this->belongsTo(ComplaintType::class);
    }

    public function complaintSummary(): BelongsTo
    {
        return $this->belongsTo(ComplaintSummary::class);
    }

    public function technician(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_technician_id');
    }

    public function feedbackTaker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'feedback_taken_by');
    }

    public function cancelRequester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancel_requested_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_job_id');
    }

    public function followUps(): HasMany
    {
        return $this->hasMany(self::class, 'parent_job_id');
    }

    public function visits(): HasMany
    {
        return $this->hasMany(JobVisit::class, 'job_id')->orderBy('start_time');
    }

    public function activeVisit(): HasOne
    {
        return $this->hasOne(JobVisit::class, 'job_id')->where('status', 'in_progress');
    }

    public function images(): HasMany
    {
        return $this->hasMany(JobImage::class, 'job_id');
    }

    public function voiceNotes(): HasMany
    {
        return $this->hasMany(JobVoiceNote::class, 'job_id');
    }

    public function parts(): HasMany
    {
        return $this->hasMany(JobPart::class, 'job_id')->orderBy('id');
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(JobStatusHistory::class, 'job_id')->orderBy('changed_at');
    }

    /**
     * The bill the job's next visit goes on: the latest one made from its visits (it has no items of its own), else the
     * office's latest bill.
     */
    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class, 'job_id')
            // Made before the visit (Settings): the visit's charges go on it.
            ->orderByDesc('is_prebill')
            ->orderByRaw('exists(select 1 from invoice_items where invoice_items.invoice_id = invoices.id)')->orderByDesc('id');
    }

    /** Every bill for the job: the one from its visits and any the office made. */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'job_id')->orderBy('id');
    }

    public function review(): HasOne
    {
        return $this->hasOne(Review::class, 'job_id');
    }

    public function inventoryUsage(): HasMany
    {
        return $this->hasMany(JobInventoryUsage::class, 'job_id');
    }
}
