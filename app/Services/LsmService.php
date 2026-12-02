<?php

namespace App\Services;

use App\Models\Project;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Client\Response;

class LsmService
{
    protected const API_NAMESPACE = '/wp-json/lsm/v1';
    protected const DEFAULT_TIMEOUT = 30;
    protected const UPDATE_TIMEOUT = 120;

    public const NOT_OUR_PLUGIN = 'the site answered, but not our plugin: the host may be blocking LSM (bot protection or firewall).';

    protected Project $project;
    protected ?string $apiKey;
    protected string $baseUrl;
    protected ?string $lastFailure = null;

    /** A failed request in plain words: no answer, DNS, SSL, or a refused connection. */
    public static function describeException(\Throwable $e): string
    {
        $m = $e->getMessage();

        return match (true) {
            str_contains($m, 'cURL error 28') || stripos($m, 'timed out') !== false => 'the site did not answer in time.',
            str_contains($m, 'cURL error 6:') || stripos($m, 'Could not resolve') !== false => "the site's address could not be found (DNS).",
            str_contains($m, 'cURL error 35') || str_contains($m, 'cURL error 60') || stripos($m, 'SSL') !== false => 'the secure (SSL) connection to the site failed.',
            str_contains($m, 'cURL error 7:') || stripos($m, 'Failed to connect') !== false => "the site's server refused the connection.",
            default => 'the site could not be reached (' . mb_substr($m, 0, 120) . ').',
        };
    }

    /** An error answer in plain words: firewall page, rejected key, outdated plugin, or the plugin's own message. */
    public static function describeResponse(Response $response): string
    {
        $status = $response->status();
        $json = $response->json();

        if (! is_array($json)) {
            return in_array($status, [401, 403, 406, 429, 503], true)
                ? "the site's firewall or bot protection blocked the request (HTTP {$status})."
                : ($status >= 500 ? "the site had a server error (HTTP {$status})." : "the site answered with HTTP {$status} instead of our plugin.");
        }
        if ($status === 401) {
            return "the plugin rejected LSM's connection key (it may have been changed on the site).";
        }
        if ($status === 404 && ($json['code'] ?? null) === 'rest_no_route') {
            return 'the LSM plugin on the site does not have this function (outdated or deactivated).';
        }
        $message = $json['message'] ?? $json['error'] ?? null;

        return is_string($message) && $message !== ''
            ? "the plugin answered: {$message} (HTTP {$status})."
            : "the plugin answered with HTTP {$status}.";
    }

    public function __construct(Project $project)
    {
        $this->project = $project;
        $this->apiKey = $project->health_check_secret;
        $this->baseUrl = rtrim($project->url, '/') . self::API_NAMESPACE;
    }

    public static function for(Project $project): self
    {
        return new self($project);
    }

    public function isConfigured(): bool
    {
        return !empty($this->apiKey) && !empty($this->project->url);
    }

    /**
     * Test connectivity to the LSM plugin.
     */
    public function testConnection(): array
    {
        try {
            $response = Http::timeout(10)
                ->get(rtrim($this->project->url, '/') . self::API_NAMESPACE . '/info');

            if ($response->successful()) {
                $data = $response->json();
                $success = $data['success'] ?? false; // LSM /info returns { success: true, data: { ... } }
                
                if ($success) {
                    $pluginData = $data['data'] ?? [];
                    return [
                        'connected' => true,
                        'plugin' => $pluginData['plugin'] ?? 'Landeseiten Maintenance',
                        'version' => $pluginData['version'] ?? '1.0.0',
                        'status' => $pluginData['status'] ?? 'active',
                    ];
                }
            }
            
            return [
                 'connected' => false,
                 'error' => $response->successful() ? self::NOT_OUR_PLUGIN : self::describeResponse($response),
                 'body' => $response->body()
            ];
        } catch (\Exception $e) {
            return [
                'connected' => false,
                'error' => self::describeException($e),
            ];
        }
    }

    // =========================================================================
    // API METHODS
    // =========================================================================

    public function getHealth(): ?array
    {
        return $this->get('/health');
    }

