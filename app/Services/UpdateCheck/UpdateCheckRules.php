<?php

namespace App\Services\UpdateCheck;

/**
 * Compares the before and after snapshots of one update check and turns the
 * differences into findings, then a verdict. Pure: no HTTP, no database.
 *
 * Snapshot: ['pages' => [path => probe], 'login' => probe, 'admin' => probe,
 *            'php_errors' => ?array, 'activity_marker' => ?string, 'complete' => bool]
 * Probe:    ProbeResult::toArray() (status, bytes, title, flags, ms, final_host, location, error)
 * Finding:  ['target' => string, 'level' => broken|warning|known|blocked, 'rule' => string, 'text' => string]
 */
final class UpdateCheckRules
{
    public const BROKEN = 'broken';
    public const WARNING = 'warning';
    public const KNOWN = 'known';
    public const BLOCKED = 'blocked';

    private const ERROR_FLAGS = ['error_page', 'critical_error', 'db_error', 'maintenance', 'fatal_text'];

    private const MIN_BYTES = 512;
    private const SHRINK_RATIO = 0.3;
    private const SIZE_CHANGE_RATIO = 0.5;
    private const SLOW_MS = 8000;
    private const SLOW_FACTOR = 3;

    private const SINCE = ' (was a normal page before the update)';

    public static function compare(?array $before, array $after): array
    {
        $baseline = $before !== null && ($before['complete'] ?? true) !== false;
        $findings = [];

        foreach ($after['pages'] ?? [] as $path => $a) {
            $b = $baseline ? ($before['pages'][$path] ?? null) : null;
            array_push($findings, ...self::page((string) $path, $b, $a, $baseline));
        }

        if (isset($after['login'])) {
            array_push($findings, ...self::special('login', $baseline ? ($before['login'] ?? null) : null, $after['login'], $baseline));
        }
        if (isset($after['admin'])) {
            array_push($findings, ...self::special('admin', $baseline ? ($before['admin'] ?? null) : null, $after['admin'], $baseline));
        }

        return $findings;
    }

    public static function verdict(array $findings, array $after): string
    {
        $levels = array_column($findings, 'level');

        $checkable = array_map('strval', array_keys($after['pages'] ?? []));
        if (isset($after['login'])) {
            $checkable[] = 'login';
        }
        $blocked = array_unique(array_map(
            fn ($f) => (string) $f['target'],
            array_filter($findings, fn ($f) => $f['level'] === self::BLOCKED)
        ));
        if ($checkable !== [] && array_diff($checkable, $blocked) === []) {
            return 'failed';
        }

        if (in_array(self::BROKEN, $levels, true)) {
            return 'broken';
        }
        if (in_array(self::WARNING, $levels, true) || in_array(self::KNOWN, $levels, true)) {
            return 'warning';
        }

        return 'ok';
    }

    /**
     * @return array<int, string>
     */
    public static function brokenTargets(array $findings): array
    {
        $targets = [];
        foreach ($findings as $f) {
            if ($f['level'] === self::BROKEN && ! in_array($f['target'], $targets, true)) {
                $targets[] = $f['target'];
            }
        }

        return $targets;
    }

    public static function label(string $target): string
    {
        return match ($target) {
            '/' => 'Homepage',
            'login' => 'Login page',
            'admin' => 'Admin area',
            'php_errors' => 'PHP errors',
            default => $target,
        };
    }

    // ---------------------------------------------------------------------

    private static function page(string $path, ?array $b, array $a, bool $baseline): array
    {
        $label = self::label($path);

        if (self::blocked($a)) {
            return [self::finding($path, self::BLOCKED, 'blocked', "{$label}: could not check this page (the site blocks the checker)")];
        }

        $hasBefore = $baseline && $b !== null;
        if ($hasBefore && self::realError($b) && self::realError($a)) {
            return [self::finding($path, self::KNOWN, 'known', "{$label}: already like this before the update" . self::describe($a))];
        }

        $wasNormal = $hasBefore && self::normal($b);
        $since = $wasNormal ? self::SINCE : '';

        $broken = self::brokenPageRule($label, $b, $a, $hasBefore, $wasNormal, $since);
        if ($broken !== null) {
            return [self::finding($path, self::BROKEN, $broken[0], $broken[1])];
        }

        if (! $wasNormal || ! self::normal($a)) {
            return [];
        }

        $warnings = [];
        if (($b['title'] ?? null) !== ($a['title'] ?? null)) {
            $warnings[] = self::finding($path, self::WARNING, 'title_changed',
                sprintf('%s: title changed from "%s" to "%s"', $label, $b['title'] ?? '', $a['title'] ?? ''));
        }
        $bb = (int) $b['bytes'];
        $ab = (int) $a['bytes'];
        if ($bb > 0 && abs($ab - $bb) / $bb > self::SIZE_CHANGE_RATIO) {
            $warnings[] = self::finding($path, self::WARNING, 'size_changed',
                sprintf('%s: page size changed by %d %%', $label, (int) round(($ab - $bb) / $bb * 100)));
        }
        if (self::has($a, 'php_warning') && ! self::has($b, 'php_warning')) {
            $warnings[] = self::finding($path, self::WARNING, 'php_warning_text', "{$label}: PHP warning text in the page");
        }
        $bm = max(1, (int) $b['ms']);
        if ((int) $a['ms'] > self::SLOW_MS && (int) $a['ms'] > self::SLOW_FACTOR * $bm) {
            $warnings[] = self::finding($path, self::WARNING, 'slow',
                sprintf('%s: slow answer (%.1f s, was %.1f s)', $label, $a['ms'] / 1000, $bm / 1000));
        }

        return $warnings;
    }

