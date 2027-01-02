<?php

namespace App\Release;

use App\Entity\LauncherRelease;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Сохраняет релиз так, чтобы при ошибке базы прежний установщик и его метаданные остались на месте.
 */
final class ReleaseWriter
{
    public function __construct(
        private readonly ReleaseStorage $storage,
    ) {
    }

    public function persist(EntityManagerInterface $entityManager, LauncherRelease $release): void
    {
        $this->save($entityManager, $release);
    }

    public function update(EntityManagerInterface $entityManager, LauncherRelease $release): void
    {
        $this->save($entityManager, $release);
    }

    private function save(EntityManagerInterface $entityManager, LauncherRelease $release): void
    {
        $previousName = $release->getFileName();
        $previousSize = $release->getFileSize();
        $previousSha = $release->getSha256();
        $prepared = null;

        if ($release->getUpload() !== null) {
            $prepared = $this->storage->prepare($release, $release->getUpload());
            $release->attachFile($prepared->fileName, $prepared->fileSize, $prepared->sha256);
        }

        try {
            $entityManager->persist($release);
            $entityManager->flush();
        } catch (\Throwable $error) {
            if ($prepared !== null) {
                $this->restore($release, $prepared, $previousName, $previousSize, $previousSha);
            }

            throw $error;
        }

        if ($prepared === null) {
            return;
        }

        try {
            $this->storage->publish($prepared);
        } catch (\Throwable $error) {
            $release->attachFile($previousName, $previousSize, $previousSha);
            try {
                $entityManager->flush();
            } catch (\Throwable) {
                $this->storage->discard($prepared);

                throw new \RuntimeException('Не удалось вернуть прежние данные релиза после ошибки публикации файла.', 0, $error);
            }
            $this->storage->discard($prepared);

            throw $error;
        }
    }

    private function restore(
        LauncherRelease $release,
        PreparedInstaller $prepared,
        string $previousName,
        int $previousSize,
        string $previousSha,
    ): void {
        try {
            $this->storage->discard($prepared);
        } catch (\Throwable) {
            // Временный файл не должен мешать вернуть прежние метаданные и исходную ошибку базы.
        }
        $release->attachFile($previousName, $previousSize, $previousSha);
    }
}
