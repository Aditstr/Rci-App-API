<?php

declare(strict_types=1);

namespace Tests\Concurrency\Support;

use RuntimeException;

/**
 * Records every fixture ID the moment it is created. Cleanup only ever
 * touches these IDs, so a crash cannot delete unrelated staging data.
 */
final class Manifest
{
    /**
     * @var array<string, mixed>
     */
    private array $data;

    private string $path;

    public function __construct(string $runId, string $directory)
    {
        if (! is_dir($directory) && ! mkdir($directory, 0777, true) && ! is_dir($directory)) {
            throw new RuntimeException("Tidak dapat membuat direktori manifest: {$directory}");
        }

        $this->path = rtrim($directory, '/\\').DIRECTORY_SEPARATOR.'manifest.json';
        $this->data = [
            'run_id' => $runId,
            'created_at' => date(DATE_ATOM),
            'buckets' => [],
            'meta' => [],
        ];

        $this->save();
    }

    public static function load(string $path): self
    {
        if (! is_file($path)) {
            throw new RuntimeException("Manifest tidak ditemukan: {$path}");
        }

        $raw = file_get_contents($path);
        $decoded = json_decode($raw === false ? '' : $raw, true);

        if (! is_array($decoded)) {
            throw new RuntimeException("Manifest bukan JSON yang sah: {$path}");
        }

        $instance = new self(
            (string) ($decoded['run_id'] ?? 'unknown'),
            dirname($path),
        );

        $instance->path = $path;
        $instance->data = $decoded + $instance->data;
        $instance->save();

        return $instance;
    }

    public function add(string $bucket, int|string $id): void
    {
        $this->data['buckets'][$bucket] ??= [];

        if (! in_array($id, $this->data['buckets'][$bucket], true)) {
            $this->data['buckets'][$bucket][] = $id;
        }
    }

    /**
     * @param  array<int, int|string>  $ids
     */
    public function addMany(string $bucket, array $ids): void
    {
        foreach ($ids as $id) {
            $this->add($bucket, $id);
        }
    }

    /**
     * @return array<int, int|string>
     */
    public function ids(string $bucket): array
    {
        return $this->data['buckets'][$bucket] ?? [];
    }

    public function setMeta(string $key, mixed $value): void
    {
        $this->data['meta'][$key] = $value;
    }

    public function meta(string $key, mixed $default = null): mixed
    {
        return $this->data['meta'][$key] ?? $default;
    }

    public function runId(): string
    {
        return (string) ($this->data['run_id'] ?? 'unknown');
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->data;
    }

    public function save(): void
    {
        $encoded = json_encode($this->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if ($encoded === false) {
            throw new RuntimeException('Gagal mengenkode manifest ke JSON.');
        }

        if (file_put_contents($this->path, $encoded) === false) {
            throw new RuntimeException("Gagal menulis manifest: {$this->path}");
        }
    }
}
