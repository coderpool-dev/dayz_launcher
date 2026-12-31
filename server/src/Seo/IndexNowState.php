<?php

namespace App\Seo;

use Symfony\Component\Filesystem\Filesystem;

/**
 * Помнит, какие адреса уже уходили в IndexNow и с каким отпечатком содержимого.
 * Живой онлайн в отпечаток не входит: иначе каждый снимок выглядел бы как изменение всех карточек.
 */
final class IndexNowState
{
    public function __construct(private readonly string $path)
    {
    }

    /** @return array<string, string> loc => fingerprint */
    public function read(): array
    {
        if (!is_file($this->path)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($this->path), true);

        return is_array($data) ? array_map('strval', $data) : [];
    }

    /** @param array<string, string> $state */
    public function write(array $state): void
    {
        (new Filesystem())->dumpFile($this->path, json_encode($state, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
