<?php

namespace App\Services\UpdateCheck;

use App\Models\UpdateCheck;

/**
 * The site check result as Markdown for the AI tools' answers.
 */
final class UpdateCheckSummary
{
    private const MAX_FINDINGS = 8;
    private const ORDER = ['broken' => 0, 'warning' => 1, 'known' => 2, 'blocked' => 3];

    public static function markdown(UpdateCheck $check): string
    {
        $word = match ($check->status) {
            UpdateCheck::STATUS_OK => 'OK',
            UpdateCheck::STATUS_WARNING => 'Have a look',
            UpdateCheck::STATUS_BROKEN => 'BROKEN',
            UpdateCheck::STATUS_FAILED => 'Could not check',
            default => 'still running',
        };

        $lines = ["**Site check after the update: {$word}**"];

        $findings = $check->findings ?? [];
        usort($findings, fn ($a, $b) => (self::ORDER[$a['level']] ?? 9) <=> (self::ORDER[$b['level']] ?? 9));
        foreach (array_slice($findings, 0, self::MAX_FINDINGS) as $f) {
            $lines[] = '- ' . $f['text'];
        }
        if (count($findings) > self::MAX_FINDINGS) {
            $lines[] = '…and ' . (count($findings) - self::MAX_FINDINGS) . ' more';
        }

        if ($check->status === UpdateCheck::STATUS_FAILED && $check->reason) {
            $lines[] = 'Reason: ' . $check->reason;
        }
        if (in_array('update_not_reported', $check->notes ?? [], true)) {
            $lines[] = 'Note: the update did not report back.';
        }

        return implode("\n", $lines);
    }
}
