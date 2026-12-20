<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CashClose;
use App\Models\InventoryStock;
use App\Models\Invoice;
use App\Models\JobVisit;
use App\Models\Payment;
use App\Models\Review;
use App\Models\ServiceJob;
use App\Models\User;
use App\Services\ApprovalQueue;
use App\Services\AttendanceService;
use App\Services\CashCloseService;
use App\Services\Reports\LocationAnalysis;
use App\Services\WalletService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;

class DashboardController extends Controller
{
    /** FR-3.2 tenant KPIs (cached briefly to keep the dashboard fast under load). */
    public function tenant(Request $request): JsonResponse
    {
        $tenant = app(TenantContext::class)->tenant();
        $branchId = $request->integer('branch_id') ?: null;
        $key = "dashboard:{$tenant->id}:".($branchId ?? 'all');

        $data = Cache::remember($key, 60, fn () => $this->build($tenant->timezone, $branchId));
        // Roles without billing access (HR, stores) see operations only, not money.
        if (! $request->user()->can('invoices.view')) {
            unset($data['revenue']);
            $data['technicians']['performance'] = collect($data['technicians']['performance'])->map(fn ($r) => array_merge($r, ['revenue' => null]));
        }
        // Customer names in today's list are for people who work with jobs.
        if (! $request->user()->can('jobs.view')) {
            $data['today']['visits'] = [];
            unset($data['locations']);
        }

        return $this->ok($data);
    }

    /**
     * What waits for this person to decide, oldest first, by kind (see ApprovalQueue). Not cached: it depends on
     * the person's role and should show a decision the moment it is made.
     */
    public function approvals(Request $request, ApprovalQueue $queue): JsonResponse
    {
        $kinds = $queue->for($request->user());
        $oldest = collect($kinds)->pluck('oldest')->filter()->min();

        return $this->ok([
            'total' => collect($kinds)->sum('count'),
            'oldest' => $oldest,
            'kinds' => $kinds,
        ]);
    }

    /** How many decisions wait for this person, for the sidebar and dashboard: polled, so kept to one small query. */
    public function approvalsSummary(Request $request, ApprovalQueue $queue): JsonResponse
    {
        return $this->ok($queue->summary($request->user()) + [
            // Whether the sidebar may glow red (Settings → Preferences → Jobs).
            'alert' => (bool) app(TenantContext::class)->tenant()?->setting('jobs.approvals_alert', true),
        ]);
    }

    /** FR-3.1 technician home: own counters, today's jobs, cash in hand, active visit. */
    public function technician(Request $request, CashCloseService $cash): JsonResponse
    {
        $user = $request->user();
        $tz = app(TenantContext::class)->tenant()->timezone;
        // Same jobs as the app's list: closed ones drop out after the days set in Settings.
        $counts = ServiceJob::where('assigned_technician_id', $user->id)->closedRecently()
            ->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        $today = ServiceJob::where('assigned_technician_id', $user->id)
            ->whereIn('status', ['open', 'pending', 'in_progress'])
            ->withExists('visits')
            ->where(fn ($q) => $q->whereBetween('scheduled_at', [now($tz)->startOfDay()->utc(), now($tz)->endOfDay()->utc()])
                ->orWhere('scheduled_at', '<', now($tz)->startOfDay()->utc()))
            ->with([
                'customer:id,name,phone,address,city,pincode,lat,lng', 'complaintType:id,name', 'serviceLocation:id,name',
                'customerProduct:id,product_id,model_no,brand_id,category_id,serial_no,purchase_date,warranty_type,warranty_expiry', 'customerProduct.product:id,model_name,brand_id',
                'customerProduct.product.brand:id,name', 'customerProduct.brand:id,name', 'customerProduct.category:id,name',
            ])
            ->orderBy('scheduled_at')->limit(20)->get()
            ->each(fn (ServiceJob $j) => $j->customerProduct?->setAttribute('under_warranty', $j->customerProduct->isUnderWarranty()));
        // The same jobs as today's list (also past its 20), by what is left to do, plus what was finished today.
        $due = ServiceJob::where('assigned_technician_id', $user->id)->whereIn('status', ['open', 'pending', 'in_progress'])
            ->where('scheduled_at', '<=', now($tz)->endOfDay()->utc())
            ->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return $this->ok([
            'activity' => [
                'completed' => ServiceJob::where('assigned_technician_id', $user->id)->where('status', 'completed')
                    ->whereBetween('completed_at', [now($tz)->startOfDay()->utc(), now($tz)->endOfDay()->utc()])->count(),
                'left' => (int) ($due['open'] ?? 0) + (int) ($due['in_progress'] ?? 0),
                'pending' => (int) ($due['pending'] ?? 0),
            ],
            'counts' => [
                'open' => (int) ($counts['open'] ?? 0),
                'in_progress' => (int) ($counts['in_progress'] ?? 0),
                'pending' => (int) ($counts['pending'] ?? 0),
                'part_pending' => (int) ($counts['part_pending'] ?? 0),
                'cancel_requested' => (int) ($counts['cancel_requested'] ?? 0),
                'completed' => (int) ($counts['completed'] ?? 0),
            ],
            'today' => $today,
            'punch_status' => $user->punch_status,
            'punched_at' => $user->punched_at,
            'attendance' => app(AttendanceService::class)->rules($user),
            'cash_in_hand' => $cash->cashInHand($user),
            // Money only for expenses, apart from the cash above. Null: they never had a wallet.
            'wallet' => app(WalletService::class)->balance($user->id),
            'active_visit' => JobVisit::where('technician_id', $user->id)->where('status', 'in_progress')->with('job:id,crm_call_id')->first(),
            'collected_today' => (int) Payment::where('collected_by', $user->id)->where('status', 'success')
                ->where('paid_at', '>=', now($tz)->startOfDay()->utc())->sum('amount'),
        ]);
    }

