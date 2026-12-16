<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Carbon\CarbonPeriod;

/** School days and weekends, as set in config/school.php. */
class SchoolCalendar
{
    /** @return array<int> ISO day numbers (1 = Monday ... 7 = Sunday). */
    public static function weekendDays(): array
    {
        return config('school.weekend_days', [6, 7]);
    }

    public static function isWeekend(CarbonInterface $date): bool
    {
        return in_array($date->dayOfWeekIso, self::weekendDays(), true);
    }

    /** School days between two dates, inclusive, as "Y-m-d". @return array<string> */
    public static function schoolDays(string $start, string $end): array
    {
        return collect(CarbonPeriod::create($start, $end))
            ->reject(fn (CarbonInterface $d) => self::isWeekend($d))
            ->map(fn (CarbonInterface $d) => $d->toDateString())
            ->values()
            ->all();
    }

    /** The date itself, or the next school day (or previous one, with $step = -1). */
    public static function nearestSchoolDay(CarbonInterface $date, int $step = 1): CarbonInterface
    {
        while (self::isWeekend($date)) {
            $date = $date->addDays($step);
        }

        return $date;
    }
}