    /**
     * Get recovery status.
     * Since LSM doesn't have a dedicated recovery status endpoint, 
     * we derive it from health data which now includes maintenance_mode.
     */
    public function getRecoveryStatus(): ?array
    {
        $health = $this->get('/health');
        
        if (!$health) {
            return null;
        }

        // Determine maintenance mode
        // 1. Prefer direct value from health response (if plugin updated)
        if (isset($health['maintenance_mode'])) {
            $isMaintenance = (bool) $health['maintenance_mode'];
        } else {
            // 2. Fallback: Probe the site homepage for 503 status
            // An anonymous request should receive 503 if maintenance is active
            try {
                $response = Http::timeout(5)->get($this->project->url);
                $isMaintenance = $response->status() === 503;
            } catch (\Exception $e) {
                // If connection fails entirely, we can't be sure, but standard maintenance is 503.
                // If it's a DNS error or timeout, assume false or handle error.
                // For now, assume false to avoid false positives.
                $isMaintenance = false;
            }
        }

        // Map health data to expected recovery status format for frontend
        return [
            'maintenance_mode' => $isMaintenance,
            // Add identifying info if needed
            'active_plugins' => $health['active_plugins'] ?? ($health['plugins']['active'] ?? 0),
            'current_theme' => $health['current_theme']['name'] ?? ($health['themes']['current']['name'] ?? 'Unknown'),
        ];
    }

    public function getAvailableUpdates(?int $timeout = null): ?array
    {
        return $this->get('/updates', [], $timeout);
    }

    /**
     * Get all installed plugins from WordPress.
     */
    public function getPlugins(): ?array
    {
        return $this->get('/plugins');
    }

    /**
     * Get all installed themes from WordPress.
     */
    public function getThemes(): ?array
    {
        return $this->get('/themes');
    }


    public function enableMaintenance(): ?array
    {
        return $this->post('/maintenance/enable');
    }

    public function disableMaintenance(): ?array
    {
        return $this->post('/maintenance/disable');
    }

    public function clearCache(): ?array
    {
        return $this->post('/cache/clear');
    }
    
    public function optimizeDatabase(): ?array
    {
        return $this->post('/database/optimize');
    }

    /**
     * Cleanup database - removes revisions, transients, drafts, spam, etc.
     */
    public function cleanupDatabase(array $options = []): ?array
    {
        return $this->post('/database/cleanup', $options);
    }

    /**
     * Get database statistics for cleanup preview.
     */
    public function getDatabaseStats(): ?array
    {
        return $this->get('/database/stats');
    }

    public function flushRewriteRules(): ?array
    {
        return $this->post('/rewrite/flush');
    }
    
    public function updateCore(): ?array
    {
        return $this->post('/updates/core', [], self::UPDATE_TIMEOUT);
    }
    
    public function updatePlugins(): ?array 
    {
        // Updates all plugins
         return $this->post('/updates/plugins', [], self::UPDATE_TIMEOUT);
    }

    /**
     * Update a single plugin.
     */
    public function updatePlugin(string $slug): ?array
    {
        return $this->post('/plugins/update', ['slug' => $slug], self::UPDATE_TIMEOUT);
    }

    /**
     * Activate a single plugin.
     */
    public function activatePlugin(string $slug): ?array
    {
        return $this->post('/plugins/activate', ['slug' => $slug]);
    }

    /**
     * Deactivate a single plugin.
     * Note: The WordPress plugin protects itself from being deactivated remotely.
     */
    public function deactivatePlugin(string $slug): ?array
    {
        return $this->post('/plugins/deactivate', ['slug' => $slug]);
    }

    /**
     * Delete a plugin.
     * Note: Plugin must be deactivated first. The LSM plugin protects itself.
     */
    public function deletePlugin(string $slug): ?array
    {
        return $this->post('/plugins/delete', ['slug' => $slug]);
    }

    public function disableAllPlugins(): ?array
    {
        return $this->post('/recovery/disable-plugins');
    }

    public function restorePlugins(): ?array
    {
        return $this->post('/recovery/restore-plugins');
    }

    /**
     * Activate a specific theme.
     */
    public function activateTheme(string $slug): ?array
    {
        return $this->post('/themes/activate', ['slug' => $slug]);
    }

    /**
     * Update a single theme.
     */
    public function updateTheme(string $slug): ?array
    {
        return $this->post('/themes/update', ['slug' => $slug], self::UPDATE_TIMEOUT);
    }

    /**
     * Switch to default theme.
     */
    public function switchTheme(): ?array
    {
        // The emergency recovery switch-theme functionality exists under recovery
        return $this->post('/recovery/switch-theme');
    }

    public function emergencyRecovery(): ?array
    {
        return $this->post('/recovery/emergency');
    }

