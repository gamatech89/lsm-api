<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\UpdateCheckResource;
use App\Models\Project;
use App\Models\UpdateCheck;
use App\Services\UpdateCheck\CheckTargets;
use App\Services\UpdateCheck\PagePicker;
use App\Services\UpdateCheck\UpdateCheckService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Site checks around updates (MS1). The web app runs: start (before step) →
 * the update endpoint with update_check_id → finish (after step), calling
 * finish again every 10 s while the record says "waiting".
 */
class UpdateCheckController extends Controller
{
    public const MAX_PAGES = 6;
    public const ORPHAN_MINUTES = 30;

    public function __construct(private readonly UpdateCheckService $service) {}

    public function index(Project $project): AnonymousResourceCollection
    {
        Gate::authorize('view', $project);

        // A check whose page was closed (or whose request timed out) never got its after step.
        $project->updateChecks()
            ->where('status', UpdateCheck::STATUS_RUNNING)
            ->where('started_at', '<', now()->subMinutes(self::ORPHAN_MINUTES))
            ->update([
                'status' => UpdateCheck::STATUS_FAILED,
                'reason' => 'The check was not finished (the page was closed or a request timed out).',
                'finished_at' => now(),
            ]);

        $checks = $project->updateChecks()
            ->with('user:id,name')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        return UpdateCheckResource::collection($checks);
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        $data = $request->validate([
            'action' => ['required', Rule::in(['plugins_all', 'plugin', 'theme', 'core'])],
            'target' => ['nullable', 'required_if:action,plugin,theme', 'string', 'max:191'],
        ]);

        $check = $this->service->start($project, $request->user(), 'app', $data['action'], $data['target'] ?? null);

        return (new UpdateCheckResource($check->load('user:id,name')))->response()->setStatusCode(201);
    }

    public function finish(Request $request, Project $project, UpdateCheck $updateCheck): UpdateCheckResource
    {
        Gate::authorize('update', $project);

        $data = $request->validate([
            'again' => ['sometimes', 'boolean'],
            'stop_waiting' => ['sometimes', 'boolean'],
        ]);

        $check = $this->service->finish($updateCheck, (bool) ($data['again'] ?? false), (bool) ($data['stop_waiting'] ?? false));

        return new UpdateCheckResource($check->load('user:id,name'));
    }

    public function updateCheckPages(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        $data = $request->validate([
            'pages' => ['present', 'array', 'max:' . self::MAX_PAGES],
            'pages.*' => ['string', 'max:500'],
        ]);

        if ($data['pages'] === []) {
            $project->forceFill(['check_pages' => null])->save();

            return response()->json(['check_pages' => null]);
        }

        $base = CheckTargets::baseUrl((string) $project->url);
        $paths = ['/'];
        foreach ($data['pages'] as $i => $entry) {
            $path = $this->toPath(trim($entry), $base);
            if ($path === null) {
                throw ValidationException::withMessages([
                    "pages.{$i}" => 'Use a path that starts with "/" (or a full address on this site), without "//" or "..".',
                ]);
            }
            if (! in_array($path, $paths, true)) {
                $paths[] = $path;
            }
        }

        if (count($paths) > self::MAX_PAGES) {
            throw ValidationException::withMessages([
                'pages' => 'At most ' . self::MAX_PAGES . ' pages, the homepage included.',
            ]);
        }

        $project->forceFill(['check_pages' => $paths])->save();

        return response()->json(['check_pages' => $paths]);
    }

    private function toPath(string $entry, string $base): ?string
    {
        if (preg_match('~^https?://~i', $entry)) {
            return PagePicker::toPath($entry, $base);
        }
        if (! str_starts_with($entry, '/') || str_contains($entry, '//') || str_contains($entry, '..')) {
            return null;
        }

        $path = (string) parse_url($entry, PHP_URL_PATH);

        return $path === '' ? '/' : $path;
    }
}
