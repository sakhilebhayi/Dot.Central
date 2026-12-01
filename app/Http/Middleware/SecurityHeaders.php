<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baseline browser protections on every response (EA-1, finding S-03). A header the route already set is left alone.
 * Ported from Dot.Design's R-45 middleware; differences are noted inline.
 *
 * Content-Security-Policy is ENFORCED and built per response around a fresh nonce:
 *  - scripts run only from this origin or carrying the nonce (Vite tags and Livewire's tags pick it up through
 *    Vite::useCspNonce; the one inline script, the error pages' theme line, carries it explicitly). No 'unsafe-inline'
 *    for scripts, ever;
 *  - 'unsafe-eval' is added ONLY to pages that ship Livewire's bundled Alpine (it evaluates x-data with new Function);
 *  - styles allow inline <style> and style attributes: the guest, claim, welcome and error layouts carry their own
 *    <style> block (an error page must render without the Vite build) and Livewire injects <style> at runtime;
 *  - no external host for anything except form-action, which also allows InfoDot: signing out (/sso/logout, a POST)
 *    redirects to InfoDot's end-session endpoint, and browsers apply form-action to that redirect;
 *  - the control room is never framed: frame-ancestors 'none' plus X-Frame-Options DENY (clickjacking of control actions).
 *
 * HSTS is sent on HTTPS requests only, without includeSubDomains (sibling platforms set their own).
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        // The nonce must exist before the view renders (inside $next): Vite and Livewire read it while writing tags.
        $nonce = base64_encode(random_bytes(16));
        $request->attributes->set('csp_nonce', $nonce);
        app(Vite::class)->useCspNonce($nonce);

        $response = $next($request);

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => implode(', ', [
                'camera=()', 'microphone=()', 'geolocation=()', 'payment=()', 'usb=()', 'bluetooth=()', 'serial=()', 'hid=()', 'midi=()',
                'display-capture=()', 'accelerometer=()', 'gyroscope=()', 'magnetometer=()', 'interest-cohort=()',
            ]),
            'Cross-Origin-Opener-Policy' => 'same-origin',
        ];

        if ($this->isHtml($response)) {
            $policy = $this->policy($nonce, $request->isSecure(), $this->shipsAlpine($response));
            $headers[config('security.csp_report_only', false) ? 'Content-Security-Policy-Report-Only' : 'Content-Security-Policy'] = $policy;
        }

        if ($request->isSecure() && config('security.hsts_seconds', 0) > 0) {
            $headers['Strict-Transport-Security'] = 'max-age='.(int) config('security.hsts_seconds');
        }

        // Signed-in pages are a company's control room: search engines have no business with them.
        if ($request->user() !== null) {
            $headers['X-Robots-Tag'] = 'noindex, nofollow';
        }

        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        $response->headers->remove('X-Powered-By');
        // PHP's own banner, added outside the response object. Only while headers can still change: after a streamed
        // response (Livewire wire:stream) has flushed output, header_remove() raises "headers already sent".
        if (! headers_sent()) {
            header_remove('X-Powered-By');
        }

        return $response;
    }

    /** @return non-empty-string */
    private function policy(string $nonce, bool $secure, bool $alpine): string
    {
        $scripts = "'self' 'nonce-{$nonce}'".($alpine ? " 'unsafe-eval'" : '');

        $directives = [
            "default-src 'self'",
            "script-src {$scripts}",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data:",
            "font-src 'self'",
            "connect-src 'self'",
            "frame-src 'none'",
            "object-src 'none'",
            "base-uri 'self'",
            trim("form-action 'self' ".$this->infoDotOrigin()),
            "frame-ancestors 'none'",
            'report-uri /csp-report',
        ];

        if ($secure) {
            $directives[] = 'upgrade-insecure-requests';
        }

        return implode('; ', $directives);
    }

    /** InfoDot's origin (scheme://host[:port]) for the sign-out redirect, or '' when it is not a usable https/http URL. */
    private function infoDotOrigin(): string
    {
        $parts = parse_url((string) config('ecosystem.platforms.infodot.url', ''));
        $scheme = $parts['scheme'] ?? null;
        $host = $parts['host'] ?? null;

        if (! in_array($scheme, ['https', 'http'], true) || ! is_string($host) || ! preg_match('/^[a-z0-9.-]+$/i', $host)) {
            return '';
        }

        return $scheme.'://'.strtolower($host).(isset($parts['port']) ? ':'.(int) $parts['port'] : '');
    }

    private function isHtml(Response $response): bool
    {
        $type = (string) $response->headers->get('Content-Type', '');

        return $type === '' || str_contains($type, 'text/html');
    }

    /** True when the page carries Livewire's script bundle (Alpine and its expression evaluator). */
    private function shipsAlpine(Response $response): bool
    {
        $content = $response->getContent();

        return is_string($content) && (
            str_contains($content, 'livewireScriptConfig')
            || str_contains($content, '/livewire/livewire')
            || str_contains($content, 'wire:snapshot')
            || str_contains($content, 'wire:id=')
        );
    }
}