    public function generateLoginToken(string $role = 'administrator'): ?array
    {
        $user = auth()->user();

        return $this->post('/sso/token', [
            'role' => $role,
            'bind_ip' => request()->ip(),
            'dashboard_user' => $user ? $user->email : 'system',
            'email' => $user ? $user->email : null,
            'display_name' => $user ? $user->name : null,
        ]);
    }

    // =========================================================================
    // BACKUP METHODS
    // =========================================================================

    /**
     * Create a backup on the WordPress site.
     */
    public function createBackup(array $options = []): ?array
    {
        return $this->post('/backup/create', [
            'includes_database' => $options['includes_database'] ?? true,
            'includes_files' => $options['includes_files'] ?? true,
            'includes_uploads' => $options['includes_uploads'] ?? true,
        ]);
    }

    /**
     * Get list of backups on the WordPress site.
     */
    public function listBackups(): ?array
    {
        return $this->get('/backup/list');
    }

    /**
     * Restore a backup on the WordPress site.
     */
    public function restoreBackup(string $backupFile): ?array
    {
        return $this->post('/backup/restore', [
            'backup_file' => $backupFile,
        ]);
    }

    /**
     * Delete a backup on the WordPress site.
     */
    public function deleteBackup(string $backupFile): ?array
    {
        return $this->post('/backup/delete', [
            'backup_file' => $backupFile,
        ]);
    }

    // =========================================================================
    // PHP ERROR LOGGING METHODS
    // =========================================================================

    /**
     * Get PHP error log from WordPress site.
     * 
     * @param array $filters Optional filters (type, unresolved, search)
     */
    public function getPhpErrors(array $filters = [], ?int $timeout = null): ?array
    {
        return $this->get('/errors/list', $filters, $timeout);
    }

    /**
     * Get PHP error statistics from WordPress site.
     */
    public function getPhpErrorStats(): ?array
    {
        return $this->get('/errors/stats');
    }

    /**
     * Resolve a PHP error on WordPress site.
     */
    public function resolvePhpError(string $hash): ?array
    {
        return $this->post('/errors/resolve', ['hash' => $hash]);
    }

    /**
     * Clear PHP error log on WordPress site.
     */
    public function clearPhpErrors(): ?array
    {
        return $this->post('/errors/clear');
    }

    // =========================================================================
    // Activity Log Methods
    // =========================================================================

    /**
     * Get activity log from WordPress site.
     * 
     * @param int $limit Number of entries to return
     * @param string|null $action Filter by action type
     */
    public function getActivity(int $limit = 50, ?string $action = null, ?int $timeout = null): ?array
    {
        $params = ['limit' => $limit];
        if ($action) {
            $params['action'] = $action;
        }
        return $this->get('/activity/list', $params, $timeout);
    }

    /**
     * Get activity statistics from WordPress site.
     */
    public function getActivityStats(): ?array
    {
        return $this->get('/activity/stats');
    }

    /**
     * Clear activity log on WordPress site.
     */
    public function clearActivityLog(): ?array
    {
        return $this->post('/activity/clear');
    }

    // =========================================================================
    // SITE INFO & SECURITY SETTINGS
    // =========================================================================

    /**
     * Get comprehensive site information including users, content, comments.
     */
    public function getSiteInfo(): ?array
    {
        return $this->get('/site/info');
    }

    /**
     * Get list of WordPress users.
     */
    public function getUsers(): ?array
    {
        return $this->get('/users/list');
    }

    /**
     * Create a WordPress user for an LSM Platform team member.
     */
    public function createWpUser(\App\Models\User $user, string $role = 'administrator'): ?array
    {
        return $this->post('/users/create', [
            'email' => $user->email,
            'display_name' => $user->name,
            'role' => $role,
            'platform_user_id' => $user->id,
        ]);
    }

    /**
     * Delete a WordPress user by email.
     */
    public function deleteWpUser(string $email): ?array
    {
        return $this->post('/users/delete', [
            'email' => $email,
        ]);
    }

    /**
     * Sync WordPress users with a list of platform users.
     *
     * @param \App\Models\User[] $users
     */
    public function syncWpUsers(array $users): ?array
    {
        $userData = array_map(fn($user) => [
            'email' => $user->email,
            'display_name' => $user->name,
            'role' => 'administrator',
            'platform_user_id' => $user->id,
        ], $users);

        return $this->post('/users/sync', [
            'users' => $userData,
        ]);
    }

    /**
     * Get current security settings.
     */
    public function getSecuritySettings(): ?array
    {
        return $this->get('/security/settings');
    }

