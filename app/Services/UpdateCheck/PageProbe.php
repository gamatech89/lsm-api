<?php

namespace App\Services\UpdateCheck;

use App\Support\UrlGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Loads pages the way a visitor does, past page caches and CDNs: a random
 * lsm_check query value plus no-cache headers on every hop, no cookies, at
 * most 3 redirects, each hop checked against the SSRF guard. The first hop of
 * every target goes out in parallel; redirects are then followed one by one.
 */
class PageProbe
{
    public const USER_AGENT = 'Mozilla/5.0 (compatible; LSM-UpdateCheck/1.0)';
    public const MAX_REDIRECTS = 3;
    public const MAX_BODY = 8388608; // 8 MB

    /**
     * @param  array<string, string>  $urls  key => absolute URL
     * @return array<string, ProbeResult>  same keys, same order
     */
    public function fetch(array $urls, int $timeout = 15): array
    {
        $results = [];
        $send = [];
        foreach ($urls as $key => $url) {
            if ($this->blocked($url)) {
                $results[$key] = ProbeResult::failed('blocked_address');
            } else {
                $send[$key] = $url;
            }
        }

        $started = microtime(true);
        $responses = $send === [] ? [] : Http::pool(function (Pool $pool) use ($send, $timeout) {
            foreach ($send as $key => $url) {
                $this->configure($pool->as((string) $key), $timeout)->get($this->bust($url));
            }
        });

        foreach ($send as $key => $url) {
            $results[$key] = $this->settle((string) $key, $url, $responses[(string) $key] ?? null, $timeout, $started);
        }

        $ordered = [];
        foreach (array_keys($urls) as $key) {
            $ordered[$key] = $results[$key];
        }

        return $ordered;
    }

    /**
     * @return array<int, string>
     */
    public static function flags(string $body, ?int $status): array
    {
        $flags = [];
        if (stripos($body, 'id="error-page"') !== false || stripos($body, "id='error-page'") !== false) {
            $flags[] = 'error_page';
        }
        // German: "Es gab einen kritischen Fehler…", "ein kritischer Fehler ist aufgetreten"
        if (stripos($body, 'There has been a critical error') !== false || preg_match('~kritische[nr]?\s+Fehler~iu', $body)) {
            $flags[] = 'critical_error';
        }
        // PHP's own output ("Fatal error: …", "<b>Fatal error</b>: …", "PHP Parse error: …"),
        // not a page that merely talks about fatal errors.
        if (preg_match('~(Fatal|Parse) error(</b>)?\s*:~i', $body)) {
            $flags[] = 'fatal_text';
        }
        if (stripos($body, 'Error establishing a database connection') !== false) {
            $flags[] = 'db_error';
        }
        if (stripos($body, 'Briefly unavailable for scheduled maintenance') !== false) {
            $flags[] = 'maintenance';
        }
        // PHP's own format: "Warning: <message> in <file> on line <n>" (with or without <b>).
        if (preg_match('~(Warning|Notice)(</b>)?:\s.{1,500}?\son line\s~is', $body)) {
            $flags[] = 'php_warning';
        }
        if ($status === 200 && (stripos($body, 'name="log"') !== false || stripos($body, 'id="loginform"') !== false)) {
            $flags[] = 'login_form';
        }
        if ((stripos($body, 'Just a moment...') !== false && (stripos($body, 'challenge-platform') !== false || stripos($body, 'cf-') !== false))
            || stripos($body, '<title>Attention Required') !== false
            || stripos($body, 'Your access to this site has been limited') !== false) { // Wordfence rate limit (503)
            $flags[] = 'challenge';
        }
        $looksLikeHtml = stripos($body, '<html') !== false
            || stripos($body, '<!doctype html') !== false
            || stripos($body, '<body') !== false;
        if ($looksLikeHtml) {
            if (stripos($body, '</html>') === false) {
                $flags[] = 'no_html_end';
            }
        } elseif (in_array('fatal_text', $flags, true) && stripos($body, '</html>') === false) {
            // A bare PHP fatal printed before any HTML is a cut-off page too.
            $flags[] = 'no_html_end';
        }

        return $flags;
    }

    public static function title(string $body): ?string
    {
        if (! preg_match('~<title[^>]*>(.*?)</title>~is', $body, $m)) {
            return null;
        }

        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><html><head><title>' . $m[1] . '</title></head></html>');
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $text = trim(preg_replace('/\s+/u', ' ', $doc->getElementsByTagName('title')->item(0)?->textContent ?? ''));

        return $text === '' ? null : $text;
    }

