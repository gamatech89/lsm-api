<?php

namespace App\Services\UpdateCheck;

/**
 * Picks the key pages for a site from its homepage: the homepage, the first
 * contact/impressum link, then up to 3 more links from the <nav> or <header>.
 * Paths are relative to the site root (a subdirectory install keeps its prefix out).
 */
final class PagePicker
{
    private const CONTACT = '/kontakt|contact|impressum/i';
    private const FILES = '/\.(pdf|jpe?g|png|gif|webp|svg|zip|docx?|xlsx?|mp4)$/i';
    private const NAV_LINKS = 3;

    /**
     * @return array<int, string>
     */
    public static function pick(string $homeHtml, string $baseUrl, int $max = 6): array
    {
        $paths = ['/'];
        $links = self::links($homeHtml);

        foreach ($links as $l) {
            $p = self::toPath($l['href'], $baseUrl);
            if ($p !== null && $p !== '/' && preg_match(self::CONTACT, $p . ' ' . $l['text'])) {
                $paths[] = $p;
                break;
            }
        }

        $added = 0;
        foreach ($links as $l) {
            if ($added >= self::NAV_LINKS) {
                break;
            }
            if (! $l['nav']) {
                continue;
            }
            $p = self::toPath($l['href'], $baseUrl);
            if ($p !== null && ! in_array($p, $paths, true)) {
                $paths[] = $p;
                $added++;
            }
        }

        return array_slice($paths, 0, $max);
    }

    /**
     * @return array<int, array{href: string, text: string, nav: bool}>
     */
    private static function links(string $html): array
    {
        if (trim($html) === '') {
            return [];
        }

        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $out = [];
        foreach ($doc->getElementsByTagName('a') as $a) {
            $nav = false;
            for ($n = $a->parentNode; $n !== null; $n = $n->parentNode) {
                if (in_array(strtolower($n->nodeName), ['nav', 'header'], true)) {
                    $nav = true;
                    break;
                }
            }
            $out[] = [
                'href' => trim((string) $a->getAttribute('href')),
                'text' => trim((string) $a->textContent),
                'nav' => $nav,
            ];
        }

        return $out;
    }

    /**
     * A link as a path below the site root, or null when it isn't a page of this site.
     */
    public static function toPath(string $href, string $baseUrl): ?string
    {
        if ($href === '' || $href[0] === '#' || $href[0] === '?' || preg_match('~^(tel|mailto|javascript|data):~i', $href)) {
            return null;
        }

        $base = parse_url($baseUrl);
        $baseHost = self::host($base['host'] ?? '');
        $basePath = rtrim($base['path'] ?? '', '/');

        if (str_starts_with($href, '//')) {
            $href = ($base['scheme'] ?? 'https') . ':' . $href;
        }

        if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $href)) {
            $u = parse_url($href);
            if (! $u || ! in_array(strtolower($u['scheme'] ?? ''), ['http', 'https'], true) || self::host($u['host'] ?? '') !== $baseHost) {
                return null;
            }
            $path = $u['path'] ?? '/';
        } elseif ($href[0] === '/') {
            $path = (string) parse_url($href, PHP_URL_PATH);
        } else {
            $path = $basePath . '/' . (string) parse_url($href, PHP_URL_PATH);
        }

        if ($path === '') {
            $path = '/';
        }
        if (preg_match(self::FILES, $path) || preg_match('~/wp-(admin|login)~i', $path)) {
            return null;
        }

        if ($basePath !== '') {
            if ($path !== $basePath && ! str_starts_with($path, $basePath . '/')) {
                return null;
            }
            $path = substr($path, strlen($basePath));
        }

        return $path === '' ? '/' : '/' . ltrim($path, '/');
    }

    private static function host(string $h): string
    {
        return preg_replace('/^www\./', '', strtolower($h));
    }
}