    /**
     * Update security settings.
     */
    public function updateSecuritySettings(array $settings): ?array
    {
        return $this->post('/security/settings', $settings);
    }

    /**
     * Get security headers status for the site.
     */
    public function getSecurityHeaders(): ?array
    {
        return $this->get('/security/headers');
    }

    /**
     * Get security header configuration snippets for Apache, Nginx, and PHP.
     */
    public function getSecurityHeaderSnippets(): ?array
    {
        return $this->get('/security/headers/snippets');
    }

    /**
     * Raw call to the plugin's /hardening/* endpoints (plugin 2.10.0+).
     *
     * Deliberately NOT routed through handleResponse(): the caller needs the
     * HTTP status (404 = plugin too old, 401/403 = key rejected) and the
     * untouched `success` flag. `http` is null when there was no response at
     * all (not configured, timeout, DNS, connection refused).
     *
     * @return array{http: int|null, json: array|null}
     */
    public function hardeningRequest(string $method, string $endpoint, array $data = [], int $timeout = 30): array
    {
        if (!$this->isConfigured()) {
            return ['http' => null, 'json' => null];
        }

        try {
            $request = Http::timeout($timeout)
                ->withHeaders(['X-LSM-Key' => $this->apiKey])
                // strict: a 301/302 (http -> https, non-www -> www) must replay a POST
                // as a POST. Guzzle's default replays it as a GET, WordPress answers
                // that with 404 rest_no_route, and the site would read as plugin_outdated.
                ->withOptions(['allow_redirects' => ['strict' => true]]);

            if (strtoupper($method) === 'GET') {
                // One host caches plugin REST GETs for 28 days — bust it on every call.
                $response = $request->get($this->baseUrl . $endpoint, array_merge($data, ['_' => sprintf('%.6F', microtime(true))]));
            } else {
                $response = $request->asJson()->post($this->baseUrl . $endpoint, $data);
            }

            $json = $response->json();

            return ['http' => $response->status(), 'json' => is_array($json) ? $json : null];
        } catch (\Exception $e) {
            Log::error("LSM API Error ({$endpoint}): {$e->getMessage()}");
            return ['http' => null, 'json' => null];
        }
    }

    // =========================================================================
    // SECURITY SCANNING
    // =========================================================================

    /**
     * Run a security scan on the WordPress site.
     *
     * @param array|null $modules Specific modules to run (null = all)
     * @param string     $scanType Scan tier: 'quick', 'standard', or 'full'
     * @param int|null   $scanId Platform-side SecurityScan id to forward to the plugin collector
     */
    public function runSecurityScan(?array $modules = null, string $scanType = 'full', ?int $scanId = null): ?array
    {
        if (!$this->isConfigured()) return null;

        try {
            $url = $this->baseUrl . '/security/scan';
            $data = ['scan_type' => $scanType];
            if ($modules) {
                $data['modules'] = implode(',', $modules);
            }
            if ($scanId !== null) {
                $data['scan_id'] = $scanId;
            }

            $timeouts = ['quick' => 60, 'standard' => 180, 'full' => 600];
            $timeout = $timeouts[$scanType] ?? 180;

            $response = Http::timeout($timeout)
                ->withHeaders(['X-LSM-Key' => $this->apiKey])
                ->withOptions(['allow_redirects' => true])
                ->asJson()
                ->post($url, $data);

            return $this->handleResponse($response);
        } catch (\Exception $e) {
            Log::error("LSM Security Scan Error: {$e->getMessage()}");
            return null;
        }
    }

    /**
     * Run a quick security scan on the WordPress site.
     *
     * @param int|null $scanId Platform-side SecurityScan id to forward to the plugin collector
     */
    public function runQuickScan(?int $scanId = null): ?array
    {
        if (!$this->isConfigured()) return null;

        try {
            $response = Http::timeout(90)
                ->withHeaders(['X-LSM-Key' => $this->apiKey])
                ->withOptions(['allow_redirects' => true])
                ->get($this->baseUrl . '/security/scan/quick', $scanId !== null ? ['scan_id' => $scanId] : []);

            return $this->handleResponse($response);
        } catch (\Exception $e) {
            Log::error("LSM Quick Scan Error: {$e->getMessage()}");
            return null;
        }
    }

