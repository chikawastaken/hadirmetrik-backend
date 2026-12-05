<?php

return [
    'leave' => [
        // Organisation defaults from docs/architecture.md §6.4.
        'annual_quota_days' => (int) env('LEAVE_ANNUAL_QUOTA_DAYS', 12),
        'max_izin_per_month' => (int) env('LEAVE_MAX_IZIN_PER_MONTH', 2),
        'max_special_days' => (int) env('LEAVE_MAX_SPECIAL_DAYS', 3),
    ],

    'reporting' => [
        'timezone' => env('REPORTING_TIMEZONE', 'Asia/Jakarta'),
    ],

    'payroll' => [
        // Organisation defaults from docs/architecture.md §6.4 and §18.
        'pay_date_day' => (int) env('PAYROLL_PAY_DATE_DAY', 25),
        'overtime_hourly_rate' => (float) env('PAYROLL_OVERTIME_HOURLY_RATE', 40000),
        'overtime_flag_hours' => (float) env('PAYROLL_OVERTIME_FLAG_HOURS', 20),
        'late_penalty_amount' => (float) env('PAYROLL_LATE_PENALTY_AMOUNT', 25000),
        'late_grace_minutes' => (int) env('PAYROLL_LATE_GRACE_MINUTES', 5),
        'working_days' => array_values(array_filter(array_map(
            'intval',
            explode(',', (string) env('PAYROLL_WORKING_DAYS', '1,2,3,4,5')),
        ))),
    ],
];
