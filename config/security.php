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

    /*
    | Hosts the Mines and Memory connections may point at (App\Rules\IntegrationUrl, EA-3): the connection tokens are
    | sent there. Comma-separated; "*.example.com" allows any subdomain. Bare IP addresses are never allowed.
    */
    'integration_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('INTEGRATION_ALLOWED_HOSTS', '*.infodot.co.za,infodot.co.za'))))),
];
