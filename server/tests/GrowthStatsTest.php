<?php

namespace App\Tests;

use App\Entity\LauncherSession;
use App\Entity\OnlineMinute;
use App\Entity\TrafficEvent;
use App\Stats\GrowthStats;
use App\Traffic\LauncherLinkStore;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/** Онлайн, активация и D7 на тестовых часах: успех, отказ, повтор, потеря связи, возврат, без согласия. */
final class GrowthStatsTest extends DatabaseWebTestCase
{
    use ClockSensitiveTrait;

    private const A = '3f2b7c1e-8a4d-4e5f-9b6a-0c1d2e3f4a5b';
    private const B = '4f2b7c1e-8a4d-4e5f-9b6a-0c1d2e3f4a5b';

    public function testMinuteOnlineMatchesAManualCount(): void
    {
        // A открыт 12:00:10–12:02:10, затем связь пропала. B открыт 12:01:00 и закрыт в 12:01:30.
        foreach (['12:00:10', '12:00:40', '12:01:10', '12:01:40', '12:02:10'] as $time) {
            $this->send(self::A, $time === '12:00:10' ? 'start' : 'heartbeat', $time);
        }
        $this->send(self::B, 'start', '12:01:00');
        $this->send(self::B, 'stop', '12:01:30');
        $this->send(self::A, 'heartbeat', '12:07:00');

        $expected = ['11:59' => 0, '12:00' => 1, '12:01' => 2, '12:02' => 1, '12:03' => 0, '12:06' => 0, '12:07' => 1];
        foreach ($expected as $minute => $users) {
            self::assertSame($users, $this->record("2027-02-01 {$minute}"), $minute);
        }
        self::assertCount(3, $this->em->getRepository(LauncherSession::class)->findAll(), 'Разрыв больше 120 секунд — новая сессия');

        self::clock('2027-02-02 00:10:00');
        $online = $this->stats()->report(1)['online'];
        self::assertSame(round(5 / 7, 4), $online['average'], 'Нули входят в среднее');
        self::assertSame(2, $online['peak']);
        self::assertSame(1440 - 7, $online['daily'][0]['missingMinutes']);
        self::assertSame(round(1 - 7 / 1440, 4), $online['missingShare']);
    }

    public function testRepeatedRecordAndOldClientsDoNotChangeTheMinute(): void
    {
        $this->send(self::A, 'start', '12:00:10');
        $this->send(self::B, 'start', '12:00:20', ['heartbeatSeconds' => null]);
        self::assertSame(1, $this->record('2027-02-01 12:00'), 'Клиент с сигналом раз в 5 минут в онлайн не входит');
        $this->send(self::B, 'start', '12:00:30');
        $this->record('2027-02-01 12:00');
        $this->em->clear();
        self::assertCount(1, $this->em->getRepository(OnlineMinute::class)->findAll());
        self::assertSame(1, $this->em->getRepository(OnlineMinute::class)->findAll()[0]->getUsers());
    }

