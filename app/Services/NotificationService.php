<?php

namespace App\Services;

use App\Jobs\SendNotification;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\NotificationLog;
use App\Models\NotificationTemplate;
use App\Models\ServiceJob;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WebPushSubscription;
use App\Services\Messaging\NotificationDelivery;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Event notifications (§5.12). Every message is written to notification_logs
 * first, so delivery status is visible per tenant, then sent right after the response (NotificationDelivery).
 */
class NotificationService
{
    public const DEFAULT_TEMPLATES = [
        'job_created' => 'Dear {customer_name}, your service request {call_id} has been registered with {company}. We will contact you shortly.',
        'technician_assigned' => 'Dear {customer_name}, technician {technician_name} ({technician_phone}) has been assigned to your request {call_id}. Scheduled: {scheduled_at}.',
        'job_completed' => 'Dear {customer_name}, your service request {call_id} is completed. Invoice {invoice_number}: {amount}, balance {balance}. {pay_link}',
        // Warranty / free service: no bill was made, so no invoice number or ₹0 amount is quoted.
        'job_completed_no_charge' => 'Dear {customer_name}, your service request {call_id} is completed. There is nothing to pay. Thank you - {company}.',
        'payment_link' => 'Dear {customer_name}, please pay {balance} for invoice {invoice_number} ({company}): {pay_link}',
        'payment_received' => 'Dear {customer_name}, we received {amount} for invoice {invoice_number}. Receipt {receipt_number}. Thank you - {company}.',
        'followup_reminder' => 'Dear {customer_name}, a follow-up service {call_id} is scheduled on {scheduled_at}. - {company}',
        'location_request' => 'Dear {customer_name}, please share your location for service request {call_id} so our technician can reach you: {location_link} - {company}',
        'otp' => '{otp} is your {company} verification code. It expires in 5 minutes. Do not share it with anyone.',
    ];

    public const EVENTS = ['job_created', 'technician_assigned', 'job_completed', 'job_completed_no_charge', 'payment_link', 'payment_received', 'followup_reminder', 'location_request'];

    /** Customer SMS / WhatsApp for a job event (FR-12.2). */
    public function notifyCustomer(ServiceJob $job, string $event, array $vars = []): void
    {
        $tenant = app(TenantContext::class)->tenant() ?? Tenant::find($job->tenant_id);
        $job->loadMissing(['customer', 'technician']);
        $customer = $job->customer;
        if (! $tenant || ! $customer?->phone) {
            return;
        }

        $vars = array_merge([
            'customer_name' => $customer->name,
            'call_id' => $job->crm_call_id,
            'company' => $tenant->name,
            'technician_name' => $job->technician?->name ?? '-',
            'technician_phone' => $job->technician?->phone ?? '-',
            'scheduled_at' => $job->scheduled_at?->timezone($tenant->timezone)->format('d M Y, h:i A') ?? 'to be confirmed',
        ], $vars);

        $this->bestEffort(fn () => $this->sendToCustomer($tenant, $customer, $event, $vars, ['job_id' => $job->id]));
    }

    /** Customer message about an invoice: via its job, or directly for a walk-in bill (no job). */
    public function notifyInvoiceCustomer(Invoice $invoice, string $event, array $vars = []): void
    {
        $invoice->loadMissing(['job', 'customer']);
        if ($invoice->job) {
            $this->notifyCustomer($invoice->job, $event, $vars);

            return;
        }
        $tenant = app(TenantContext::class)->tenant() ?? Tenant::find($invoice->tenant_id);
        $customer = $invoice->customer;
        if (! $tenant || ! $customer?->phone) {
            return;
        }
        $vars = array_merge([
            'customer_name' => $customer->name,
            'call_id' => $invoice->invoice_number,
            'company' => $tenant->name,
            'technician_name' => '-',
            'technician_phone' => '-',
            'scheduled_at' => '-',
        ], $vars);

        $this->bestEffort(fn () => $this->sendToCustomer($tenant, $customer, $event, $vars, ['invoice_id' => $invoice->id]));
    }

    /** Email subject per event (the body is the same text as the SMS template). */
    public const EMAIL_SUBJECTS = [
        'job_created' => 'Service request {call_id} registered',
        'technician_assigned' => 'Technician assigned for {call_id}',
        'job_completed' => 'Service {call_id} completed',
        'job_completed_no_charge' => 'Service {call_id} completed',
        'payment_link' => 'Payment due for invoice {invoice_number}',
        'payment_received' => 'Payment received – thank you',
        'followup_reminder' => 'Follow-up service {call_id} scheduled',
        'location_request' => 'Please share your location for {call_id}',
    ];

