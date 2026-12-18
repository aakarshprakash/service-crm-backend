<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\Asset;
use App\Models\EmployeeDocument;
use App\Models\EmployeeProfile;
use App\Models\ExpenseClaim;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryAdvance;
use App\Models\SalaryRevision;
use App\Models\ServiceJob;
use App\Models\TechnicianStock;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Audit;
use App\Support\Money;
use App\Support\Sessions;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** A staff member from joining to leaving: salary changes, documents, checklists and the final settlement. */
class EmployeeService
{
    /** Where a salary known from before dated changes existed is taken to start. */
    private const BEGINNING = '2000-01-01';

    private const ID_PROOFS = ['aadhaar', 'pan', 'driving_licence', 'id_proof'];

    public function __construct(private NotificationService $notifications) {}

    public function profile(User $user): EmployeeProfile
    {
        return EmployeeProfile::firstOrCreate(['user_id' => $user->id], ['weekly_offs' => [7], 'monthly_salary' => 0])->refresh();
    }

    // ---- Salary ---------------------------------------------------------------------

    /**
     * Basic pay plus the chosen components, worked out here so the amounts always add up.
     *
     * @param  list<array{name: string, type: string, calc?: ?string, amount?: ?int, percent?: ?float}>  $components
     * @return array{basic_salary: int, monthly_salary: int, components: list<array>}
     */
    public function compute(int $basic, array $components): array
    {
        $rows = [];
        foreach ($components as $i => $c) {
            $calc = $c['calc'] ?? 'fixed';
            if ($c['type'] === 'earning' && $calc === 'percent_gross') {
                throw ValidationException::withMessages(["components.$i.calc" => 'An allowance can be a percentage of basic pay, not of the gross it is part of.']);
            }
            $rows[$i] = ['name' => trim($c['name']), 'type' => $c['type'], 'calc' => $calc, 'percent' => $calc === 'fixed' ? null : (float) ($c['percent'] ?? 0), 'amount' => $calc === 'fixed' ? (int) ($c['amount'] ?? 0) : 0];
            if ($calc === 'percent_basic') {
                $rows[$i]['amount'] = self::rupees($basic * $rows[$i]['percent'] / 100);
            }
        }
        $gross = $basic + collect($rows)->where('type', 'earning')->sum('amount');
        foreach ($rows as $i => $row) {
            if ($row['calc'] === 'percent_gross') {
                $rows[$i]['amount'] = self::rupees($gross * $row['percent'] / 100);
            }
        }
        if (collect($rows)->where('type', 'deduction')->sum('amount') > $gross) {
            throw ValidationException::withMessages(['components' => 'Deductions add up to more than the gross salary.']);
        }

        return ['basic_salary' => $basic, 'monthly_salary' => $gross, 'components' => array_values($rows)];
    }

    /**
     * A salary from a month onwards. Returns the months already finalized that the change falls in: those payslips stay as they are.
     *
     * @param  array{basic_salary: ?int, monthly_salary: int, components: ?array}  $salary
     * @return list<string>
     */
    public function setSalary(User $user, array $salary, string $from, ?string $reason, User $by): array
    {
        if ($user->id === $by->id && $by->role !== Role::Admin) {
            throw ValidationException::withMessages(['monthly_salary' => 'Someone else must change your own salary.']);
        }
        $from = CarbonImmutable::parse($from)->startOfMonth()->toDateString();

        return DB::transaction(function () use ($user, $salary, $from, $reason, $by) {
            $profile = EmployeeProfile::whereKey($this->profile($user)->id)->lockForUpdate()->first();
            if (! SalaryRevision::where('user_id', $user->id)->exists() && $profile->monthly_salary > 0) {
                SalaryRevision::create([
                    'user_id' => $user->id, 'effective_from' => self::BEGINNING, 'basic_salary' => $profile->basic_salary,
                    'monthly_salary' => $profile->monthly_salary, 'components' => $profile->components, 'applied' => true,
                ]);
            }
            $revision = SalaryRevision::where('user_id', $user->id)->whereDate('effective_from', $from)->first() ?? new SalaryRevision(['user_id' => $user->id, 'effective_from' => $from]);
            $revision->fill($salary + ['reason' => $reason, 'applied' => false, 'created_by' => $by->id])->save();
            $this->applyDue([$user->id]);

            return PayrollRun::where('month', '>=', substr($from, 0, 7))->where('status', '!=', 'draft')
                ->whereHas('payslips', fn ($q) => $q->where('user_id', $user->id))->orderBy('month')->pluck('month')->all();
        });
    }