    public function testActivationAttributionD7AndSearchCohort(): void
    {
        $visitor = str_repeat('a', 32);
        $this->visit('google', '/monitoring/pve?lang=en', $visitor, '2027-01-31 10:00:00');
        $this->visit('yandex', '/dayz-qe', $visitor, '2027-02-01 10:00:00');
        self::clock('2027-02-01 11:00:00');
        $token = static::getContainer()->get(LauncherLinkStore::class)->issue($visitor, 'yandex', '/dayz-qe', null);

        $this->send(self::A, 'start', '12:00:00', ['linkToken' => $token]);
        // Нажатие «Играть» без запуска процесса — отказ, не активация.
        $this->send(self::B, 'play', '12:00:05');
        $this->send(self::A, 'dayz_start', '12:00:10', ['eventId' => 'e-1']);
        $this->send(self::A, 'dayz_start', '12:00:10', ['eventId' => 'e-1']);

        self::clock('2027-02-01 12:30:00');
        $report = $this->stats()->report();
        self::assertSame(['total' => 1, 'bySource' => ['google' => 1], 'unknownShare' => 0.0], $report['activations'], 'Первая органическая посадка, не последняя');
        self::assertSame([], $report['d7ByLaunch'], 'Когорта не созрела');
        self::assertNull($report['gameOnline']);

        // B запускает DayZ без связи с посадкой.
        $this->send(self::B, 'dayz_start', '12:01:00', ['eventId' => 'e-2']);
        self::clock('2027-02-01 12:04:10');
        self::assertSame(['minute' => '2027-02-01 12:01:00', 'users' => 1, 'searchUsers' => 0], $this->stats()->recordMinute());
        $this->send(self::A, 'heartbeat', '12:01:30');
        self::clock('2027-02-01 12:04:20');
        $this->em->getConnection()->executeStatement('DELETE FROM online_minute');
        self::assertSame(['minute' => '2027-02-01 12:01:00', 'users' => 2, 'searchUsers' => 1], $this->stats()->recordMinute());

        $this->send(self::A, 'dayz_start', '23:59:59', ['eventId' => 'e-3'], '2027-02-08');
        self::clock('2027-02-08 23:59:59');
        self::assertSame([], $this->stats()->report()['d7ByLaunch'], 'Седьмой день ещё идёт');
        self::clock('2027-02-09 00:00:01');
        self::assertSame([
            'all' => ['matured' => 2, 'returned' => 1, 'rate' => 0.5],
            'google' => ['matured' => 1, 'returned' => 1, 'rate' => 1.0],
            'unknown' => ['matured' => 1, 'returned' => 0, 'rate' => 0.0],
        ], $this->stats()->report()['d7ByLaunch']);
    }

    public function testLandingOlderThan168HoursAndMissingConsentStayUnknown(): void
    {
        $visitor = str_repeat('b', 32);
        $this->visit('google', '/', $visitor, '2027-01-25 11:59:59');
        self::clock('2027-02-01 11:00:00');
        $token = static::getContainer()->get(LauncherLinkStore::class)->issue($visitor, 'google', '/', null);
        $this->send(self::A, 'start', '12:00:00', ['linkToken' => $token]);
        $this->send(self::A, 'dayz_start', '12:00:00', ['eventId' => 'e-1']);
        $this->send(self::B, 'dayz_start', '12:00:00', ['eventId' => 'e-2']);
        self::assertSame(['unknown' => 2], $this->stats()->report()['activations']['bySource']);
    }

    /** Сценарии записаны в UTC, часы приложения идут по его поясу, как на сервере. */
    private static function clock(string $utc): void
    {
        self::mockTime(self::local($utc));
    }

    private static function local(string $utc): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($utc . ' UTC'))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    private function stats(): GrowthStats
    {
        return static::getContainer()->get(GrowthStats::class);
    }

    private function record(string $minute): int
    {
        self::clock((new \DateTimeImmutable($minute . ':30 UTC'))->modify('+3 minutes')->format('Y-m-d H:i:s'));

        return $this->stats()->recordMinute()['users'];
    }

    private function visit(string $source, string $path, string $visitor, string $at): void
    {
        $event = new TrafficEvent(TrafficEvent::VISIT, $source, null, null, $path, null, null, '', self::local($at));
        $event->identify(TrafficEvent::CONFIRMED, $visitor, null, 'test');
        $this->persist($event);
    }

    private function send(string $launcher, string $type, string $time, array $extra = [], string $day = '2027-02-01'): void
    {
        self::clock("{$day} {$time}");
        $payload = array_filter($extra + ['event' => $type, 'version' => '1.2.12', 'heartbeatSeconds' => '30'], static fn ($value) => $value !== null);
        $this->client->request('POST', '/api/launcher/events', server: ['HTTP_X_LAUNCHER_GUID' => $launcher, 'CONTENT_TYPE' => 'application/json'], content: json_encode($payload));
        self::assertResponseIsSuccessful();
    }
}
