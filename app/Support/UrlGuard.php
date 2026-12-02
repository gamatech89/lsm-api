<?php

namespace App\Support;

/**
 * SSRF guard shared by every place that fetches a URL on a user's behalf
 * (site review proxy, update check). A URL is blocked unless it is http(s)
 * and every address its host resolves to is public. Fails closed.
 */
final class UrlGuard
{
    private const ALLOWED_SCHEMES = ['http', 'https'];

    /** @var (callable(string): array<int, string>)|null */
    private static $resolver = null;

    /**
     * Test seam: replace DNS resolution. fn(string $host): array of IPs. Null restores gethostbynamel.
     */
    public static function resolveUsing(?callable $resolver): void
    {
        self::$resolver = $resolver;
    }

    public static function isBlocked(string $url): bool
    {
        $parts = parse_url($url);
        if (! $parts || empty($parts['host'])) {
            return true;
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        if (! in_array($scheme, self::ALLOWED_SCHEMES, true)) {
            return true;
        }

        // Strip brackets from IPv6 literals, e.g. [::1]
        $host = trim($parts['host'], '[]');

        // IP literal → validate directly; hostname → validate ALL resolved A records.
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips = [$host];
        } else {
            $ips = self::$resolver !== null ? (self::$resolver)($host) : (gethostbynamel($host) ?: []);
        }

        if (empty($ips)) {
            return true; // fail closed when resolution fails
        }

        foreach ($ips as $ip) {
            $public = filter_var(
                $ip,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            );
            if ($public === false) {
                return true; // any private/reserved address → block the whole request
            }
        }

        return false;
    }
}