    /**
     * The single most specific broken rule for a page, or null.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function brokenPageRule(string $label, ?array $b, array $a, bool $hasBefore, bool $wasNormal, string $since): ?array
    {
        $status = $a['status'] ?? null;

        if (self::has($a, 'error_page')) {
            return ['error_page', "{$label}: WordPress error page{$since}"];
        }
        if (self::has($a, 'critical_error')) {
            return ['critical_error', "{$label}: WordPress critical error{$since}"];
        }
        if (self::has($a, 'db_error')) {
            return ['db_error', "{$label}: database connection error{$since}"];
        }
        if (self::has($a, 'maintenance')) {
            return ['maintenance', "{$label}: stuck in WordPress maintenance mode{$since}"];
        }
        if (self::has($a, 'fatal_text')) {
            return ['fatal_text', "{$label}: PHP fatal error in the page{$since}"];
        }
        if ($status === null) {
            return ['no_answer', "{$label}: no answer (" . ($a['error'] ?? 'unknown error') . "){$since}"];
        }
        if ($status >= 500) {
            return ['server_error', "{$label}: server error {$status}{$since}"];
        }
        if ($wasNormal && $status >= 400) {
            return ['now_4xx', "{$label}: answers {$status}{$since}"];
        }
        // The probe returns a 3xx only when it still redirects after 3 hops (or has no Location):
        // visitors get "too many redirects". Fine if it was exactly like this before.
        if ($status >= 300 && $status < 400 && ! ($hasBefore && ($b['status'] ?? 0) >= 300 && ($b['status'] ?? 0) < 400)) {
            return ['redirect_loop', "{$label}: endless redirect (still redirecting after 3 redirects){$since}"];
        }
        if ($wasNormal && ! self::sameHost($b['final_host'] ?? null, $a['final_host'] ?? null)) {
            return ['other_host', "{$label}: now redirects to " . ($a['final_host'] ?? 'another site')];
        }
        if ($status >= 200 && $status < 300) {
            if ((int) $a['bytes'] < self::MIN_BYTES && ! ($hasBefore && (int) ($b['bytes'] ?? 0) < self::MIN_BYTES)) {
                return ['too_small', "{$label}: almost empty page ({$a['bytes']} bytes){$since}"];
            }
            if ($wasNormal && (int) $b['bytes'] >= self::MIN_BYTES && (int) $a['bytes'] < self::SHRINK_RATIO * (int) $b['bytes']) {
                return ['shrank', "{$label}: page shrank from {$b['bytes']} to {$a['bytes']} bytes"];
            }
            if (self::has($a, 'no_html_end') && ! ($hasBefore && self::has($b, 'no_html_end'))) {
                return ['cut_off', "{$label}: page is cut off (no </html>){$since}"];
            }
        }

        return null;
    }

    /**
     * Login page and admin area: compared with their own state before.
     */
    private static function special(string $target, ?array $b, array $a, bool $baseline): array
    {
        $label = self::label($target);

        if (self::blocked($a)) {
            return [self::finding($target, self::BLOCKED, 'blocked', "{$label}: could not check this page (the site blocks the checker)")];
        }
        if (! self::realError($a)) {
            return [];
        }

        $hasBefore = $baseline && $b !== null;
        if ($hasBefore && self::realError($b)) {
            return [self::finding($target, self::KNOWN, 'known', "{$label}: already like this before the update" . self::describe($a))];
        }

        $workedBefore = $target === 'login'
            ? self::has($b ?? [], 'login_form')
            : in_array((int) ($b['status'] ?? 0), [200, 301, 302, 303, 307, 308], true);

        if ($hasBefore && ! $workedBefore) {
            return []; // e.g. hidden login (404 before): nothing to compare with
        }

        $rule = $target === 'login' ? 'login_broken' : 'admin_broken';
        $text = $hasBefore
            ? "{$label}: error since the update" . self::describe($a)
            : "{$label}: error" . self::describe($a);

        return [self::finding($target, self::BROKEN, $rule, $text)];
    }

    private static function blocked(array $p): bool
    {
        return in_array($p['status'] ?? null, [401, 403, 429], true) || self::has($p, 'challenge');
    }

    private static function realError(array $p): bool
    {
        if (self::blocked($p)) {
            return false;
        }
        $status = $p['status'] ?? null;

        return $status === null || $status >= 500 || array_intersect(self::ERROR_FLAGS, $p['flags'] ?? []) !== [];
    }

    private static function normal(array $p): bool
    {
        $status = $p['status'] ?? null;

        return $status !== null && $status >= 200 && $status < 300 && ! self::realError($p);
    }

    private static function has(array $p, string $flag): bool
    {
        return in_array($flag, $p['flags'] ?? [], true);
    }

    private static function sameHost(?string $x, ?string $y): bool
    {
        $norm = fn (?string $h) => preg_replace('/^www\./', '', strtolower((string) $h));

        return $norm($x) === $norm($y);
    }

    private static function describe(array $p): string
    {
        foreach (self::ERROR_FLAGS as $flag) {
            if (self::has($p, $flag)) {
                return ' (' . str_replace('_', ' ', $flag) . ')';
            }
        }

        return ($p['status'] ?? null) === null ? ' (no answer)' : " ({$p['status']})";
    }

    private static function finding(string $target, string $level, string $rule, string $text): array
    {
        return ['target' => $target, 'level' => $level, 'rule' => $rule, 'text' => $text];
    }
}
