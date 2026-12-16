<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Weekend days
    |--------------------------------------------------------------------------
    |
    | ISO-8601 day numbers (1 = Monday ... 7 = Sunday) on which the school is
    | closed. They are skipped when counting leave days and are hidden from the
    | timetable unless periods are scheduled on them.
    |
    | Bangladesh: Friday and Saturday ("5,6"). Saturday and Sunday: "6,7".
    |
    */

    'weekend_days' => array_values(array_filter(
        array_map('intval', explode(',', (string) env('SCHOOL_WEEKEND_DAYS', '5,6'))),
        fn (int $d) => $d >= 1 && $d <= 7,
    )),

];
