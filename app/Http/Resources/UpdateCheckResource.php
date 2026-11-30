<?php

namespace App\Http\Resources;

use App\Services\UpdateCheck\UpdateCheckRules;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Models\UpdateCheck
 */
class UpdateCheckResource extends JsonResource
{
    private const LEVEL_ORDER = ['broken' => 5, 'warning' => 4, 'known' => 3, 'blocked' => 2];

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'project_id' => $this->project_id,
            'trigger' => $this->trigger,
            'action' => $this->action,
            'target' => $this->target,
            'status' => $this->status,
            'waiting' => $this->isRunning() && in_array('waiting_for_update', $this->notes ?? [], true),
            'reason' => $this->reason,
            'notes' => $this->notes ?? [],
            'findings' => $this->findings ?? [],
            'targets' => $this->targets(),
            'update_result' => $this->update_result,
            'started_at' => $this->started_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
            'user' => $this->user ? ['id' => $this->user->id, 'name' => $this->user->name] : null,
        ];
    }

    /**
     * One row per checked target with its worst finding; "unchecked" until the after step ran.
     */
    private function targets(): array
    {
        $snapshot = $this->after ?? $this->before;
        if (! is_array($snapshot)) {
            return [];
        }

        $keys = array_map('strval', array_keys($snapshot['pages'] ?? []));
        foreach (['login', 'admin'] as $special) {
            if (isset($snapshot[$special])) {
                $keys[] = $special;
            }
        }
        $findings = $this->findings ?? [];
        if (collect($findings)->contains('target', 'php_errors')) {
            $keys[] = 'php_errors';
        }

        $checked = is_array($this->after);

        return array_map(function (string $key) use ($findings, $checked) {
            $state = $checked ? 'ok' : 'unchecked';
            foreach ($findings as $f) {
                if ((string) $f['target'] === $key && (self::LEVEL_ORDER[$f['level']] ?? 0) > (self::LEVEL_ORDER[$state] ?? 0)) {
                    $state = $f['level'];
                }
            }

            return ['target' => $key, 'label' => UpdateCheckRules::label($key), 'state' => $state];
        }, $keys);
    }
}