    /** A planned change that has not started yet can be dropped. */
    public function dropRevision(SalaryRevision $revision): void
    {
        if ($revision->applied) {
            throw ValidationException::withMessages(['revision' => 'This salary has already started. Save a new salary instead.']);
        }
        $revision->delete();
    }

    /** Copies salaries whose month has come onto the employees' details. @param  list<int>|null  $userIds */
    public function applyDue(?array $userIds = null): void
    {
        $today = CarbonImmutable::now(Tenant::cached(app(\App\Support\TenantContext::class)->id())->timezone)->toDateString();
        $due = SalaryRevision::where('applied', false)->whereDate('effective_from', '<=', $today)
            ->when($userIds !== null, fn ($q) => $q->whereIn('user_id', $userIds))->distinct()->pluck('user_id');
        foreach ($due as $userId) {
            $rows = SalaryRevision::where('user_id', $userId)->whereDate('effective_from', '<=', $today)->orderByDesc('effective_from')->get();
            $now = $rows->first();
            EmployeeProfile::where('user_id', $userId)->first()?->update([
                'basic_salary' => $now->basic_salary, 'monthly_salary' => $now->monthly_salary, 'components' => $now->components,
            ]);
            SalaryRevision::whereKey($rows->modelKeys())->update(['applied' => true]);
        }
    }

    // ---- Documents ------------------------------------------------------------------

    public function addDocument(User $user, UploadedFile $file, array $data, User $by): EmployeeDocument
    {
        $path = "tenants/{$user->tenant_id}/employees/{$user->id}/".Str::uuid().'.'.strtolower($file->guessExtension() ?: 'bin');
        Storage::disk('private')->put($path, $file->getContent());

        return EmployeeDocument::create($data + [
            'user_id' => $user->id, 'path' => $path, 'filename' => mb_substr($file->getClientOriginalName(), -200),
            'mime' => $file->getMimeType(), 'size' => $file->getSize(), 'uploaded_by' => $by->id,
        ]);
    }

    public function removeDocument(EmployeeDocument $document): void
    {
        $document->delete();
        rescue(fn () => Storage::disk('private')->delete($document->path));
    }

    // ---- Checklists -----------------------------------------------------------------

    /**
     * What is left to do for someone joining or leaving. Most items tick themselves from what is in the system;
     * the rest are ticked by hand.
     *
     * @return list<array{key: string, label: string, done: bool, auto: bool, manual: bool, detail: ?string, at: ?string, by: ?string, blocks: bool}>
     */
    public function checklist(User $user, EmployeeProfile $profile): array
    {
        $types = EmployeeDocument::where('user_id', $user->id)->distinct()->pluck('type')->all();
        $has = fn (string ...$t) => (bool) array_intersect($t, $types);
        $leaving = in_array($profile->stage, ['notice', 'exited'], true);

        $items = $leaving ? $this->exitItems($user, $profile, $has) : [
            ['personal', 'Phone, date of birth, address and emergency contact', $user->phone && $profile->date_of_birth && $profile->address && $profile->emergency_phone],
            ['id_proof', 'ID proof uploaded', $has(...self::ID_PROOFS)],
            ['job', 'Designation and joining date', $profile->designation && $profile->date_of_joining],
            ['salary', 'Salary set', $profile->monthly_salary > 0 || SalaryRevision::where('user_id', $user->id)->exists()],
            ['bank', 'Bank account for salary', $profile->bank_account && $profile->ifsc],
            ['offer_letter', 'Offer letter or agreement uploaded', $has('offer_letter', 'contract')],
            ['signed_in', 'Signed in to the app or web', (bool) $user->last_login_at],
            ['tools', 'Tools, uniform and ID card given', null],
            ['training', 'Training and introduction done', null],
        ];
        if ($profile->stage === 'active') {
            // For someone already working, only what their records are missing.
            $items = array_filter($items, fn ($i) => ! in_array($i[0], ['signed_in', 'tools', 'training'], true));
        }
        $ticks = $profile->checklist ?? [];

        return array_map(function (array $item) use ($ticks) {
            [$key, $label, $auto] = $item;
            $blocks = $item[4] ?? false;
            $tick = $ticks[$key] ?? null;

            return [
                'key' => $key, 'label' => $label, 'done' => (bool) $auto || (! $blocks && $tick), 'auto' => (bool) $auto,
                // Money, jobs and company property can't be ticked away.
                'manual' => ! $blocks, 'detail' => $item[3] ?? null, 'at' => $tick['at'] ?? null, 'by' => $tick['by'] ?? null, 'blocks' => $blocks,
            ];
        }, array_values($items));
    }

