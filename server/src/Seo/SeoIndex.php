<?php

namespace App\Seo;

use App\Geo\CountryDatabase;
use App\ServerList\ServerCategories;
use App\ServerList\ServerListPublisher;
use App\ServerList\ServerPopulationHistory;
use App\ServerList\Utf8Text;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Компактный снимок серверов для страниц под поисковики: мониторинг, карты, режимы, страница сервера.
 *
 * Снимок хранится как данные. Компиляция большого массива PHP при холодном OPcache
 * превышала лимит памяти PHP-FPM. Имена серверов могут содержать произвольные байты.
 * Пересобирается после каждого обновления списка (cron раз в 2 минуты).
 */
final class SeoIndex
{
    private const FILE = 'seo-index.bin';
    /** Моды храним только у живых серверов: у пустых страница всё равно закрыта от индекса. */
    private const MAX_MODS = 80;

    /**
     * Сервер пропал из списка (выключен, сбой DZSA или его спрятали пустым) — страница остаётся 14 дней,
     * первые 7 из них в индексе: ночная пауза не должна превращать страницу в 404 и стирать позиции в Google
     * (24.10 из 2618 адресов sitemap в индексе было 65, а страницы с показами отдавали 404).
     */
    public const RETAIN_SECONDS = 14 * 86400;
    public const INDEX_OFFLINE_SECONDS = 7 * 86400;

    /** Карты, у которых ключ не совпадает с привычным названием в адресе. */
    private const MAP_SLUGS = ['chernarusplus' => 'chernarus', 'enoch' => 'livonia', 'deerisle' => 'deer-isle', 'takistanplus' => 'takistan'];

    private ?array $loaded = null;

    public function __construct(
        private readonly string $directory,
        private readonly ServerCategories $categories,
    ) {
    }

    /** @param list<array> $servers видимые серверы из ответа лаунчерам, уже отсортированы по онлайну */
    public function write(array $servers, array $populationSummary, int $updatedAt): void
    {
        $entries = [];
        // Названия модов повторяются у сотен серверов (CF, Community Online Tools…) — храним их один раз.
        $modNames = [];
        foreach ($servers as $server) {
            $ip = (string) ($server['ip'] ?? '');
            $queryPort = (int) ($server['queryPort'] ?? $server['port'] ?? 0);
            if ($ip === '' || $queryPort <= 0) {
                continue;
            }
            $slug = self::serverSlug($ip, $queryPort);
            if (isset($entries[$slug])) {
                continue;
            }
            $name = Utf8Text::clean((string) ($server['displayName'] ?? $server['name'] ?? ''));
            $players = (int) ($server['players'] ?? 0);
            $population = $populationSummary['servers'][ServerPopulationHistory::key($server)] ?? null;
            $categories = $this->categories->classify($server);
            $mods = [];
            if ($players > 0 || ($population['average'] ?? 0) >= 1) {
                foreach (array_slice($server['modIds'] ?? [], 0, self::MAX_MODS) as $i => $id) {
                    $mods[] = $id = (string) $id;
                    $modNames[$id] ??= (string) ($server['mods'][$i] ?? "Workshop {$id}");
                }
            }
            $mapName = (string) ($server['mapName'] ?? $server['map'] ?? 'Chernarus');

            $entries[$slug] = [
                'slug' => $slug,
                'name' => $name !== '' ? $name : 'Без названия',
                'short' => ServerListPublisher::shortName($name) ?: $name,
                'ip' => $ip,
                'gamePort' => (int) ($server['gamePort'] ?? $server['port'] ?? $queryPort),
                'queryPort' => $queryPort,
                'map' => self::mapSlug((string) ($server['map'] ?? ''), $mapName),
                'mapName' => $mapName,
                'players' => $players,
                'maxPlayers' => (int) ($server['maxPlayers'] ?? 0),
                'version' => (string) ($server['version'] ?? ''),
                'perspective' => (string) ($server['perspective'] ?? ''),
                'password' => (bool) ($server['password'] ?? false),
                'sponsor' => (bool) ($server['sponsor'] ?? false),
                'countryCode' => CountryDatabase::code((string) ($server['country'] ?? '')),
                'country' => CountryDatabase::name((string) ($server['country'] ?? '')),
                'time' => (string) ($server['serverTime'] ?? ''),
                'modCount' => count($server['modIds'] ?? []),
                'mods' => $mods,
                'modes' => $categories['modes'],
                'style' => $categories['style'],
                'hardcore' => $categories['hardcore'],
                'population' => $population === null ? null : array_intersect_key($population,
                    array_flip(['ready', 'average', 'activePercent', 'day', 'night', 'dayAverage', 'nightAverage', 'coverage'])),
                'lastSeen' => $updatedAt,
            ];
        }

        $previous = $this->read();
        foreach ($previous['servers'] as $slug => $old) {
            $lastSeen = (int) ($old['lastSeen'] ?? $previous['updatedAt']);
            if (isset($entries[$slug]) || $updatedAt - $lastSeen > self::RETAIN_SECONDS) {
                continue;
            }
            foreach ($old['mods'] as $id) {
                $modNames[$id] ??= $previous['modNames'][$id] ?? "Workshop {$id}";
            }
            $entries[$slug] = ['players' => 0, 'offline' => true, 'lastSeen' => $lastSeen,
                'wasIndexable' => $old['wasIndexable'] ?? self::lively($old)] + $old;
        }

        // Порядок «по онлайну» без учёта рекламы: страницы для поиска показывают живые серверы.
        uasort($entries, static fn (array $a, array $b) => $b['players'] <=> $a['players'] ?: strcmp($a['name'], $b['name']));

        (new Filesystem())->dumpFile(
            $this->directory . '/' . self::FILE,
            serialize(['updatedAt' => $updatedAt, 'modNames' => $modNames, 'servers' => $entries]),
        );
        $this->loaded = null;
    }

