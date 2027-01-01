<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Замер онлайна лаунчера за одну минуту UTC. Нет строки — минута без телеметрии, а не ноль. */
#[ORM\Entity]
class OnlineMinute
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 19)]
        private string $minute,
        #[ORM\Column]
        private int $users,
        #[ORM\Column]
        private int $searchUsers,
    ) {
    }

    public function getMinute(): string { return $this->minute; }
    public function getUsers(): int { return $this->users; }
    public function getSearchUsers(): int { return $this->searchUsers; }
}
