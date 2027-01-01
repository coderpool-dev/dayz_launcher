<?php

namespace App\Stats;

use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;

/**
 * Метрики роста из поиска: первые запуски DayZ, D7 по запуску и поминутный онлайн лаунчера.
 * Подтверждения подключения к серверу у клиента нет, поэтому игровой онлайн не показывается.
 */
final class GrowthStats
{
    public const ORGANIC = ['google', 'yandex', 'bing', 'duckduckgo'];
    public const ATTRIBUTION_HOURS = 168;
    public const COHORT_DAYS = 28;

    /** Минута считается, когда все её сессии уже могли закончиться по тайм-ауту. */
    private const SETTLE_MINUTES = 3;
    private const FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private readonly Connection $db,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Записывает одну устоявшуюся минуту. Пропущенные запуски не восстанавливаются: они остаются пропуском телеметрии.
     *
     * @return array{minute: string, users: int, searchUsers: int}
     */
    public function recordMinute(): array
    {
        $now = $this->now();
        $minute = $now->setTime((int) $now->format('H'), (int) $now->format('i'))->modify('-' . self::SETTLE_MINUTES . ' minutes');
        $active = $this->db->fetchFirstColumn(
            'SELECT DISTINCT launcher_id FROM launcher_session WHERE started_at < ? AND COALESCE(ended_at, last_seen_at) >= ?',
            [$this->toDb($minute->modify('+1 minute')), $this->toDb($minute)],
        );
        $cohort = [];
        $from = $minute->modify('-' . self::COHORT_DAYS . ' days');
        foreach ($this->activations() as $activation) {
            if (in_array($activation['source'], self::ORGANIC, true) && $activation['at'] > $from && $activation['at'] <= $minute) {
                $cohort[$activation['launcherId']] = true;
            }
        }
        $row = [
            'minute' => $minute->format(self::FORMAT),
            'users' => count($active),
            'searchUsers' => count(array_intersect_key(array_flip($active), $cohort)),
        ];
        $this->db->executeStatement(
            'INSERT INTO online_minute (minute, users, search_users) VALUES (?, ?, ?) ON CONFLICT(minute) DO NOTHING',
            array_values($row),
        );

        return $row;
    }

    /** Агрегаты без идентификаторов. */
    public function report(int $days = self::COHORT_DAYS): array
    {
        $activations = $this->activations();
        $sources = array_count_values(array_column($activations, 'source'));
        arsort($sources);

        return [
            'product' => 'prepiska',
            'generatedAt' => $this->now()->format(\DATE_ATOM),
            'activations' => ['total' => count($activations), 'bySource' => $sources,
                'unknownShare' => $activations === [] ? null : round(($sources['unknown'] ?? 0) / count($activations), 4)],
            'd7ByLaunch' => $this->d7($activations),
            'd7ByConnection' => null,
            'gameOnline' => null,
            'online' => $this->online($days),
        ];
    }

    /**
     * Первый подтверждённый запуск DayZ каждой установки. Источник — первая органическая посадка за 168 часов
     * до запуска, если согласие связало посетителя с установкой токеном. Иначе источник неизвестен.
     *
     * @return list<array{launcherId: string, at: \DateTimeImmutable, source: string, landing: ?string}>
     */
    private function activations(): array
    {
        $result = [];
        foreach ($this->db->fetchAllKeyValue('SELECT launcher_id, MIN(created_at) FROM dayz_start_event GROUP BY launcher_id') as $launcherId => $at) {
            $startedAt = (new \DateTimeImmutable($at))->setTimezone(new \DateTimeZone('UTC'));
            $from = $this->toDb($startedAt->modify('-' . self::ATTRIBUTION_HOURS . ' hours'));
            $visits = $this->db->fetchAllAssociative(
                "SELECT t.source, t.landing_path FROM launcher_link l
                 JOIN traffic_event t ON t.visitor_id = l.visitor_id AND t.type = 'visit' AND t.verification = 'confirmed'
                 WHERE l.launcher_id = ? AND l.consumed_at <= ? AND t.created_at BETWEEN ? AND ?
                 ORDER BY t.created_at, t.id",
                [$launcherId, $at, $from, $at],
            );
            $organic = array_values(array_filter($visits, static fn (array $visit) => in_array($visit['source'], self::ORGANIC, true)));
            $visit = $organic[0] ?? $visits[0] ?? null;
            $result[] = [
                'launcherId' => (string) $launcherId,
                'at' => $startedAt,
                'source' => $visit['source'] ?? 'unknown',
                'landing' => $visit !== null ? explode('?', $visit['landing_path'])[0] : null,
            ];
        }

        return $result;
    }

    /** Повторный запуск DayZ на седьмой календарный день UTC. Только когорты, у которых этот день закончился. */
    private function d7(array $activations): array
    {
        $today = $this->now()->setTime(0, 0);
        $groups = [];
        foreach ($activations as $activation) {
            $day = $activation['at']->setTime(0, 0)->modify('+7 days');
            if ($day >= $today) {
                continue;
            }
            $returned = (bool) $this->db->fetchOne(
                'SELECT 1 FROM dayz_start_event WHERE launcher_id = ? AND created_at >= ? AND created_at < ? LIMIT 1',
                [$activation['launcherId'], $this->toDb($day), $this->toDb($day->modify('+1 day'))],
            );
            foreach (['all', $activation['source']] as $group) {
                $groups[$group] ??= ['matured' => 0, 'returned' => 0];
                $groups[$group]['matured']++;
                $groups[$group]['returned'] += (int) $returned;
            }
        }

        return array_map(static fn (array $group) => $group + ['rate' => round($group['returned'] / $group['matured'], 4)], $groups);
    }

    /** Нулевые минуты входят в среднее, минуты без телеметрии — нет, их доля показана отдельно. */
    private function online(int $days): array
    {
        $today = $this->now()->setTime(0, 0);
        $from = $today->modify("-{$days} days");
        $rows = $this->db->fetchAllAssociative(
            'SELECT SUBSTR(minute, 1, 10) AS day, COUNT(*) AS minutes, SUM(users) AS users, MAX(users) AS peak, SUM(search_users) AS search
             FROM online_minute WHERE minute >= ? AND minute < ? GROUP BY SUBSTR(minute, 1, 10) ORDER BY day',
            [$from->format(self::FORMAT), $today->format(self::FORMAT)],
        );
        $minutes = (int) array_sum(array_column($rows, 'minutes'));
        $average = static fn (string $key, int $minutes, array $rows): ?float => $minutes === 0 ? null : round(array_sum(array_column($rows, $key)) / $minutes, 4);

        return [
            'from' => $from->format('Y-m-d'),
            'to' => $today->modify('-1 day')->format('Y-m-d'),
            'average' => $average('users', $minutes, $rows),
            'peak' => $rows === [] ? null : max(array_map('intval', array_column($rows, 'peak'))),
            'searchAverage' => $average('search', $minutes, $rows),
            'missingShare' => round(1 - $minutes / ($days * 1440), 4),
            'daily' => array_map(static fn (array $row) => [
                'day' => $row['day'],
                'average' => $average('users', (int) $row['minutes'], [$row]),
                'peak' => (int) $row['peak'],
                'searchAverage' => $average('search', (int) $row['minutes'], [$row]),
                'missingMinutes' => 1440 - (int) $row['minutes'],
            ], $rows),
        ];
    }

    /** Таблицы приложения хранят время в его часовом поясе (Kernel), online_minute — в UTC. */
    private function toDb(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format(self::FORMAT);
    }

    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
    }
}
