<?php

namespace App\Stats;

use App\Entity\LauncherSession;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Сессии лаунчера для поминутного онлайна. Учитываются только клиенты, которые сами сообщили
 * интервал сигнала не больше 30 секунд: старые версии шлют сигнал раз в 5 минут, по ним онлайн не посчитать.
 */
final class LauncherSessions
{
    public const HEARTBEAT_SECONDS = 30;
    public const TIMEOUT_SECONDS = 120;

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** Вызывающий сам делает flush. */
    public function touch(LauncherEvent $event, \DateTimeImmutable $now): void
    {
        if ($event->heartbeatSeconds < 1 || $event->heartbeatSeconds > self::HEARTBEAT_SECONDS) {
            return;
        }

        $session = $this->em->getRepository(LauncherSession::class)
            ->findOneBy(['launcherId' => $event->launcherId, 'endedAt' => null], ['id' => 'DESC']);

        if ($session !== null && $now->getTimestamp() - $session->getLastSeenAt()->getTimestamp() >= self::TIMEOUT_SECONDS) {
            $session->end($session->getLastSeenAt());
            $session = null;
        }

        if ($event->type === LauncherEvent::STOP) {
            $session?->seen($now);
            $session?->end($now);

            return;
        }

        if ($session === null) {
            $this->em->persist(new LauncherSession($event->launcherId, $now));
        } else {
            $session->seen($now);
        }
    }
}
