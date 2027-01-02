<?php

namespace App\Tests\Controller;

use App\Entity\AdminUser;
use App\Entity\LauncherRelease;
use App\Entity\LauncherInstall;
use App\Entity\PlayEvent;
use App\Release\ReleaseStorage;
use App\Tests\DatabaseWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class AdminTest extends DatabaseWebTestCase
{
    public function testAdminRequiresLogin(): void
    {
        $this->client->request('GET', '/admin');

        self::assertResponseRedirects('/admin/login');
    }

    public function testWrongPasswordIsRejected(): void
    {
        $this->createAdmin('admin', 'correct-password');

        $this->login('admin', 'wrong-password');

        self::assertResponseRedirects('/admin/login');
        $this->client->followRedirect();
        self::assertSelectorExists('.alert-danger, .invalid-feedback, .login-error, [class*="error"]');
    }

    public function testDashboardAndSectionsOpen(): void
    {
        $this->createAdmin('admin', 'correct-password');
        $this->login('admin', 'correct-password');
        self::assertResponseRedirects('/admin');

        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Онлайн сейчас');
        self::assertStringNotContainsString('Уникальных IP', (string) $this->client->getResponse()->getContent());

        foreach (['/admin/sponsor-server', '/admin/sponsor-server/new', '/admin/launcher-release', '/admin/launcher-release/new', '/admin/play-event', '/admin/launcher-install'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
        }
    }

    public function testInstallationOnlineBadgesAreAccessible(): void
    {
        $this->createAdmin('admin', 'correct-password');
        $this->persist(
            new LauncherInstall('online-install', '192.0.2.1', '1.2.6', new \DateTimeImmutable()),
            new LauncherInstall('offline-install', '192.0.2.2', '1.2.5', new \DateTimeImmutable('-1 day')),
        );
        $this->login('admin', 'correct-password');
        $this->client->request('GET', '/admin/launcher-install');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.badge-boolean-true');
        self::assertSelectorExists('.badge-boolean-false');
        self::assertSelectorNotExists('.badge-danger');
    }

    public function testPopularServersCountLaunchersNotIps(): void
    {
        $this->createAdmin('admin', 'correct-password');
        $now = new \DateTimeImmutable();
        $this->persist(
            new PlayEvent($now, '3f2b7c1e-8a4d-4e5f-9b6a-0c1d2e3f4a5b', '192.0.2.10', '1.2.0', '1', 'PODPIVAS', '192.0.2.10:2302'),
            new PlayEvent($now, '3f2b7c1e-8a4d-4e5f-9b6a-0c1d2e3f4a5b', '192.0.2.10', '1.2.0', '1', 'PODPIVAS', '192.0.2.10:2302'),
            new PlayEvent($now, 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee', '192.0.2.10', '1.2.0', '1', 'PODPIVAS', '192.0.2.10:2302'),
        );
        $this->login('admin', 'correct-password');
        $crawler = $this->client->request('GET', '/admin');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table.stats-servers thead', 'Уникальных лаунчеров');
        $cells = $crawler->filter('table.stats-servers tbody td');
        self::assertSame('3', trim($cells->eq(2)->text()));
        self::assertSame('2', trim($cells->eq(3)->text()));
        self::assertStringNotContainsString('Уникальных IP', (string) $this->client->getResponse()->getContent());
    }

    public function testUploadRelease(): void
    {
        $this->createAdmin('admin', 'correct-password');
        $this->login('admin', 'correct-password');

        // Минимальный заголовок Windows-исполняемого файла: валидатор проверяет и расширение, и MIME-тип.
        $content = 'MZ' . str_repeat("\0", 58) . pack('V', 64) . "PE\0\0" . str_repeat("\0", 200);
        $installer = sys_get_temp_dir() . '/prepiska-test-setup.exe';
        file_put_contents($installer, $content);

        $crawler = $this->client->request('GET', '/admin/launcher-release/new');
        $form = $crawler->filter('form[name="LauncherRelease"]')->form();
        $form['LauncherRelease[version]'] = '2.0.0';
        $form['LauncherRelease[notes]'] = 'Новая версия';
        $form['LauncherRelease[upload]']->upload($installer);
        $this->client->submit($form);

        self::assertResponseRedirects();
        $release = $this->em->getRepository(LauncherRelease::class)->findOneBy(['version' => '2.0.0']);
        self::assertNotNull($release);
        self::assertSame('PREPISKA-DayZ-Launcher-Setup-2.0.0.exe', $release->getFileName());
        self::assertSame(hash('sha256', $content), $release->getSha256());

        $this->client->request('GET', '/api/launcher/update', ['version' => '1.0.0']);
        self::assertSame('2.0.0', json_decode((string) $this->client->getResponse()->getContent(), true)['latestVersion']);
    }

    public function testReplacingSameVersionKeepsDownloadUrl(): void
    {
        $this->createAdmin('admin', 'correct-password');
        $this->login('admin', 'correct-password');
        $storage = static::getContainer()->get(ReleaseStorage::class);
        $old = 'old-installer-bytes';
        $release = $this->publishedRelease($storage, '1.2.3', $old);

        $crawler = $this->client->request('GET', '/admin/launcher-release/' . $release->getId() . '/edit');
        $uploadedPath = $this->installerFile('new-installer-bytes');
        $uploaded = (string) file_get_contents($uploadedPath);
        $form = $crawler->filter('form[name="LauncherRelease"]')->form();
        $form['LauncherRelease[upload]']->upload($uploadedPath);
        $this->client->submit($form);

        self::assertResponseRedirects();
        $path = $storage->path('PREPISKA-DayZ-Launcher-Setup-1.2.3.exe');
        self::assertSame($uploaded, file_get_contents($path));
        self::assertSame([], glob(dirname($path) . '/.incoming-*') ?: []);

        $this->client->request('GET', '/download/1.2.3');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Content-SHA256', hash('sha256', $uploaded));
        self::assertStringContainsString(
            'PREPISKA-DayZ-Launcher-Setup-1.2.3.exe',
            (string) $this->client->getResponse()->headers->get('content-disposition'),
        );
    }

    public function testFailedReleaseSaveKeepsPublishedInstaller(): void
    {
        $this->client->disableReboot();
        $this->createAdmin('admin', 'correct-password');
        $this->login('admin', 'correct-password');
        $storage = static::getContainer()->get(ReleaseStorage::class);
        $old = 'old-installer-bytes';
        $release = $this->publishedRelease($storage, '1.2.3', $old);
        $sibling = $storage->path('PREPISKA-DayZ-Launcher-Setup-9.9.9.exe');
        (new Filesystem())->dumpFile($sibling, 'other-release');

        $crawler = $this->client->request('GET', '/admin/launcher-release/' . $release->getId() . '/edit');
        static::getContainer()->get(EntityManagerInterface::class)->getEventManager()->addEventListener(
            Events::onFlush,
            new class {
                public function onFlush(OnFlushEventArgs $args): void
                {
                    foreach ([...$args->getObjectManager()->getUnitOfWork()->getScheduledEntityUpdates(), ...$args->getObjectManager()->getUnitOfWork()->getScheduledEntityInsertions()] as $entity) {
                        if ($entity instanceof LauncherRelease) {
                            throw new \RuntimeException('release save failed');
                        }
                    }
                }
            },
        );
        $form = $crawler->filter('form[name="LauncherRelease"]')->form();
        $form['LauncherRelease[upload]']->upload($this->installerFile('new-installer-bytes'));
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(500);
        self::assertSame('old-installer-bytes', file_get_contents($storage->path('PREPISKA-DayZ-Launcher-Setup-1.2.3.exe')));
        self::assertSame('other-release', file_get_contents($sibling));
        self::assertSame([], glob(dirname($sibling) . '/.incoming-*') ?: []);
        $row = static::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT file_name, sha256, file_size FROM launcher_release WHERE version = ?',
            ['1.2.3'],
        );
        self::assertSame('PREPISKA-DayZ-Launcher-Setup-1.2.3.exe', $row['file_name']);
        self::assertSame(hash('sha256', $old), $row['sha256']);
        self::assertSame(strlen($old), (int) $row['file_size']);

        static::ensureKernelShutdown();
        $client = static::createClient();
        $client->getCookieJar()->set(new Cookie('pa_consent', 'yes'));
        $client->request('GET', '/download/1.2.3');
        self::assertResponseIsSuccessful();
        self::assertSame(hash('sha256', $old), $client->getResponse()->headers->get('X-Content-SHA256'));
    }

    private function publishedRelease(ReleaseStorage $storage, string $version, string $contents): LauncherRelease
    {
        $fileName = "PREPISKA-DayZ-Launcher-Setup-{$version}.exe";
        (new Filesystem())->dumpFile($storage->path($fileName), $contents);

        $release = new LauncherRelease();
        $release->setVersion($version);
        $release->setPublished(true);
        $release->attachFile($fileName, strlen($contents), hash('sha256', $contents));
        $this->persist($release);

        return $release;
    }

    private function installerFile(string $contents): string
    {
        $content = 'MZ' . str_repeat("\0", 58) . pack('V', 64) . "PE\0\0" . str_repeat("\0", 200) . $contents;
        $installer = sys_get_temp_dir() . '/prepiska-test-setup-' . bin2hex(random_bytes(4)) . '.exe';
        file_put_contents($installer, $content);

        return $installer;
    }

    private function createAdmin(string $username, string $password): void
    {
        $user = new AdminUser($username);
        $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, $password));
        $this->persist($user);
    }

    private function login(string $username, string $password): void
    {
        $crawler = $this->client->request('GET', '/admin/login');
        $form = $crawler->filter('form')->form();
        $form['_username'] = $username;
        $form['_password'] = $password;
        $this->client->submit($form);
    }
}