    private function settle(string $key, string $url, mixed $response, int $timeout, float $started): ProbeResult
    {
        $current = $url;
        $firstLocation = null;
        $hops = 0;

        while (true) {
            if (! $response instanceof Response) {
                $message = $response instanceof \Throwable ? $response->getMessage() : 'no answer';

                return ProbeResult::failed($this->shortError($message), $this->elapsed($started), $firstLocation);
            }

            $status = $response->status();
            $isRedirect = $status >= 300 && $status < 400 && $response->header('Location') !== '';
            if ($isRedirect && $firstLocation === null) {
                $firstLocation = $this->resolve($current, $response->header('Location'));
            }

            // Admin is judged on its first answer: a redirect to the login is how a working admin answers.
            if (! $isRedirect || $key === 'admin' || $hops >= self::MAX_REDIRECTS) {
                return $this->result($response, $current, $firstLocation, $started);
            }

            $next = $this->resolve($current, $response->header('Location'));
            if ($this->blocked($next)) {
                return ProbeResult::failed('blocked_address', $this->elapsed($started), $firstLocation);
            }

            try {
                $response = $this->configure(Http::createPendingRequest(), $timeout)->get($this->bust($next));
            } catch (ConnectionException $e) {
                $response = $e;
            }
            $current = $next;
            $hops++;
        }
    }

    private function result(Response $response, string $url, ?string $location, float $started): ProbeResult
    {
        $body = $response->body();
        $cut = strlen($body) > self::MAX_BODY;
        if ($cut) {
            $body = substr($body, 0, self::MAX_BODY);
        }

        $flags = self::flags($body, $response->status());
        if ($cut) {
            $flags = array_values(array_diff($flags, ['no_html_end']));
            $flags[] = 'too_large';
        }

        $stats = $response->handlerStats();
        $ms = isset($stats['total_time']) && $stats['total_time'] > 0
            ? (int) round($stats['total_time'] * 1000)
            : $this->elapsed($started);

        return new ProbeResult(
            $response->status(),
            strlen($body),
            self::title($body),
            $flags,
            $ms,
            parse_url($url, PHP_URL_HOST) ?: null,
            $location,
            null,
            $body,
        );
    }

    private function configure(PendingRequest $request, int $timeout): PendingRequest
    {
        return $request
            ->timeout($timeout)
            ->connectTimeout(min(10, $timeout))
            ->withHeaders([
                'User-Agent' => self::USER_AGENT,
                'Cache-Control' => 'no-cache',
                'Pragma' => 'no-cache',
                'Accept' => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.8',
            ])
            ->withOptions(['allow_redirects' => false, 'cookies' => false, 'http_errors' => false]);
    }

    private function bust(string $url): string
    {
        $fragmentless = explode('#', $url, 2)[0];
        $sep = str_contains($fragmentless, '?') ? '&' : '?';

        return $fragmentless . $sep . 'lsm_check=' . bin2hex(random_bytes(6));
    }

    private function blocked(string $url): bool
    {
        if (config('services.update_check.allow_private')) {
            $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

            return ! in_array($scheme, ['http', 'https'], true);
        }

        return UrlGuard::isBlocked($url);
    }

    /**
     * Turn a Location header into an absolute URL. Our own lsm_check value is dropped from it.
     */
    private function resolve(string $base, string $location): string
    {
        $location = trim($location);
        $location = preg_replace('~([?&])lsm_check=[0-9a-f]+&?~', '$1', $location);
        $location = rtrim($location, '?&');

        if (preg_match('~^https?://~i', $location)) {
            return $location;
        }

        $b = parse_url($base);
        $origin = ($b['scheme'] ?? 'https') . '://' . ($b['host'] ?? '') . (isset($b['port']) ? ':' . $b['port'] : '');

        if (str_starts_with($location, '//')) {
            return ($b['scheme'] ?? 'https') . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }

        $dir = preg_replace('~/[^/]*$~', '/', $b['path'] ?? '/');

        return $origin . $dir . $location;
    }

    private function shortError(string $message): string
    {
        return mb_substr(trim(preg_replace('~\s*\(see https?://\S+\)~', '', $message)), 0, 160);
    }

    private function elapsed(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }
}
