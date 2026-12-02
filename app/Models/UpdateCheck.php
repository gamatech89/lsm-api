<?php

namespace App\Models;

use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A site check around one update (MS1 group 1): before snapshot, the plugin's
 * answer, after snapshot, findings and verdict. Kept 90 days.
 */
class UpdateCheck extends Model
{
    use MassPrunable;

    public const STATUS_RUNNING = 'running';
    public const STATUS_OK = 'ok';
    public const STATUS_WARNING = 'warning';
    public const STATUS_BROKEN = 'broken';
    public const STATUS_FAILED = 'failed';

    public const RETENTION_DAYS = 90;

    protected $fillable = [
        'project_id',
        'user_id',
        'trigger',
        'action',
        'target',
        'status',
        'before',
        'after',
        'findings',
        'update_result',
        'notes',
        'reason',
        'started_at',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'before' => 'array',
            'after' => 'array',
            'findings' => 'array',
            'update_result' => 'array',
            'notes' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isRunning(): bool
    {
        return $this->status === self::STATUS_RUNNING;
    }

    public function prunable()
    {
        return static::where('created_at', '<', now()->subDays(self::RETENTION_DAYS));
    }
}
