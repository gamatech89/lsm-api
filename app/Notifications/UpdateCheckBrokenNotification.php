<?php

namespace App\Notifications;

use App\Models\UpdateCheck;
use Illuminate\Notifications\Notification;

/**
 * In-app alert to the project team: the site check after an update says the
 * site is broken (MS1). Database channel only and not queued, so it doesn't
 * depend on the background jobs; email alerts come with MS1 group 5.
 */
class UpdateCheckBrokenNotification extends Notification
{
    private const ACTION_LABEL = [
        'plugins_all' => 'Update all plugins',
        'plugin' => 'Update plugin',
        'theme' => 'Update theme',
        'core' => 'Update WordPress',
    ];

    private const SECTION = [
        'plugins_all' => 'plugins',
        'plugin' => 'plugins',
        'theme' => 'themes',
        'core' => 'core',
    ];

    public function __construct(private readonly UpdateCheck $check) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $check = $this->check;
        $project = $check->project;
        $action = self::ACTION_LABEL[$check->action] ?? 'Update';
        if ($check->target && in_array($check->action, ['plugin', 'theme'], true)) {
            $action .= ' ' . $check->target;
        }
        $by = match ($check->trigger) {
            'ai' => 'the AI assistant',
            'auto' => 'the automatic update',
            default => $check->user?->name ?? 'someone',
        };

        return [
            'type' => 'update_check_broken',
            'project_id' => $project->id,
            'project_name' => $project->name,
            'project_url' => $project->url,
            'check_id' => $check->id,
            'action' => $check->action,
            'url' => "/projects/{$project->id}?section=" . (self::SECTION[$check->action] ?? 'plugins'),
            'message' => "🔴 {$project->name}: the site is broken after \"{$action}\" (by {$by})",
            'severity' => 'critical',
        ];
    }
}
