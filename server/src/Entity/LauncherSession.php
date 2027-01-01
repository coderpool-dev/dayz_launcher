<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Непрерывное время, пока лаунчер открыт. Разрыв сигнала закрывает сессию на последнем сигнале. */
#[ORM\Entity]
#[ORM\Index(fields: ['launcherId', 'endedAt'])]
#[ORM\Index(fields: ['lastSeenAt', 'startedAt'])]
class LauncherSession
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $endedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $lastSeenAt;

    public function __construct(
        #[ORM\Column(length: 36)]
        private string $launcherId,
        #[ORM\Column]
        private \DateTimeImmutable $startedAt,
    ) {
        $this->lastSeenAt = $startedAt;
    }

    public function getId(): ?int { return $this->id; }
    public function getLauncherId(): string { return $this->launcherId; }
    public function getStartedAt(): \DateTimeImmutable { return $this->startedAt; }
    public function getLastSeenAt(): \DateTimeImmutable { return $this->lastSeenAt; }
    public function getEndedAt(): ?\DateTimeImmutable { return $this->endedAt; }

    public function seen(\DateTimeImmutable $at): void
    {
        $this->lastSeenAt = max($this->lastSeenAt, $at);
    }

    public function end(\DateTimeImmutable $at): void
    {
        $this->endedAt = $at;
    }
}
