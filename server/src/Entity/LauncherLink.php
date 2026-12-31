<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Выданный одноразовый токен связи посадки и лаунчера. Хранится только хэш. */
#[ORM\Entity]
#[ORM\Table(name: 'launcher_link')]
class LauncherLink
{
    #[ORM\Id]
    #[ORM\Column(length: 64)]
    private string $tokenHash;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $visitorId;

    #[ORM\Column(length: 32)]
    private string $source;

    #[ORM\Column(length: 512)]
    private string $landingPath;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $serverSlug;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $consumedAt = null;

    #[ORM\Column(length: 36, nullable: true)]
    private ?string $launcherId = null;

    public function __construct(string $tokenHash, ?string $visitorId, string $source, string $landingPath, ?string $serverSlug, \DateTimeImmutable $createdAt, \DateTimeImmutable $expiresAt)
    {
        $this->tokenHash = $tokenHash;
        $this->visitorId = $visitorId;
        $this->source = $source;
        $this->landingPath = $landingPath;
        $this->serverSlug = $serverSlug;
        $this->createdAt = $createdAt;
        $this->expiresAt = $expiresAt;
    }
}