    private function exitItems(User $user, EmployeeProfile $profile, callable $has): array
    {
        $money = fn (int $v) => Money::format($v, Tenant::cached($user->tenant_id)->currency ?? 'INR');
        $assets = Asset::where('assigned_to', $user->id)->where('status', 'assigned')->pluck('name');
        $advance = (int) SalaryAdvance::where('user_id', $user->id)->owed()->get()->sum('outstanding');
        $unpaid = SalaryAdvance::where('user_id', $user->id)->whereIn('status', ['requested', 'approved'])->count();
        $claims = ExpenseClaim::where('user_id', $user->id)->where('status', 'pending')->count();
        $items = [];
        if ($profile->exit_type === 'resigned' || ! $profile->exit_type) {
            $items[] = ['resignation', 'Resignation letter uploaded', $has('resignation')];
        }
        $items[] = ['handover', 'Work handed over', null];
        $items[] = ['assets', 'Company assets returned', $assets->isEmpty(), $assets->isEmpty() ? null : $assets->take(4)->implode(', ').($assets->count() > 4 ? ' and '.($assets->count() - 4).' more' : ''), true];
        if ($user->role === Role::Technician) {
            $jobs = ServiceJob::where('assigned_technician_id', $user->id)->whereNotIn('status', ['completed', 'cancelled'])->count();
            $parts = TechnicianStock::where('technician_id', $user->id)->where('quantity', '>', 0)->count();
            $cash = app(CashCloseService::class)->cashInHand($user);
            $wallet = app(WalletService::class)->balance($user->id)['balance'] ?? 0;
            $items[] = ['jobs', 'No open jobs assigned', ! $jobs, $jobs ? $jobs.($jobs === 1 ? ' open job' : ' open jobs') : null, true];
            $items[] = ['stock', 'Spare parts returned', ! $parts, $parts ? $parts.($parts === 1 ? ' part' : ' parts').' still with them' : null, true];
            $items[] = ['cash', 'Cash settled', ! $cash && ! $wallet, trim(implode(', ', array_filter([
                $cash > 0 ? $money($cash).' to hand over' : ($cash < 0 ? $money(-$cash).' to be paid to them' : null), $wallet ? $money($wallet).' in their wallet' : null,
            ]))) ?: null, true];
        }
        $items[] = ['claims', 'Expense claims decided', ! $claims, $claims ? "$claims waiting" : null, true];
        $items[] = ['advance', 'Salary advance taken back', ! $advance && ! $unpaid, $advance ? $money($advance).' left' : ($unpaid ? 'A request is still open' : null), true];
        $month = $profile->date_of_leaving?->format('Y-m');
        $items[] = ['final_salary', 'Final salary in payroll', $month && Payslip::where('user_id', $user->id)->whereHas('run', fn ($q) => $q->where('month', $month)->where('status', '!=', 'draft'))->exists()];
        $items[] = ['relieving_letter', 'Relieving letter given', $has('relieving_letter')];

        return $items;
    }

    public function tick(User $user, string $key, bool $done, User $by): EmployeeProfile
    {
        $profile = $this->profile($user);
        $item = collect($this->checklist($user, $profile))->firstWhere('key', $key);
        if (! $item || ! $item['manual']) {
            throw ValidationException::withMessages(['key' => $item ? 'This ticks itself once it is settled.' : 'That is not on the checklist.']);
        }
        $ticks = $profile->checklist ?? [];
        unset($ticks[$key]);
        if ($done) {
            $ticks[$key] = ['at' => now()->toIso8601String(), 'by' => $by->name];
        }
        $profile->update(['checklist' => $ticks ?: null]);

        return $profile;
    }

    // ---- Stages ---------------------------------------------------------------------

