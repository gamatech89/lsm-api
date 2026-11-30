<?php

namespace App\Services\UpdateCheck;

/**
 * Compares the plugin's PHP error list before and after an update.
 * Fatal errors count when their hash is new or their count went up.
 * Warnings and notices count only when new AND from the code just updated,
 * so old warnings that recur on every page (or drop out of the plugin's
 * 100-entry list and come back) don't turn every check yellow.
 */
final class PhpErrorDiff
{
    /**
     * @return array<string, array{type: string, count: int, plugin: ?string, file: ?string}>|null
     */
    public static function snapshot(?array $list): ?array
    {
        if (! is_array($list)) {
            return null;
        }

        $out = [];
        foreach ($list as $e) {
            if (! is_array($e) || empty($e['hash'])) {
                continue;
            }
            $out[(string) $e['hash']] = [
                'type' => (string) ($e['type'] ?? ''),
                'count' => (int) ($e['count'] ?? 1),
                'plugin' => isset($e['plugin_slug']) && $e['plugin_slug'] !== '' ? (string) $e['plugin_slug'] : null,
                'file' => isset($e['file']) ? (string) $e['file'] : null,
            ];
        }

        return $out;
    }

    public static function findings(?array $before, ?array $after, string $action, ?string $target): array
    {
        if ($before === null || $after === null) {
            return [];
        }

        $findings = [];
        foreach ($after as $hash => $e) {
            $old = $before[$hash] ?? null;
            $type = $e['type'] ?? '';

            if ($type === 'fatal') {
                if ($old === null || (int) $e['count'] > (int) $old['count']) {
                    $findings[] = self::finding('new_fatal', 'fatal error', $e['plugin'] ?? null);
                }
                continue;
            }

            if (in_array($type, ['warning', 'notice'], true) && $old === null && self::fromUpdatedCode($e, $action, $target)) {
                $findings[] = self::finding('new_warning', $type, $e['plugin'] ?? null);
            }
        }

        return $findings;
    }

    private static function fromUpdatedCode(array $e, string $action, ?string $target): bool
    {
        $file = str_replace('\\', '/', (string) ($e['file'] ?? ''));
        $plugin = $e['plugin'] ?? null;

        return match ($action) {
            'plugin' => $target !== null && ($plugin === $target || str_contains($file, "/plugins/{$target}/")),
            'theme' => $target !== null && str_contains($file, "/themes/{$target}/"),
            'plugins_all' => $plugin !== null,
            default => false, // core: only fatal errors count
        };
    }

    private static function finding(string $rule, string $what, ?string $plugin): array
    {
        $text = "PHP errors: 1 new {$what}" . ($plugin !== null ? " in plugin \"{$plugin}\"" : '');

        return ['target' => 'php_errors', 'level' => 'warning', 'rule' => $rule, 'text' => $text];
    }
}
