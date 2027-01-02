<?php

namespace App\Release;

use App\Entity\LauncherRelease;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Файлы установщиков лаунчера. Хранятся вне public/ и отдаются через DownloadController.
 * Опубликованный файл не заменяется и не удаляется, пока запись релиза не сохранена.
 */
final class ReleaseStorage
{
    private readonly Filesystem $filesystem;

    public function __construct(
        private readonly string $directory,
    ) {
        $this->filesystem = new Filesystem();
    }

    /**
     * Кладёт загрузку рядом с опубликованным файлом, не занимая его имя.
     * При ошибке чтения удаляет только этот временный файл.
     */
    public function prepare(LauncherRelease $release, UploadedFile $upload): PreparedInstaller
    {
        $fileName = sprintf('PREPISKA-DayZ-Launcher-Setup-%s.exe', $release->getVersion());
        $stagedName = sprintf('.incoming-%s-%s', bin2hex(random_bytes(8)), $fileName);

        $this->filesystem->mkdir($this->directory);
        $upload->move($this->directory, $stagedName);
        $path = $this->path($stagedName);

        $size = filesize($path);
        $sha256 = hash_file('sha256', $path);
        if ($size === false || $sha256 === false) {
            $this->filesystem->remove($path);

            throw new \RuntimeException('Не удалось прочитать подготовленный установщик.');
        }

        return new PreparedInstaller(
            $stagedName,
            $fileName,
            $size,
            $sha256,
            $release->hasFile() ? $release->getFileName() : null,
        );
    }

    /**
     * Ставит подготовленный файл на публичное имя. Прежний файл с другим именем
     * убирается только после успешной замены; сбой этой уборки не откатывает новый файл.
     */
    public function publish(PreparedInstaller $prepared): void
    {
        $source = $this->stagedPath($prepared);
        $target = $this->path($prepared->fileName);
        if (!is_file($source)) {
            throw new \RuntimeException('Подготовленный установщик не найден.');
        }
        set_error_handler(static function (): bool { return true; });
        try {
            $published = rename($source, $target);
        } finally {
            restore_error_handler();
        }
        if (!$published) {
            throw new \RuntimeException('Не удалось опубликовать установщик.');
        }

        if ($prepared->previousName === null || $prepared->previousName === $prepared->fileName) {
            return;
        }

        $previous = $this->path($prepared->previousName);
        if (!is_file($previous) || $previous === $target) {
            return;
        }

        try {
            $this->filesystem->remove($previous);
        } catch (\Throwable) {
            // Новый установщик уже на публичном имени. Чужой или прежний файл не мешает скачиванию.
        }
    }

    /** Удаляет только временный файл этой попытки. Опубликованное имя не трогает. */
    public function discard(PreparedInstaller $prepared): void
    {
        $staged = $this->stagedPath($prepared);
        if (is_file($staged)) {
            $this->filesystem->remove($staged);
        }
    }

    public function remove(LauncherRelease $release): void
    {
        if ($release->hasFile()) {
            $this->filesystem->remove($this->path($release->getFileName()));
        }
    }

    public function path(string $fileName): string
    {
        return $this->directory . '/' . basename($fileName);
    }

    private function stagedPath(PreparedInstaller $prepared): string
    {
        if (!str_starts_with($prepared->stagedName, '.incoming-') || basename($prepared->stagedName) !== $prepared->stagedName) {
            throw new \RuntimeException('Некорректное имя временного файла установщика.');
        }
        if ($prepared->stagedName === $prepared->fileName || $prepared->stagedName === $prepared->previousName) {
            throw new \RuntimeException('Временный файл установщика совпал с опубликованным именем.');
        }

        return $this->path($prepared->stagedName);
    }
}
