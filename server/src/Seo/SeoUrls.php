<?php

namespace App\Seo;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** Адреса страниц, открытых для индексации: для sitemap.xml и отправки в IndexNow. */
final class SeoUrls
{
    public const HOST = 'https://prepiskadayz.ru';

    public function __construct(
        private readonly SeoIndex $index,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    /** @return list<array{loc: string, lastmod: int|null}> */
    public function all(): array
    {
        $updatedAt = $this->index->read()['updatedAt'] ?: null;
        $list = [
            ['loc' => self::HOST . $this->urls->generate('landing'), 'lastmod' => null],
            ['loc' => self::HOST . $this->urls->generate('monitoring'), 'lastmod' => $updatedAt],
            ['loc' => self::HOST . $this->urls->generate('guide_qe'), 'lastmod' => null],
            ['loc' => self::HOST . $this->urls->generate('guide_dzsa'), 'lastmod' => null],
            ['loc' => self::HOST . $this->urls->generate('guide_red_launcher'), 'lastmod' => null],
            ['loc' => self::HOST . $this->urls->generate('guide_dzsa_launcher'), 'lastmod' => null],
        ];
        foreach (array_keys(MonitoringPages::modes()) as $mode) {
            $list[] = ['loc' => self::HOST . $this->urls->generate('monitoring_mode', ['mode' => $mode]), 'lastmod' => $updatedAt];
        }
        foreach ($this->index->maps() as $map) {
            if ($map['servers'] >= MonitoringPages::MAP_MIN_SERVERS) {
                $list[] = ['loc' => self::HOST . $this->urls->generate('monitoring_map', ['map' => $map['slug']]), 'lastmod' => $updatedAt];
            }
        }
        foreach ($this->index->read()['servers'] as $server) {
            if (SeoIndex::isIndexable($server)) {
                $list[] = ['loc' => self::HOST . $this->urls->generate('monitoring_server', ['slug' => $server['slug']]), 'lastmod' => $updatedAt];
            }
        }
        $listed = count($this->index->servers(static fn () => true));
        $pages = max(1, (int) ceil($listed / MonitoringPages::PAGE_SIZE));
        for ($page = 2; $page <= $pages; $page++) {
            $list[] = ['loc' => self::HOST . $this->urls->generate('monitoring', ['page' => $page]), 'lastmod' => $updatedAt];
        }
        $list[] = ['loc' => self::HOST . $this->urls->generate('download_latest'), 'lastmod' => null];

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
}
