<?php

namespace App\Services\UpdateCheck;

/**
 * What one page request looked like from outside. The body lives in memory
 * only (page picking needs the homepage HTML); toArray() is what gets stored.
 */
final class ProbeResult
{
    /**
     * @param  array<int, string>  $flags
     */
    public function __construct(
        public readonly ?int $status,
        public readonly int $bytes,
        public readonly ?string $title,
        public readonly array $flags,
        public readonly int $ms,
        public readonly ?string $finalHost,
        public readonly ?string $location,
        public readonly ?string $error,
        public readonly ?string $body = null,
    ) {}

    public static function failed(string $error, int $ms = 0, ?string $location = null): self
    {
        return new self(null, 0, null, [], $ms, null, $location, $error);
    }

    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'bytes' => $this->bytes,
            'title' => $this->title,
            'flags' => $this->flags,
            'ms' => $this->ms,
            'final_host' => $this->finalHost,
            'location' => $this->location,
            'error' => $this->error,
        ];
    }

    public static function fromArray(array $a): self
    {
        return new self(
            isset($a['status']) ? (int) $a['status'] : null,
            (int) ($a['bytes'] ?? 0),
            $a['title'] ?? null,
            array_values($a['flags'] ?? []),
            (int) ($a['ms'] ?? 0),
            $a['final_host'] ?? null,
            $a['location'] ?? null,
            $a['error'] ?? null,
        );
    }
}
