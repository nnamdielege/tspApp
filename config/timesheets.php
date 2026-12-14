<?php

return [
    /*
     * Timezone used to derive business dates (a run's work date, a driver's
     * clock-on date) and to read admin-entered times. Timestamps are stored in
     * app.timezone (UTC); dates are always derived in this zone.
     */
    'timezone' => env('TIMESHEETS_TIMEZONE', 'Australia/Brisbane'),

    /*
     * When false (default), no rate or cost fields are included in any
     * driver-facing API response.
     */
    'expose_costs_to_drivers' => (bool) env('TIMESHEETS_EXPOSE_COSTS_TO_DRIVERS', false),

    /*
     * A timesheet clocked on (started_at set, finished_at empty) for longer
     * than this many hours is flagged "Open > Nh" on the admin index.
     */
    'stale_open_hours' => (int) env('TIMESHEETS_STALE_OPEN_HOURS', 14),

    /*
     * effective_from of the Cargo Bear rate card created by CargoBearSeeder
     * (only when the partner has no card yet; existing cards are never changed).
     */
    'cargo_bear_effective_from' => env('TIMESHEETS_CARGO_BEAR_EFFECTIVE_FROM', '2026-01-01'),

    /* Longest allowed shift span (finish - start), in minutes. */
    'max_shift_minutes' => 24 * 60,
];
