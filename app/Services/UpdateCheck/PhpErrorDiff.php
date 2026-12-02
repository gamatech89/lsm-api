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

    /**
     * @param  array<int, string>|null  $updatingPlugins  slugs that had a pending update (update all);
     *                                                     null = unknown, then warnings don't count
     */
    public static function findings(?array $before, ?array $after, string $action, ?string $target, ?array $updatingPlugins = null): array
    {
        if ($before === null || $after === null) {
            return [];
        }

        // One line per (rule, kind, plugin) with a count: a broken plugin often logs several entries.
        $groups = [];
        foreach ($after as $hash => $e) {
            $old = $before[$hash] ?? null;
            $type = $e['type'] ?? '';

            if ($type === 'fatal') {
                if ($old === null || (int) $e['count'] > (int) $old['count']) {
                    self::bump($groups, 'new_fatal', 'fatal error', $e['plugin'] ?? null);
                }
                continue;
            }

            if (in_array($type, ['warning', 'notice'], true) && $old === null && self::fromUpdatedCode($e, $action, $target, $updatingPlugins)) {
                self::bump($groups, 'new_warning', $type, $e['plugin'] ?? null);
            }
        }

        return array_map(fn ($g) => self::finding($g['rule'], $g['what'], $g['plugin'], $g['n']), array_values($groups));
    }

    private static function fromUpdatedCode(array $e, string $action, ?string $target, ?array $updatingPlugins): bool
    {
        $file = str_replace('\\', '/', (string) ($e['file'] ?? ''));
        $plugin = $e['plugin'] ?? null;

        return match ($action) {
            'plugin' => $target !== null && ($plugin === $target || str_contains($file, "/plugins/{$target}/")),
            'theme' => $target !== null && str_contains($file, "/themes/{$target}/"),
            'plugins_all' => $plugin !== null && is_array($updatingPlugins) && in_array($plugin, $updatingPlugins, true),
            default => false, // core: only fatal errors count
        };
    }

    private static function bump(array &$groups, string $rule, string $what, ?string $plugin): void
    {
        $key = $rule . '|' . $what . '|' . ($plugin ?? '');
        $groups[$key] ??= ['rule' => $rule, 'what' => $what, 'plugin' => $plugin, 'n' => 0];
        $groups[$key]['n']++;
    }

    private static function finding(string $rule, string $what, ?string $plugin, int $n = 1): array
    {
        $text = "PHP errors: {$n} new {$what}" . ($n > 1 ? 's' : '') . ($plugin !== null ? " in plugin \"{$plugin}\"" : '');

        return ['target' => 'php_errors', 'level' => 'warning', 'rule' => $rule, 'text' => $text];
    }
}
