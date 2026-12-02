<?php

// EA-5 (P-04): how long the fast-growing operational tables are kept. Nothing is deleted unless RETENTION_ENABLED=true: the periods
// are the owner's to approve (they are recorded in the privacy record when approved), and until then the command only reports what
// it would delete. Audit, shifts, line-ups, hour readings and equipment status history are deliberately not listed: they are records
// (the line-up reads the latest status event of a machine, whatever its age).
return [
    'enabled' => (bool) env('RETENTION_ENABLED', false),

    // Rows deleted per statement, so a prune never holds the write lock for long on SQLite.
    'chunk' => 500,

    // Most rows removed per table per run; the next run continues.
    'max_per_run' => 20000,

    'days' => [
        'equipment_metrics' => (int) env('RETENTION_METRICS_DAYS', 90),
        'integration_sync_runs' => (int) env('RETENTION_SYNC_RUNS_DAYS', 90),
        'integration_webhook_deliveries' => (int) env('RETENTION_WEBHOOK_DAYS', 30),
        'notifications_read' => (int) env('RETENTION_NOTIFICATIONS_DAYS', 180),
        'agent_usage_logs' => (int) env('RETENTION_AGENT_USAGE_DAYS', 365),
    ],
];
