<?php

namespace App\Release;

/**
 * Подготовленный, но ещё не опубликованный файл установщика.
 * Каноническое имя не занято, пока запись релиза в базе не сохранится.
 */
final class PreparedInstaller
{
    public function __construct(
        public readonly string $stagedName,
        public readonly string $fileName,
        public readonly int $fileSize,
        public readonly string $sha256,
        public readonly ?string $previousName,
    ) {
    }
}
