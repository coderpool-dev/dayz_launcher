<?php

namespace App\Traffic;

use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;

/** Одноразовый непрозрачный токен сайт → лаунчер. В токене нет персональных данных. */
final class LauncherLinkStore
{
    public const TTL_SECONDS = 7 * 86400;

    public function __construct(
        private readonly Connection $db,
        private readonly ClockInterface $clock,
    ) {
    }

    public function issue(?string $visitorId, string $source, string $landingPath, ?string $serverSlug): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
        $now = $this->clock->now();
        $this->db->insert('launcher_link', [
            'token_hash' => hash('sha256', $token),
            'visitor_id' => $visitorId,
            'source' => substr($source, 0, 32),
            'landing_path' => substr($landingPath, 0, 512),
            'server_slug' => $serverSlug !== null ? substr($serverSlug, 0, 64) : null,
            'created_at' => $now->format('Y-m-d H:i:s'),
            'expires_at' => $now->modify('+' . self::TTL_SECONDS . ' seconds')->format('Y-m-d H:i:s'),
            'consumed_at' => null,
            'launcher_id' => null,
        ]);

        return $token;
    }

    /** @return array{source: string, landing_path: string, server_slug: ?string}|null */
    public function consume(string $token, string $launcherId): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/', $token)) {
            return null;
        }

        $hash = hash('sha256', $token);
        $row = $this->db->fetchAssociative('SELECT * FROM launcher_link WHERE token_hash = ?', [$hash]);
        if ($row === false || $row['consumed_at'] !== null) {
            return null;
        }
        if ($row['expires_at'] < $this->clock->now()->format('Y-m-d H:i:s')) {
            return null;
        }

        $this->db->update('launcher_link', [
            'consumed_at' => $this->clock->now()->format('Y-m-d H:i:s'),
            'launcher_id' => $launcherId,
        ], ['token_hash' => $hash]);

        return [
            'source' => (string) $row['source'],
            'landing_path' => (string) $row['landing_path'],
            'server_slug' => $row['server_slug'] !== null ? (string) $row['server_slug'] : null,
        ];
    }
}
