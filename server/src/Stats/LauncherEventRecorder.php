<?php

namespace App\Stats;

use App\Entity\DailyActivity;
use App\Entity\DayzStartEvent;
use App\Entity\LauncherInstall;
use App\Entity\PlayEvent;
use App\Traffic\LauncherLinkStore;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Сохраняет события лаунчера:
 *  - LauncherInstall — последняя активность установки (онлайн, версия);
 *  - DailyActivity   — пользовался ли лаунчером в этот день;
 *  - PlayEvent       — нажатие «Играть», не старт DayZ;
 *  - DayzStartEvent  — подтверждённый клиентом старт процесса.
 * IP посетителя в эти записи не пишется.
 */
final class LauncherEventRecorder
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly LauncherLinkStore $links,
        private readonly LauncherSessions $sessions,
    ) {
    }

    public function record(LauncherEvent $event): void
    {
        $now = $this->clock->now();

        $install = $this->em->find(LauncherInstall::class, $event->launcherId);
        if ($install === null) {
            $install = new LauncherInstall($event->launcherId, '', $event->version, $now);
            $this->em->persist($install);
        } else {
            $install->touch('', $event->version, $now);
        }

        $this->rememberDailyActivity($event, $now);
        $this->sessions->touch($event, $now);

        if ($event->type === LauncherEvent::START) {
            $install->registerStart();
        }

        if ($event->linkToken !== '') {
            $this->links->consume($event->linkToken, $event->launcherId);
        }

        if ($event->type === LauncherEvent::PLAY) {
            $install->registerPlay();
            $this->em->persist(new PlayEvent($now, $event->launcherId, '', $event->version, $event->serverId, $event->serverName, $event->serverAddress));
        }

        if ($event->type === LauncherEvent::DAYZ_START) {
            if ($event->eventId !== '') {
                $exists = $this->em->getRepository(DayzStartEvent::class)->findOneBy(['eventId' => $event->eventId]);
                if ($exists !== null) {
                    $this->em->flush();

                    return;
                }
            }
            $this->em->persist(new DayzStartEvent($now, $event->launcherId, $event->version, $event->serverId, $event->serverName, $event->serverAddress, $event->eventId !== '' ? $event->eventId : null));
        }

        $this->em->flush();
    }

    private function rememberDailyActivity(LauncherEvent $event, \DateTimeImmutable $now): void
    {
        $day = $now->setTime(0, 0);
        $exists = $this->em->getRepository(DailyActivity::class)->count([
            'day' => $day,
            'launcherId' => $event->launcherId,
        ]) > 0;

        if (!$exists) {
            $this->em->persist(new DailyActivity($day, $event->launcherId, ''));
        }
    }
}
