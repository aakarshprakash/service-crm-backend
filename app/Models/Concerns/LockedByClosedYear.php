<?php

namespace App\Models\Concerns;

use App\Models\Tenant;
use App\Support\BookYears;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * A money record dated in a closed financial year can't be added, changed or deleted, whichever screen or service
 * tries. The model says how in YEAR_LOCK: `date` (its date column), `utc` (that column is a UTC time), `fields` (what
 * the books are made from; anything else may still change, e.g. the paid amount of an old bill), `when` (only records
 * with these values count) and `error` (the form field a refusal belongs to).
 */
trait LockedByClosedYear
{
    public static function bootLockedByClosedYear(): void
    {
        static::creating(function (self $m) {
            $m->assertYearOpen($m->getAttributes(), $m->getAttribute(self::YEAR_LOCK['date']));
        });
        static::updating(function (self $m) {
            if ($m->isDirty([self::YEAR_LOCK['date'], ...self::YEAR_LOCK['fields']])) {
                $m->assertYearOpen($m->getRawOriginal(), $m->getOriginal(self::YEAR_LOCK['date']));
                $m->assertYearOpen($m->getAttributes(), $m->getAttribute(self::YEAR_LOCK['date']));
            }
        });
        static::deleting(function (self $m) {
            $m->assertYearOpen($m->getRawOriginal(), $m->getOriginal(self::YEAR_LOCK['date']));
        });
    }

    private function assertYearOpen(array $values, mixed $date): void
    {
        foreach (self::YEAR_LOCK['when'] ?? [] as $column => $value) {
            if (($values[$column] ?? null) !== $value) {
                return;
            }
        }
        $tenantId = $this->tenant_id ?? app(TenantContext::class)->id();
        $date ??= $this->created_at;
        if (! $date || ! $tenantId) {
            return;
        }
        $tenant = Tenant::cached((int) $tenantId);
        if (! BookYears::closedThrough($tenant)) {
            return;
        }
        $date = CarbonImmutable::parse($date);
        $day = ((self::YEAR_LOCK['utc'] ?? false) ? $date->timezone($tenant->timezone) : $date)->toDateString();
        if (BookYears::isClosed($tenant, $day)) {
            throw ValidationException::withMessages([self::YEAR_LOCK['error'] ?? self::YEAR_LOCK['date'] => BookYears::closedMessage($tenant, $day)]);
        }
    }
}
