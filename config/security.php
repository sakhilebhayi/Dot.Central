<?php

return [
    /*
    | Strict-Transport-Security max-age in seconds, sent on HTTPS responses only. 0 turns it off. No includeSubDomains or
    | preload: the other Dot platforms sit on neighbouring subdomains and set their own.
    */
    'hsts_seconds' => (int) env('SECURITY_HSTS_SECONDS', 15552000),   // 180 days

    /*
    | The Content-Security-Policy is ENFORCED with a fresh nonce per response (App\Http\Middleware\SecurityHeaders). Set this
    | to true only to fall back to report-only while a violation is investigated; reports go to /csp-report either way.
    */
    'csp_report_only' => (bool) env('SECURITY_CSP_REPORT_ONLY', false),
];