    /** @param  array{date_of_leaving?: string, resigned_on?: ?string, exit_type?: string, exit_reason?: ?string, date_of_joining?: ?string, force?: bool}  $data */
    public function move(User $user, string $action, array $data, User $by): EmployeeProfile
    {
        $profile = $this->profile($user);
        $need = function (array $stages, string $message) use ($profile) {
            if (! in_array($profile->stage, $stages, true)) {
                throw ValidationException::withMessages(['action' => $message]);
            }
        };
        if (in_array($action, ['start_exit', 'complete_exit'], true) && $user->id === $by->id) {
            throw ValidationException::withMessages(['action' => 'Someone else must handle your own exit.']);
        }
        switch ($action) {
            case 'onboard':
                $need(['active'], 'They are not a current employee.');
                $profile->update(['stage' => 'onboarding']);
                break;
            case 'activate':
                $need(['onboarding'], 'They are not being onboarded.');
                if (! $profile->date_of_joining && empty($data['date_of_joining'])) {
                    throw ValidationException::withMessages(['date_of_joining' => 'Enter the joining date first.']);
                }
                $profile->update(['stage' => 'active', 'date_of_joining' => $data['date_of_joining'] ?? $profile->date_of_joining]);
                break;
            case 'start_exit':
                $need(['onboarding', 'active', 'notice'], 'They have already left.');
                if ($profile->date_of_joining && $data['date_of_leaving'] < $profile->date_of_joining->toDateString()) {
                    throw ValidationException::withMessages(['date_of_leaving' => 'The last working day is before they joined ('.$profile->date_of_joining->format('j M Y').').']);
                }
                $profile->update([
                    'stage' => 'notice', 'date_of_leaving' => $data['date_of_leaving'], 'resigned_on' => $data['resigned_on'] ?? null,
                    'exit_type' => $data['exit_type'], 'exit_reason' => $data['exit_reason'] ?? null,
                ]);
                break;
            case 'cancel_exit':
                $need(['notice'], 'There is no exit to cancel.');
                $profile->update(['stage' => 'active'] + self::NO_EXIT);
                break;
            case 'complete_exit':
                $need(['notice'], 'Start the exit first.');
                $this->completeExit($user, $profile, (bool) ($data['force'] ?? false), $by);
                break;
            case 'rejoin':
                $need(['exited'], 'They are still with the company.');
                $profile->update(['stage' => 'onboarding', 'date_of_joining' => $data['date_of_joining'], 'checklist' => null] + self::NO_EXIT);
                break;
        }
        Audit::log("employee.$action", $profile);

        return $profile;
    }

    private const NO_EXIT = ['date_of_leaving' => null, 'resigned_on' => null, 'exit_type' => null, 'exit_reason' => null];

    private function completeExit(User $user, EmployeeProfile $profile, bool $force, User $by): void
    {
        $today = CarbonImmutable::now(Tenant::cached($user->tenant_id)->timezone)->toDateString();
        if ($profile->date_of_leaving->toDateString() > $today) {
            throw ValidationException::withMessages(['action' => 'Their last working day is '.$profile->date_of_leaving->format('j M Y').'. Complete the exit after that, or change the date.']);
        }
        $open = collect($this->checklist($user, $profile))->where('blocks', true)->where('done', false);
        if ($open->isNotEmpty() && ! $force) {
            throw ValidationException::withMessages(['checklist' => 'Still open: '.$open->map(fn ($i) => $i['label'].($i['detail'] ? " ({$i['detail']})" : ''))->implode('; ').'.']);
        }
        $profile->update(['stage' => 'exited']);
        if ($user->status === 'inactive') {
            return;
        }
        // Switching a login off is the admin's right; HR completing an exit asks them to.
        if ($by->can('users.manage')) {
            $user->update(['status' => 'inactive']);
            Sessions::revokeAll($user);
        } else {
            $this->notifications->notifyRoles(['admin'], 'employee_exited', 'Switch off a login', "{$user->name} has left. Their login is still active: deactivate it under Team.", ['user_id' => $user->id]);
        }
    }

    /** Documents running out within this many days, or already expired, for people still here. */
    public function expiringDocuments(int $days = 30): Collection
    {
        return EmployeeDocument::whereNotNull('expires_on')->whereDate('expires_on', '<=', now()->addDays($days)->toDateString())
            ->whereNotIn('user_id', EmployeeProfile::where('stage', 'exited')->select('user_id'))->orderBy('expires_on')->limit(20)->get();
    }

    private static function rupees(float $paise): int
    {
        return (int) (round($paise / 100) * 100);
    }
}