    /** @return array{updatedAt: int, servers: array<string, array>} */
    public function read(): array
    {
        if ($this->loaded === null) {
            $path = $this->directory . '/' . self::FILE;
            $data = is_file($path)
                ? unserialize(file_get_contents($path), ['allowed_classes' => false, 'max_depth' => 32])
                : null;
            $this->loaded = is_array($data) ? $data : ['updatedAt' => 0, 'modNames' => [], 'servers' => []];
            foreach ($this->loaded['servers'] as $slug => $server) {
                $this->loaded['servers'][$slug]['name'] = Utf8Text::clean((string) ($server['name'] ?? '')) ?: 'Без названия';
                $this->loaded['servers'][$slug]['short'] = Utf8Text::clean((string) ($server['short'] ?? '')) ?: $this->loaded['servers'][$slug]['name'];
            }
        }

        return $this->loaded;
    }

    /** Сервер с модами в виде [id, название] для страницы. */
    public function server(string $slug): ?array
    {
        $index = $this->read();
        $server = $index['servers'][$slug] ?? null;
        if ($server !== null) {
            $server['mods'] = array_map(static fn (string $id) => [$id, $index['modNames'][$id] ?? "Workshop {$id}"], $server['mods']);
        }

        return $server;
    }

    /** Серверы в сети (без удержанных пропавших). @param callable(array): bool $filter @return list<array> */
    public function servers(callable $filter): array
    {
        return array_values(array_filter($this->read()['servers'], static fn (array $server) => !($server['offline'] ?? false) && $filter($server)));
    }

    /** @return array<string, array{slug: string, name: string, servers: int, players: int}> по убыванию числа серверов */
    public function maps(): array
    {
        $maps = [];
        foreach ($this->servers(static fn () => true) as $server) {
            $map = &$maps[$server['map']];
            $map ??= ['slug' => $server['map'], 'name' => $server['mapName'], 'servers' => 0, 'players' => 0];
            $map['servers']++;
            $map['players'] += $server['players'];
            unset($map);
        }
        uasort($maps, static fn (array $a, array $b) => $b['servers'] <=> $a['servers']);

        return $maps;
    }

    /** Страница сервера стоит индексации, только если на нём играют: пустые серверы — тонкие страницы. */
    public static function isIndexable(array $server): bool
    {
        if ($server['offline'] ?? false) {
            return ($server['wasIndexable'] ?? false) && time() - (int) ($server['lastSeen'] ?? 0) <= self::INDEX_OFFLINE_SECONDS;
        }

        return self::lively($server);
    }

    private static function lively(array $server): bool
    {
        return $server['players'] > 0 || ($server['population']['average'] ?? 0) >= 1;
    }

    public static function serverSlug(string $ip, int $queryPort): string
    {
        return $ip . '-' . $queryPort;
    }

    public static function mapSlug(string $mapKey, string $mapName): string
    {
        return self::MAP_SLUGS[$mapKey] ?? trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($mapName)), '-') ?: 'chernarus';
    }
}
