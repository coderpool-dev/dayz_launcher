<?php

namespace App\Tests\Release;

use App\Entity\LauncherRelease;
use App\Release\ReleaseStorage;
use App\Release\ReleaseWriter;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class ReleaseWriterTest extends TestCase
{
    private string $directory;
    private ReleaseStorage $storage;
    private ReleaseWriter $writer;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/prepiska-release-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
        $this->storage = new ReleaseStorage($this->directory);
        $this->writer = new ReleaseWriter($this->storage);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testSameVersionStaysPublishedUntilDatabaseCommit(): void
    {
        $release = $this->release('1.2.3', 'old-installer');
        $canonical = $this->storage->path($release->getFileName());
        $release->setUpload($this->upload('new-installer'));
        $duringFlush = false;

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('persist');
        $em->expects(self::once())->method('flush')->willReturnCallback(function () use ($canonical, &$duringFlush): void {
            $duringFlush = true;
            self::assertSame('old-installer', file_get_contents($canonical));
            self::assertNotEmpty(glob($this->directory . '/.incoming-*'));
        });

        $this->writer->update($em, $release);

        self::assertTrue($duringFlush);
        self::assertSame('new-installer', file_get_contents($canonical));
        self::assertSame('PREPISKA-DayZ-Launcher-Setup-1.2.3.exe', $release->getFileName());
        self::assertSame(hash('sha256', 'new-installer'), $release->getSha256());
        self::assertSame(strlen('new-installer'), $release->getFileSize());
        self::assertSame([], glob($this->directory . '/.incoming-*'));
    }

    public function testDatabaseFailureKeepsSameVersionFileAndMetadata(): void
    {
        $release = $this->release('1.2.3', 'old-installer');
        $canonical = $this->storage->path($release->getFileName());
        $sibling = $this->storage->path('PREPISKA-DayZ-Launcher-Setup-9.9.9.exe');
        file_put_contents($sibling, 'other-release');
        $release->setUpload($this->upload('new-installer'));

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush')->willReturnCallback(function () use ($canonical): void {
            self::assertSame('old-installer', file_get_contents($canonical));
            self::assertNotEmpty(glob($this->directory . '/.incoming-*'));

            throw new \RuntimeException('database unavailable');
        });

        try {
            $this->writer->update($em, $release);
            self::fail('Ошибка базы должна всплыть.');
        } catch (\RuntimeException $error) {
            self::assertSame('database unavailable', $error->getMessage());
        }

        self::assertSame('old-installer', file_get_contents($canonical));
        self::assertSame('other-release', file_get_contents($sibling));
        self::assertSame('PREPISKA-DayZ-Launcher-Setup-1.2.3.exe', $release->getFileName());
        self::assertSame(hash('sha256', 'old-installer'), $release->getSha256());
        self::assertSame(strlen('old-installer'), $release->getFileSize());
        self::assertSame([], glob($this->directory . '/.incoming-*'));
    }

    public function testDatabaseFailureKeepsPreviousFileWhenVersionChanges(): void
    {
        $release = $this->release('1.0.0', 'old-installer');
        $previous = $this->storage->path('PREPISKA-DayZ-Launcher-Setup-1.0.0.exe');
        $release->setVersion('1.1.0');
        $release->setUpload($this->upload('new-installer'));

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('flush')->willThrowException(new \RuntimeException('constraint'));

        try {
            $this->writer->update($em, $release);
            self::fail('Ошибка базы должна всплыть.');
        } catch (\RuntimeException $error) {
            self::assertSame('constraint', $error->getMessage());
        }

        self::assertSame('old-installer', file_get_contents($previous));
        self::assertFileDoesNotExist($this->storage->path('PREPISKA-DayZ-Launcher-Setup-1.1.0.exe'));
        self::assertSame('PREPISKA-DayZ-Launcher-Setup-1.0.0.exe', $release->getFileName());
        self::assertSame(hash('sha256', 'old-installer'), $release->getSha256());
        self::assertSame([], glob($this->directory . '/.incoming-*'));
    }

    public function testSuccessfulVersionChangeRemovesOnlyPreviousFile(): void
    {
        $release = $this->release('1.0.0', 'old-installer');
        $sibling = $this->storage->path('PREPISKA-DayZ-Launcher-Setup-9.9.9.exe');
        file_put_contents($sibling, 'other-release');
        $release->setVersion('1.1.0');
        $release->setUpload($this->upload('new-installer'));

        $this->writer->update($this->flushingManager(), $release);

        self::assertFileDoesNotExist($this->storage->path('PREPISKA-DayZ-Launcher-Setup-1.0.0.exe'));
        self::assertSame('new-installer', file_get_contents($this->storage->path('PREPISKA-DayZ-Launcher-Setup-1.1.0.exe')));
        self::assertSame('other-release', file_get_contents($sibling));
        self::assertSame('PREPISKA-DayZ-Launcher-Setup-1.1.0.exe', $release->getFileName());
        self::assertSame(hash('sha256', 'new-installer'), $release->getSha256());
        self::assertSame([], glob($this->directory . '/.incoming-*'));
    }

    public function testPublishFailureRestoresMetadataAndRemovesOnlyStagedFile(): void
    {
        $release = $this->release('1.0.0', 'old-installer');
        $previous = $this->storage->path($release->getFileName());
        mkdir($this->storage->path('PREPISKA-DayZ-Launcher-Setup-1.2.3.exe'));
        file_put_contents($this->storage->path('PREPISKA-DayZ-Launcher-Setup-1.2.3.exe') . '/keep', 'x');
        $release->setVersion('1.2.3');
        $release->setUpload($this->upload('new-installer'));

        $shaAtFlush = [];
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::exactly(2))->method('flush')->willReturnCallback(function () use (&$shaAtFlush, $release): void {
            $shaAtFlush[] = $release->getSha256();
        });

        try {
            $this->writer->update($em, $release);
            self::fail('Ошибка публикации должна всплыть.');
        } catch (\RuntimeException $error) {
            self::assertSame('Не удалось опубликовать установщик.', $error->getMessage());
        }

        self::assertSame([hash('sha256', 'new-installer'), hash('sha256', 'old-installer')], $shaAtFlush);
        self::assertSame('old-installer', file_get_contents($previous));
        self::assertSame('PREPISKA-DayZ-Launcher-Setup-1.0.0.exe', $release->getFileName());
        self::assertSame(hash('sha256', 'old-installer'), $release->getSha256());
        self::assertSame(strlen('old-installer'), $release->getFileSize());
        self::assertSame('x', file_get_contents($this->storage->path('PREPISKA-DayZ-Launcher-Setup-1.2.3.exe') . '/keep'));
        self::assertSame([], glob($this->directory . '/.incoming-*'));
    }

    public function testNewReleaseFailureLeavesNoFile(): void
    {
        $release = new LauncherRelease();
        $release->setVersion('2.0.0');
        $release->setUpload($this->upload('new-installer'));

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('flush')->willThrowException(new \RuntimeException('insert failed'));

        try {
            $this->writer->persist($em, $release);
            self::fail('Ошибка базы должна всплыть.');
        } catch (\RuntimeException $error) {
            self::assertSame('insert failed', $error->getMessage());
        }

        self::assertFalse($release->hasFile());
        self::assertSame('', $release->getFileName());
        self::assertSame('', $release->getSha256());
        self::assertFileDoesNotExist($this->storage->path('PREPISKA-DayZ-Launcher-Setup-2.0.0.exe'));
        self::assertSame([], glob($this->directory . '/.incoming-*'));
    }

    public function testNotesUpdateDoesNotTouchPublishedFile(): void
    {
        $release = $this->release('1.2.3', 'old-installer');
        $release->setNotes('Только текст');

        $this->writer->update($this->flushingManager(), $release);

        self::assertSame('old-installer', file_get_contents($this->storage->path($release->getFileName())));
        self::assertSame(hash('sha256', 'old-installer'), $release->getSha256());
        self::assertSame([], glob($this->directory . '/.incoming-*'));
    }

    private function release(string $version, string $contents): LauncherRelease
    {
        $fileName = "PREPISKA-DayZ-Launcher-Setup-{$version}.exe";
        file_put_contents($this->storage->path($fileName), $contents);

        $release = new LauncherRelease();
        $release->setVersion($version);
        $release->setPublished(true);
        $release->attachFile($fileName, strlen($contents), hash('sha256', $contents));

        return $release;
    }

    private function upload(string $contents): UploadedFile
    {
        $path = $this->directory . '/upload-' . bin2hex(random_bytes(4)) . '.exe';
        file_put_contents($path, $contents);

        return new UploadedFile($path, 'setup.exe', null, null, true);
    }

    private function flushingManager(): EntityManagerInterface
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');

        return $em;
    }
}
