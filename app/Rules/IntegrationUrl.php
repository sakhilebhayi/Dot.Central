<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * An address Dot.Central may send a stored credential to (EA-3, finding S-04).
 *
 * The Mines and Memory connections hold bearer tokens that Central sends with every call, and the address is typed by
 * an administrator. Without a limit, any address could receive the token or be probed from the shared host (SSRF).
 * Accepted in production: https only, no user:password part, and a host on the allow-list (config
 * security.integration_hosts: exact hosts, or "*.example.com" for any subdomain). Local and test environments accept any
 * http(s) address so a developer can point at a local Dot.Mines.
 */
class IntegrationUrl implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $parts = is_string($value) ? parse_url($value) : false;
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';

        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            $fail('Enter a web address such as https://mines.infodot.co.za.');

            return;
        }

        if (app()->environment('local', 'testing')) {
            return;
        }

        if ($scheme !== 'https') {
            $fail('The address must start with https://.');

            return;
        }

        if (! self::hostAllowed($host)) {
            $fail('Dot.Central only connects to Dot ecosystem addresses ('.implode(', ', self::allowList()).'). Ask the owner to add another host.');
        }
    }

    public static function hostAllowed(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false || str_starts_with($host, '[')) {
            return false; // never a bare IP: that is how internal services are reached
        }

        foreach (self::allowList() as $allowed) {
            if (str_starts_with($allowed, '*.') ? str_ends_with($host, substr($allowed, 1)) : $host === $allowed) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    public static function allowList(): array
    {
        return array_values(array_filter(array_map(fn ($h) => strtolower(trim((string) $h)), (array) config('security.integration_hosts', []))));
    }
}