    private function sendToCustomer(Tenant $tenant, Customer $customer, string $event, array $vars, array $data): void
    {
        foreach (['sms', 'whatsapp', 'email'] as $channel) {
            if (! $tenant->channelEnabled($channel)) {
                continue;
            }
            $recipient = $channel === 'email' ? $customer->email : $customer->phone;
            if (! $recipient) {
                continue;
            }
            // Email reuses the SMS wording unless the company saved an email-specific template.
            $body = $this->render($tenant, $event, $channel, $vars);
            if ($body === null) {
                continue;
            }
            $this->queue($tenant->id, [
                'customer_id' => $customer->id,
                'type' => $event,
                'channel' => $channel,
                'recipient' => $recipient,
                'title' => $channel === 'email' ? $this->subject($event, $vars, $tenant) : null,
                'message' => $body,
                'data' => $data,
            ]);
        }
    }

    private function subject(string $event, array $vars, Tenant $tenant): string
    {
        $subject = self::EMAIL_SUBJECTS[$event] ?? 'Update from {company}';
        foreach ($vars as $key => $value) {
            $subject = str_replace('{'.$key.'}', (string) $value, $subject);
        }

        return trim(preg_replace('/\{[a-z_]+\}/', '', $subject)).' – '.$tenant->name;
    }

    /** Staff in-app notification, plus push to their phones and the browsers they turned pop-ups on in (FR-12.1). */
    public function notifyUser(User $user, string $type, string $title, string $message, array $data = []): void
    {
        $this->bestEffort(fn () => $this->sendToUser($user, $type, $title, $message, $data));
    }

    private function sendToUser(User $user, string $type, string $title, string $message, array $data): void
    {
        $tenantId = $user->tenant_id;
        $inApp = NotificationLog::create([
            'tenant_id' => $tenantId,
            'user_id' => $user->id,
            'type' => $type,
            'channel' => 'in_app',
            'title' => $title,
            'message' => $message,
            'data' => $data,
            'status' => 'sent',
            'sent_at' => now(),
        ]);

        $tenant = $tenantId ? Tenant::find($tenantId) : null;
        if ($tenant && ! $tenant->channelEnabled('push')) {
            return;
        }
        foreach ($user->deviceTokens()->pluck('token') as $token) {
            $this->push($user, $token, $type, $title, $message, $data);
        }
        $this->pushToBrowsers($user, $type, $title, $message, $data + ['notification_id' => $inApp->id]);
    }

    /** Pop-ups in the browsers this person turned them on in. Returns how many. */
    public function pushToBrowsers(User $user, string $type, string $title, string $message, array $data = []): int
    {
        return $user->webPushSubscriptions()->get()
            ->each(fn (WebPushSubscription $browser) => $this->push($user, $browser->recipient(), $type, $title, $message, $data))
            ->count();
    }

    private function push(User $user, string $recipient, string $type, string $title, string $message, array $data): void
    {
        $this->queue($user->tenant_id, [
            'user_id' => $user->id,
            'type' => $type,
            'channel' => 'push',
            'recipient' => $recipient,
            'title' => $title,
            'message' => $message,
            'data' => $data,
        ]);
    }

    /** Notify every active user of the given roles in the current tenant. */
    public function notifyRoles(array $roles, string $type, string $title, string $message, array $data = []): void
    {
        User::inTenant()->whereIn('role', $roles)->where('status', 'active')->get()
            ->each(fn (User $u) => $this->notifyUser($u, $type, $title, $message, $data));
    }

    public function sendOtp(?Tenant $tenant, string $phone, string $code): void
    {
        $body = strtr(self::DEFAULT_TEMPLATES['otp'], ['{otp}' => $code, '{company}' => $tenant?->name ?? config('app.name')]);
        $this->queue($tenant?->id, [
            'type' => 'otp',
            'channel' => 'sms',
            'recipient' => $phone,
            'message' => $body,
        ]);
    }

    public function render(Tenant $tenant, string $event, string $channel, array $vars): ?string
    {
        $find = fn (string $ch) => NotificationTemplate::withoutGlobalScopes()
            ->where(['tenant_id' => $tenant->id, 'event' => $event, 'channel' => $ch])
            ->first();
        // Email has no templates of its own: it uses the company's SMS wording.
        $template = $find($channel === 'email' ? 'sms' : $channel);

        if ($template && ! $template->is_active) {
            return null;
        }
        $body = $template?->body ?? self::DEFAULT_TEMPLATES[$event] ?? null;
        if ($body === null) {
            return null;
        }
        $replacements = [];
        foreach ($vars as $key => $value) {
            $replacements['{'.$key.'}'] = (string) $value;
        }

        return trim(preg_replace('/\{[a-z_]+\}/', '', strtr($body, $replacements)));
    }

    /**
     * Notifications go out after the record is already saved: a failure here must not turn that save
     * into an error, or the user presses Save again and creates a duplicate.
     */
    private function bestEffort(callable $send): void
    {
        try {
            $send();
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function queue(?int $tenantId, array $attributes): void
    {
        $log = NotificationLog::create($attributes + ['tenant_id' => $tenantId, 'status' => 'queued']);
        if (! config('services.messaging.immediate')) {
            SendNotification::dispatch($log->id)->afterCommit();

            return;
        }
        DB::afterCommit(fn () => app(NotificationDelivery::class)->sendAfterResponse($log->id));
        // Only does something if the message above did not get through.
        SendNotification::dispatch($log->id)->afterCommit()->delay(30);
    }
}
