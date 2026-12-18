<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Puts a time of day on a calendar day the user picked, in the company's timezone. */
class LocalDay
{
    /** The picked day (Y-m-d) at the same local time of day as $time, in UTC and never later than now. */
    public static function at(string $day, CarbonInterface $time, string $tz): CarbonImmutable
    {
        $at = CarbonImmutable::parse($day.' '.$time->copy()->timezone($tz)->format('H:i:s'), $tz);

        return ($at->isFuture() ? CarbonImmutable::now() : $at)->utc();
    }
}