    /**
     * Get current scan progress from the WordPress site.
     * Lightweight endpoint that reads a transient — safe to poll frequently.
     */
    public function getScanProgress(): ?array
    {
        if (!$this->isConfigured()) return null;

        try {
            $response = Http::timeout(5)
                ->withHeaders(['X-LSM-Key' => $this->apiKey])
                ->withOptions(['allow_redirects' => true])
                ->get($this->baseUrl . '/security/scan/progress');

            $json = $response->json();
            return $json ?? null;
        } catch (\Exception $e) {
            // Don't log polling errors — they're noise
            return null;
        }
    }

    // =========================================================================
    // MEDIA LIBRARY
    // =========================================================================

    /**
     * Scan for unused media attachments on the WordPress site.
     * Note: Uses a longer timeout since scanning large media libraries can be slow.
     */
    public function getUnusedMedia(): ?array
    {
        if (!$this->isConfigured()) return null;

        try {
            $response = Http::timeout(120)
                ->withHeaders(['X-LSM-Key' => $this->apiKey])
                ->withOptions(['allow_redirects' => true])
                ->get($this->baseUrl . '/media/unused');

            return $this->handleResponse($response);
        } catch (\Exception $e) {
            Log::error("LSM API Error (media/unused): {$e->getMessage()}");
            return null;
        }
    }

    /**
     * Delete media attachments on the WordPress site.
     *
     * @param array $ids Array of attachment IDs to delete.
     */
    public function deleteMedia(array $ids): ?array
    {
        return $this->post('/media/delete', ['ids' => $ids]);
    }

    /**
     * Legacy alias for backwards compatibility.
     * @deprecated Use getPhpErrors() instead
     */
    public function getErrorLog(): ?array
    {
        return $this->getPhpErrors();
    }

    /**
     * Legacy alias for backwards compatibility.
     * @deprecated Use clearPhpErrors() instead
     */
    public function clearErrorLog(): ?array
    {
        return $this->clearPhpErrors();
    }


    // =========================================================================
    // HELPERS
    // =========================================================================

    /**
     * Why the last plugin call failed, in plain words for the team (U4), or null when
     * it worked. Set by get() / post() on every call.
     */
    public function lastFailure(): ?string
    {
        return $this->lastFailure;
    }

    protected function get(string $endpoint, array $params = [], ?int $timeout = null): ?array
    {
        if (!$this->isConfigured()) return null;
        $this->lastFailure = null;

        try {
            $response = Http::timeout($timeout ?? self::DEFAULT_TIMEOUT)
                ->withHeaders(['X-LSM-Key' => $this->apiKey])
                ->withOptions(['allow_redirects' => true])
                ->get($this->baseUrl . $endpoint, $params);

            return $this->handleResponse($response, $endpoint);
        } catch (\Exception $e) {
            $this->lastFailure = self::describeException($e);
            Log::error("LSM API Error ({$endpoint}): {$e->getMessage()}");
            return null;
        }
    }

    protected function post(string $endpoint, array $data = [], ?int $timeout = null): ?array
    {
        if (!$this->isConfigured()) return null;
        $this->lastFailure = null;

        try {
            // Authenticate via header — keeps the secret out of URLs and access logs.
            $response = Http::timeout($timeout ?? self::DEFAULT_TIMEOUT)
                ->withHeaders(['X-LSM-Key' => $this->apiKey])
                ->withOptions(['allow_redirects' => true])
                ->asJson() // Ensure JSON content type
                ->post($this->baseUrl . $endpoint, $data);

            return $this->handleResponse($response, $endpoint);
        } catch (\Exception $e) {
            $this->lastFailure = self::describeException($e);
            Log::error("LSM API Error ({$endpoint}): {$e->getMessage()}");
            return null;
        }
    }

    protected function handleResponse(Response $response, string $endpoint = ''): ?array
    {
        $host = parse_url($this->baseUrl, PHP_URL_HOST);

        if (!$response->successful()) {
            $this->lastFailure = self::describeResponse($response);
            Log::warning("LSM API Error ({$endpoint}) {$host}: HTTP {$response->status()} - " . mb_substr($response->body(), 0, 300));
            return null;
        }

        $json = $response->json();
        if (!is_array($json)) {
            // 200 but not JSON: a host's bot check or a cached page answered, not our plugin.
            $this->lastFailure = self::NOT_OUR_PLUGIN;
            Log::warning("LSM API Error ({$endpoint}) {$host}: HTTP {$response->status()} without a plugin answer");
            return null;
        }

        // LSM standard response is { success: true, data: ... }
        if (isset($json['success']) && $json['success'] && isset($json['data'])) {
            return $json['data'];
        }
        
        // Some endpoints might return data directly or just success boolean
        return $json;
    }
}
