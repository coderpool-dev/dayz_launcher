<?php

namespace App\Seo;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** Адреса страниц, открытых для индексации: для sitemap.xml и отправки в IndexNow. */
final class SeoUrls
{
    public const HOST = 'https://prepiskadayz.ru';

    public function __construct(
        private readonly SeoIndex $index,
        private readonly UrlGeneratorInterface $urls,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    /** @return list<array{loc: string, lastmod: int|null, fingerprint: string}> */
    public function all(): array
    {
        $monitoringAt = $this->index->collectionChangedAt('all');
        $list = [
            $this->staticUrl('landing', 'templates/landing/index.html.twig'),
            ['loc' => self::HOST . $this->urls->generate('monitoring'), 'lastmod' => $monitoringAt, 'fingerprint' => 'monitoring:' . (string) $monitoringAt],
            $this->staticUrl('guide_mods', 'templates/landing/guide_mods.html.twig', strtotime('2026-12-31 UTC') ?: null),
            $this->staticUrl('guide_qe', 'templates/landing/guide_qe.html.twig'),
            $this->staticUrl('guide_dzsa', 'templates/landing/guide_dzsa.html.twig'),
            $this->staticUrl('guide_red_launcher', 'templates/landing/guide_red_launcher.html.twig'),
            $this->staticUrl('guide_dzsa_launcher', 'templates/landing/guide_dzsa_launcher.html.twig'),
        ];
        foreach (array_keys(MonitoringPages::modes()) as $mode) {
            // Страница режима без серверов отдаёт noindex: в карте ей не место.
            if ($this->index->servers(static fn (array $server) => MonitoringPages::matchesMode((string) $mode, $server)) === []) {
                continue;
            }
            $changedAt = $this->index->collectionChangedAt('mode:' . $mode);
            $list[] = ['loc' => self::HOST . $this->urls->generate('monitoring_mode', ['mode' => $mode]), 'lastmod' => $changedAt, 'fingerprint' => 'mode:' . $mode . ':' . (string) $changedAt];
        }
        foreach ($this->index->maps() as $map) {
            if ($map['servers'] >= MonitoringPages::MAP_MIN_SERVERS) {
                $changedAt = $this->index->collectionChangedAt('map:' . $map['slug']);
                $list[] = ['loc' => self::HOST . $this->urls->generate('monitoring_map', ['map' => $map['slug']]), 'lastmod' => $changedAt, 'fingerprint' => 'map:' . $map['slug'] . ':' . (string) $changedAt];
            }
        }
        foreach ($this->index->read()['servers'] as $server) {
            if (SeoIndex::isIndexable($server)) {
                $list[] = [
                    'loc' => self::HOST . $this->urls->generate('monitoring_server', ['slug' => $server['slug']]),
                    'lastmod' => (int) ($server['changedAt'] ?? $server['lastSeen']),
                    'fingerprint' => SeoIndex::fingerprint($server),
                ];
            }
        }
        $listed = count($this->index->servers(static fn () => true));
        $pages = max(1, (int) ceil($listed / MonitoringPages::PAGE_SIZE));
        for ($page = 2; $page <= $pages; $page++) {
            $list[] = ['loc' => self::HOST . $this->urls->generate('monitoring', ['page' => $page]), 'lastmod' => $monitoringAt, 'fingerprint' => 'page:' . $page . ':' . (string) $monitoringAt];
        }
        $list[] = $this->staticUrl('download_latest', 'templates/landing/download.html.twig');
        if ($this->index->retainedIndexable() !== []) {
            $changedAt = $this->index->collectionChangedAt('retained');
            $list[] = ['loc' => self::HOST . $this->urls->generate('monitoring_offline'), 'lastmod' => $changedAt, 'fingerprint' => 'retained:' . (string) $changedAt];
        }

        return $list;
    }

    /**
     * Языковые адреса той же страницы: русский, английский и вариант без выбора языка.
     *
     * @return array{ru: string, en: string, x-default: string}
     */
    public static function languageAlternates(string $loc): array
    {
        $separator = str_contains($loc, '?') ? '&' : '?';

        return [
            'ru' => $loc,
            'en' => $loc . $separator . 'lang=en',
            'x-default' => $loc,
        ];
    }

    /** @return array{loc: string, lastmod: int|null, fingerprint: string} */
    private function staticUrl(string $route, string $template, ?int $fallback = null): array
    {
        $path = $this->projectDir . '/' . $template;
        $mtime = is_file($path) ? filemtime($path) : false;
        $lastmod = $mtime !== false ? $mtime : $fallback;
        $loc = self::HOST . $this->urls->generate($route);

        return ['loc' => $loc, 'lastmod' => $lastmod, 'fingerprint' => $route . ':' . (string) $lastmod];
    }
}