    private function build(string $tz, ?int $branchId): array
    {
        $jobs = fn () => ServiceJob::query()->when($branchId, fn ($q) => $q->where('branch_id', $branchId));
        $monthStart = now($tz)->startOfMonth()->utc();
        $todayStart = now($tz)->startOfDay()->utc();
        $todayEnd = now($tz)->endOfDay()->utc();

        $status = $jobs()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        $payments = Payment::where('status', 'success')->where('paid_at', '>=', $monthStart)
            ->when($branchId, fn ($q) => $q->whereHas('invoice', fn ($i) => $i->where('branch_id', $branchId)));
        $byMethod = (clone $payments)->selectRaw('method, SUM(amount) as total')->groupBy('method')->pluck('total', 'method');

        $invoices = Invoice::query()->when($branchId, fn ($q) => $q->where('branch_id', $branchId));

        // Jobs created vs completed – last 14 days.
        $since = now($tz)->subDays(13)->startOfDay()->utc();
        $created = $jobs()->where('created_at', '>=', $since)->get(['created_at'])
            ->groupBy(fn ($j) => $j->created_at->timezone($tz)->toDateString())->map->count();
        $completed = $jobs()->where('completed_at', '>=', $since)->get(['completed_at'])
            ->groupBy(fn ($j) => $j->completed_at->timezone($tz)->toDateString())->map->count();
        $trend = collect(range(13, 0))->map(function ($d) use ($tz, $created, $completed) {
            $date = now($tz)->subDays($d)->toDateString();

            return ['date' => $date, 'created' => $created[$date] ?? 0, 'completed' => $completed[$date] ?? 0];
        })->values();

        // Technician performance this month.
        $perf = JobVisit::query()
            ->join('users', 'users.id', '=', 'job_visits.technician_id')
            ->where('job_visits.start_time', '>=', $monthStart)
            ->when($branchId, fn ($q) => $q->where('users.branch_id', $branchId))
            ->groupBy('job_visits.technician_id', 'users.name')
            ->selectRaw("job_visits.technician_id, users.name, SUM(job_visits.status = 'completed') as completed, COUNT(*) as visits, AVG(job_visits.duration_seconds) as avg_duration, SUM(job_visits.total_charge) as revenue")
            ->orderByDesc('completed')->limit(8)->get();
        $ratings = Review::whereIn('technician_id', $perf->pluck('technician_id'))->groupBy('technician_id')
            ->selectRaw('technician_id, AVG(rating) as rating')->pluck('rating', 'technician_id');

        $lowStock = InventoryStock::query()
            ->join('inventory_items', 'inventory_items.id', '=', 'inventory_stock.item_id')
            ->join('branches', 'branches.id', '=', 'inventory_stock.branch_id')
            ->where('inventory_items.reorder_level', '>', 0)
            ->whereColumn('inventory_stock.quantity_available', '<=', 'inventory_items.reorder_level')
            ->when($branchId, fn ($q) => $q->where('inventory_stock.branch_id', $branchId))
            ->select(['inventory_items.id', 'inventory_items.code', 'inventory_items.name', 'inventory_items.unit_of_measure', 'inventory_items.reorder_level', 'inventory_stock.quantity_available', 'branches.name as branch_name']);

        $technicians = User::inTenant()->technicians()->where('status', 'active')->when($branchId, fn ($q) => $q->where('branch_id', $branchId));

        // Today's visits, in time order: what the office watches through the day.
        $today = $jobs()->whereBetween('scheduled_at', [$todayStart, $todayEnd])
            ->with(['customer:id,name,phone,city', 'technician:id,name', 'complaintType:id,name', 'customerProduct:id,brand_id,product_id,model_no', 'customerProduct.brand:id,name'])
            ->orderBy('scheduled_at')->limit(10)
            ->get(['id', 'crm_call_id', 'status', 'priority', 'scheduled_at', 'customer_id', 'assigned_technician_id', 'complaint_type_id', 'customer_product_id'])
            ->map(fn (ServiceJob $j) => [
                'id' => $j->id,
                'crm_call_id' => $j->crm_call_id,
                'status' => $j->status->value,
                'priority' => $j->priority,
                'scheduled_at' => $j->scheduled_at?->toIso8601String(),
                'customer' => $j->customer?->name,
                'city' => $j->customer?->city,
                'technician' => $j->technician?->name,
                'service_type' => $j->complaintType?->name,
                'brand' => $j->customerProduct?->brand?->name,
            ]);

        // The preview of the Service locations page: what each location has in hand, this month.
        $locations = collect(app(LocationAnalysis::class)->report($tz, $branchId, $monthStart, $todayEnd)['locations'])
            ->map(fn ($l) => Arr::only($l, ['id', 'name', 'city', 'active', 'unassigned', 'overdue', 'aged', 'linked_technicians', 'on_duty']))->all();

        return [
            'locations' => $locations,
            'today' => [
                'visits' => $today,
                'completed' => $jobs()->where('status', 'completed')->whereBetween('completed_at', [$todayStart, $todayEnd])->count(),
                'logged' => $jobs()->whereBetween('created_at', [$todayStart, $todayEnd])->count(),
            ],
            'jobs' => [
                'by_status' => collect(['open', 'in_progress', 'pending', 'part_pending', 'cancel_requested', 'completed', 'cancelled'])->mapWithKeys(fn ($s) => [$s => (int) ($status[$s] ?? 0)]),
                'unassigned' => $jobs()->whereIn('status', ['open', 'pending'])->whereNull('assigned_technician_id')->count(),
                'scheduled_today' => $jobs()->whereBetween('scheduled_at', [$todayStart, $todayEnd])->count(),
                'overdue' => $jobs()->whereIn('status', ['open', 'pending'])->where('scheduled_at', '<', $todayStart)->count(),
                'created_this_month' => $jobs()->where('created_at', '>=', $monthStart)->count(),
                'trend' => $trend,
            ],
            'revenue' => [
                'collected_today' => (int) (clone $payments)->where('paid_at', '>=', $todayStart)->sum('amount'),
                'collected_this_month' => (int) (clone $payments)->sum('amount'),
                'by_method' => $byMethod->map(fn ($v) => (int) $v),
                'outstanding' => (int) (clone $invoices)->sum('balance_amount'),
                'credit_outstanding' => (int) (clone $invoices)->where('is_credit', true)->sum('balance_amount'),
                'invoiced_this_month' => (int) (clone $invoices)->where('generated_at', '>=', $monthStart)->sum('total_amount'),
            ],
            'technicians' => [
                'total' => (clone $technicians)->count(),
                'on_duty' => (clone $technicians)->where('punch_status', 'in')->count(),
                'performance' => $perf->map(fn ($r) => [
                    'id' => $r->technician_id,
                    'name' => $r->name,
                    'completed' => (int) $r->completed,
                    'visits' => (int) $r->visits,
                    'avg_duration_minutes' => $r->avg_duration ? round($r->avg_duration / 60) : null,
                    'revenue' => (int) $r->revenue,
                    'rating' => isset($ratings[$r->technician_id]) ? round((float) $ratings[$r->technician_id], 1) : null,
                ]),
            ],
            'inventory' => [
                'low_stock_count' => (clone $lowStock)->count(),
                'low_stock' => (clone $lowStock)->orderBy('inventory_stock.quantity_available')->limit(6)->get(),
            ],
            'cash' => [
                'pending_verification' => CashClose::where('status', 'submitted')->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->count(),
                'discrepancies_this_month' => CashClose::where('close_date', '>=', now($tz)->startOfMonth()->toDateString())->where('discrepancy_amount', '!=', 0)->count(),
            ],
            'rating' => round((float) Review::where('created_at', '>=', $monthStart)->avg('rating'), 1),
            'generated_at' => now()->toIso8601String(),
        ];
    }
}
