<?php

namespace App\Services\UpdateCheck;

use App\Models\Project;

/**
 * Which URLs one check loads: the key pages, the login page and the admin area
 * (logged out), all below the site root taken from the project URL.
 */
final class CheckTargets
{
    /**
     * Site root from a project URL: keeps a subdirectory install, drops a trailing
     * file (some project URLs end in /wp-login.php), the query and the trailing slash.
     */
    public static function baseUrl(string $projectUrl): string
    {
        $parts = parse_url(trim($projectUrl));
        $scheme = strtolower($parts['scheme'] ?? 'https');
        $host = $parts['host'] ?? '';
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        $path = $parts['path'] ?? '';
        $path = preg_replace('~/[^/]+\.php$~i', '', $path);
        $path = rtrim($path, '/');

        return $scheme . '://' . $host . $port . $path;
    }

    /**
     * @param  array<int, string>  $paths  key page paths, each starting with "/"
     * @return array<string, string>  path|login|admin => absolute URL
     */
    public static function for(Project $project, array $paths): array
    {
        $base = self::baseUrl((string) $project->url);

        $targets = [];
        foreach ($paths as $path) {
            $targets[$path] = $base . $path;
        }
        $targets['login'] = $base . '/wp-login.php';
        $targets['admin'] = $base . '/wp-admin/';

        return $targets;
    }
}
