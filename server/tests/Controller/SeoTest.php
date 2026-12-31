<?php

namespace App\Tests\Controller;

use App\Entity\LauncherRelease;
use App\Tests\DatabaseWebTestCase;

final class SeoTest extends DatabaseWebTestCase
{
    public function testHomepageHasCanonicalMetadataAndHonestApplicationData(): void
    {
        $crawler = $this->client->request('GET', '/?utm_source=test');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('title', 'DayZ Launcher — дейз лаунчер PREPISKA');
        self::assertSelectorExists('link[rel="canonical"][href="https://prepiskadayz.ru/"]');
        self::assertSelectorExists('meta[property="og:url"][content="https://prepiskadayz.ru/"]');
        $schema = json_decode($crawler->filter('script[type="application/ld+json"]')->text(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('WebSite', $schema['@graph'][0]['@type']);
        $app = $schema['@graph'][1];
        self::assertSame('SoftwareApplication', $app['@type']);
        self::assertSame('PREPISKA DayZ Launcher', $app['name']);
        self::assertArrayNotHasKey('aggregateRating', $app);
        self::assertArrayNotHasKey('downloadUrl', $app);
        self::assertArrayNotHasKey('softwareVersion', $app);
        self::assertContains('DayZ Launcher', $app['alternateName']);
        self::assertContains('дейз лаунчер', $app['alternateName']);
        $faq = $schema['@graph'][2];
        self::assertSame('FAQPage', $faq['@type']);
        self::assertSame($crawler->filter('#faq summary')->count(), count($faq['mainEntity']));
        self::assertSame('Что такое DayZ Launcher PREPISKA (дейз лаунчер)?', $faq['mainEntity'][0]['name']);
        self::assertSame('Где скачать DayZ Launcher PREPISKA?', $faq['mainEntity'][1]['name']);
        self::assertStringContainsString('https://prepiskadayz.ru/download', $faq['mainEntity'][1]['acceptedAnswer']['text']);
        foreach ($faq['mainEntity'] as $i => $question) {
            self::assertSame($crawler->filter('#faq summary')->eq($i)->text(), $question['name']);
            self::assertSame($crawler->filter('#faq details p')->eq($i)->text(), $question['acceptedAnswer']['text']);
        }
        self::assertSelectorExists('meta[property="og:locale"][content="ru_RU"]');
        self::assertSelectorExists('meta[property="og:locale:alternate"][content="en_US"]');
        self::assertSelectorExists('link[rel="alternate"][hreflang="ru"][href="https://prepiskadayz.ru/"]');
        self::assertSelectorExists('link[rel="alternate"][hreflang="en"][href="https://prepiskadayz.ru/?lang=en"]');
        self::assertSelectorExists('link[rel="alternate"][hreflang="x-default"][href="https://prepiskadayz.ru/"]');
    }

    public function testApplicationDataUsesTheActualPublishedRelease(): void
    {
        $release = new LauncherRelease();
        $release->setVersion('1.2.0');
        $release->attachFile('launcher.exe', 1024, str_repeat('a', 64));
        $this->persist($release);
        $crawler = $this->client->request('GET', '/');
        $schema = json_decode($crawler->filter('script[type="application/ld+json"]')->text(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('1.2.0', $schema['@graph'][1]['softwareVersion']);
        self::assertSame('https://prepiskadayz.ru/download/1.2.0', $schema['@graph'][1]['downloadUrl']);
        self::assertSame('0', $schema['@graph'][1]['offers']['price']);
    }

    public function testMonitoringHasItsOwnMetadataWithoutQueryDuplicates(): void
    {
        $crawler = $this->client->request('GET', '/monitoring?q=Namalsk&map=namalsk');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('link[rel="canonical"][href="https://prepiskadayz.ru/monitoring"]');
        self::assertStringContainsString('Все сервера DayZ', $crawler->filter('meta[name="description"]')->attr('content'));
        self::assertSame($crawler->filter('title')->text(), $crawler->filter('meta[property="og:title"]')->attr('content'));
        $schema = json_decode($crawler->filter('script[type="application/ld+json"]')->text(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('CollectionPage', $schema['@graph'][1]['@type']);
        self::assertSame('https://prepiskadayz.ru/monitoring', $schema['@graph'][1]['url']);
    }

    public function testQeGuideIsIndexableWithFaqMarkup(): void
    {
        $crawler = $this->client->request('GET', '/dayz-qe');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'DayZ QE: бег в наклоне');
        self::assertSelectorExists('link[rel="canonical"][href="https://prepiskadayz.ru/dayz-qe"]');
        self::assertSelectorExists('meta[name="robots"][content^="index"]');
        $schema = json_decode($crawler->filter('script[type="application/ld+json"]')->text(), true, flags: JSON_THROW_ON_ERROR);
        $faq = $schema['@graph'][1];
        self::assertSame('FAQPage', $faq['@type']);
        self::assertCount($crawler->filter('.guide-faq details')->count(), $faq['mainEntity']);
        self::assertSame($crawler->filter('.guide-faq summary')->first()->text(), $faq['mainEntity'][0]['name']);

        $this->client->request('GET', '/');
        self::assertSelectorExists('a[href="/dayz-qe"]');
        $this->client->request('GET', '/sitemap.xml');
        self::assertStringContainsString('<loc>https://prepiskadayz.ru/dayz-qe</loc>', $this->client->getResponse()->getContent());
    }

    public function testDzsaGuideIsLinkedAndInSitemap(): void
    {
        $crawler = $this->client->request('GET', '/dzsa-launcher-ne-rabotaet');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Не работает красный лаунчер DayZ');
        self::assertSelectorTextContains('h2', 'DZSA Launcher не работает');
        self::assertStringContainsString('Steam', $crawler->filter('.steps')->first()->text());
        self::assertStringContainsString('красный лаунчер', $crawler->filter('meta[name="description"]')->attr('content'));
        self::assertSelectorExists('link[rel="canonical"][href="https://prepiskadayz.ru/dzsa-launcher-ne-rabotaet"]');
        $this->client->request('GET', '/');
        self::assertSelectorTextContains('title', 'дейз лаунчер');
        self::assertSelectorTextContains('#download .download-intro', 'дейз лаунчер (DayZ Launcher)');
        self::assertSelectorExists('a[href="/dzsa-launcher-ne-rabotaet"]');
        $this->client->request('GET', '/sitemap.xml');
        self::assertStringContainsString('<loc>https://prepiskadayz.ru/dzsa-launcher-ne-rabotaet</loc>', $this->client->getResponse()->getContent());
    }

    /**
     * Каждый поисковый запрос — у своей страницы, и запрос стоит в её title и H1. По «красный лаунчер»
     * страница не попадала в выдачу, пока в H1 был только слоган «Работает в России. Без VPN.».
     */
    public function testEachTargetQueryHasItsOwnPageWithTheQueryInTitleAndHeading(): void
    {
        $pages = [
            '/' => ['дейз лаунчер', 'DayZ Launcher'],
            '/krasnyy-launcher-dayz' => ['красн', 'лаунчер'],
            '/dzsa-launcher' => ['DZSA Launcher'],
            '/dzsa-launcher-ne-rabotaet' => ['DZSA', 'не работает'],
            '/monitoring' => ['Сервера DayZ'],
        ];
        foreach ($pages as $url => $words) {
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            $title = $crawler->filter('title')->text();
            $heading = $url === '/' ? $crawler->filter('.hero')->text() : $crawler->filter('h1')->text();
            foreach ($words as $word) {
                self::assertStringContainsStringIgnoringCase($word, $title, $url);
                self::assertStringContainsStringIgnoringCase($word, $heading, $url);
            }
            self::assertLessThanOrEqual(65, mb_strlen($title), $url);
            self::assertLessThanOrEqual(170, mb_strlen($crawler->filter('meta[name="description"]')->attr('content')), $url);
        }
    }

    public function testDzsaLauncherPageExplainsTheProgramAndLinksTheRelatedGuides(): void
    {
        $crawler = $this->client->request('GET', '/dzsa-launcher?utm_source=test');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'DZSA Launcher: что это и как скачать');
        self::assertSelectorExists('link[rel="canonical"][href="https://prepiskadayz.ru/dzsa-launcher"]');
        self::assertSelectorExists('meta[name="robots"][content^="index"]');
        self::assertSelectorExists('#download-dzsa a[href="https://dayzsalauncher.com/"]');
        self::assertSelectorExists('a[href="/dzsa-launcher-ne-rabotaet"]');
        self::assertSelectorExists('a[href="/krasnyy-launcher-dayz"]');
        $schema = json_decode($crawler->filter('script[type="application/ld+json"]')->text(), true, flags: JSON_THROW_ON_ERROR);
        $faq = $schema['@graph'][1];
        self::assertSame('FAQPage', $faq['@type']);
        self::assertCount($crawler->filter('.guide-faq details')->count(), $faq['mainEntity']);
        foreach ($faq['mainEntity'] as $i => $question) {
            self::assertSame($crawler->filter('.guide-faq summary')->eq($i)->text(), $question['name']);
            self::assertSame($crawler->filter('.guide-faq details p')->eq($i)->text(), $question['acceptedAnswer']['text']);
        }

        foreach (['/', '/krasnyy-launcher-dayz', '/dzsa-launcher-ne-rabotaet'] as $url) {
            $this->client->request('GET', $url);
            self::assertSelectorExists('a[href="/dzsa-launcher"]', $url);
        }
        $this->client->request('GET', '/sitemap.xml');
        self::assertStringContainsString('<loc>https://prepiskadayz.ru/dzsa-launcher</loc>', $this->client->getResponse()->getContent());
    }

    public function testDzsaGuideAnswersTheErrorMessagesPeopleSearchFor(): void
    {
        // По этим текстам ошибок приходят показы в Search Console («dzsa launcher dayz is already running»).
        $crawler = $this->client->request('GET', '/dzsa-launcher-ne-rabotaet');
        $errors = $crawler->filter('#dzsa-errors')->text();
        foreach (['DayZ is already running', 'Error killing DayZ process', 'Unable to connect to Steam'] as $error) {
            self::assertStringContainsString($error, $errors);
        }
        $crawler = $this->client->request('GET', '/dzsa-launcher-ne-rabotaet?lang=en');
        self::assertStringContainsString('DayZ is already running', $crawler->filter('#dzsa-errors')->text());
        self::assertStringContainsString('Task Manager', $crawler->filter('#dzsa-errors')->text());
    }

    public function testRobotsAndSitemapExposeOnlyPublicPages(): void
    {
        $this->client->request('GET', '/robots.txt');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-type', 'text/plain; charset=UTF-8');
        self::assertStringContainsString('Sitemap: https://prepiskadayz.ru/sitemap.xml', $this->client->getResponse()->getContent());
        self::assertStringContainsString('Disallow: /admin', $this->client->getResponse()->getContent());
        self::assertStringContainsString('Allow: /', $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('Disallow: /llms.txt', $this->client->getResponse()->getContent());
        $this->client->request('GET', '/sitemap.xml');
        self::assertResponseIsSuccessful();
        $xml = simplexml_load_string($this->client->getResponse()->getContent());
        self::assertNotFalse($xml);
        $xml->registerXPathNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $xml->registerXPathNamespace('xhtml', 'http://www.w3.org/1999/xhtml');
        $locations = array_map('strval', $xml->xpath('//s:loc'));
        self::assertSame(['https://prepiskadayz.ru/', 'https://prepiskadayz.ru/monitoring'], array_slice($locations, 0, 2));
        $homeAlternates = array_map('strval', $xml->xpath('//s:url[s:loc="https://prepiskadayz.ru/"]/xhtml:link/@href'));
        self::assertContains('https://prepiskadayz.ru/', $homeAlternates);
        self::assertContains('https://prepiskadayz.ru/?lang=en', $homeAlternates);
        self::assertNotContains('https://prepiskadayz.ru/?lang=ru', $homeAlternates);
        self::assertContains('https://prepiskadayz.ru/download', $locations);
        foreach ($locations as $location) {
            self::assertStringStartsWith('https://prepiskadayz.ru/', $location);
            self::assertStringNotContainsString('/admin', $location);
            self::assertStringNotContainsString('/api/', $location);
        }
        $this->client->request('GET', '/llms.txt');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-type', 'text/plain; charset=UTF-8');
        $llms = $this->client->getResponse()->getContent();
        self::assertStringContainsString('PREPISKA DayZ Launcher', $llms);
        self::assertStringContainsString('https://prepiskadayz.ru/', $llms);
        self::assertStringContainsString('https://prepiskadayz.ru/download', $llms);
        self::assertStringContainsString('https://prepiskadayz.ru/?lang=en', $llms);
        self::assertStringContainsString('дейз лаунчер', $llms);
        self::assertStringContainsString('not an official Bohemia Interactive product', $llms);
        self::assertMatchesRegularExpression('/Do not treat this file as a guarantee of search ranking/i', $llms);
    }

    public function testEnglishHomepageAnswersWhatTheLauncherIsAndWhereToDownloadIt(): void
    {
        $crawler = $this->client->request('GET', '/?lang=en');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#faq', 'What is the PREPISKA DayZ launcher?');
        self::assertSelectorTextContains('#faq', 'Where can I download the PREPISKA DayZ launcher?');
        self::assertSelectorTextContains('#faq', 'https://prepiskadayz.ru/download');
        $schema = json_decode($crawler->filter('script[type="application/ld+json"]')->text(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('FAQPage', $schema['@graph'][2]['@type']);
        self::assertSame('en', $schema['@graph'][2]['inLanguage']);
        foreach ($schema['@graph'][2]['mainEntity'] as $i => $question) {
            self::assertSame($crawler->filter('#faq summary')->eq($i)->text(), $question['name']);
            self::assertSame($crawler->filter('#faq details p')->eq($i)->text(), $question['acceptedAnswer']['text']);
        }
        self::assertSelectorExists('a[href="/dzsa-launcher-ne-rabotaet?lang=en"]');
        self::assertSelectorExists('link[rel="canonical"][href="https://prepiskadayz.ru/?lang=en"]');
        self::assertSelectorExists('html[lang="en"]');
    }

    public function testRedLauncherGuideSeparatesDzsaFromPrepiskaAndExposesItsCanonical(): void
    {
        $crawler = $this->client->request('GET', '/krasnyy-launcher-dayz?utm_source=test');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('title', 'Красный лаунчер DayZ (DZSA Launcher)');
        self::assertSelectorTextContains('h1', 'Альтернатива красному лаунчеру DayZ.');
        self::assertSelectorTextContains('h1', 'Без VPN.');
        self::assertSelectorTextContains('.versus-table tbody tr:first-child', 'Работает без VPN');
        self::assertSelectorTextContains('#launcher-comparison', 'Спонсорские размещения DZSA');
        self::assertSelectorTextContains('#launcher-comparison', 'Наши спонсоры сверху с пометкой «Реклама»');
        self::assertSelectorExists('link[rel="canonical"][href="https://prepiskadayz.ru/krasnyy-launcher-dayz"]');
        self::assertSelectorExists('meta[name="robots"][content^="index"]');
        self::assertSelectorTextContains('a[href="https://dayzsalauncher.com/"]', 'Сайт DZSA');
        self::assertSelectorTextContains('.versus-disclosure', 'независимый проект, не связан с DZSA');
        self::assertSelectorNotExists('a[href="/download"]');
        self::assertSelectorTextContains('[data-launcher-download]', 'Скоро будет доступен');

        $schema = json_decode($crawler->filter('script[type="application/ld+json"]')->text(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('BreadcrumbList', $schema['@graph'][0]['@type']);
        $faq = $schema['@graph'][1];
        self::assertSame('FAQPage', $faq['@type']);
        self::assertCount($crawler->filter('.versus-faq details')->count(), $faq['mainEntity']);
        foreach ($faq['mainEntity'] as $i => $question) {
            self::assertSame($crawler->filter('.versus-faq summary')->eq($i)->text(), $question['name']);
            self::assertSame($crawler->filter('.versus-faq details p')->eq($i)->text(), $question['acceptedAnswer']['text']);
        }

        $this->client->request('GET', '/');
        self::assertSelectorExists('#compare a[href="/krasnyy-launcher-dayz"]');
        $this->client->request('GET', '/dzsa-launcher-ne-rabotaet');
        self::assertSelectorExists('a[href="/krasnyy-launcher-dayz"]');
        $this->client->request('GET', '/sitemap.xml');
        self::assertStringContainsString('<loc>https://prepiskadayz.ru/krasnyy-launcher-dayz</loc>', $this->client->getResponse()->getContent());
    }

    public function testGuidesOfferThePublishedPrepiskaDownloadBeforeTheArticleSections(): void
    {
        $release = new LauncherRelease();
        $release->setVersion('1.2.0');
        $release->attachFile('launcher.exe', 3 * 1048576, str_repeat('a', 64));
        $this->persist($release);
        foreach (['/krasnyy-launcher-dayz', '/dzsa-launcher-ne-rabotaet'] as $url) {
            $crawler = $this->client->request('GET', $url);
            $offer = $url === '/krasnyy-launcher-dayz' ? '.versus-hero [data-launcher-download]' : '.guide-lead + .launcher-offer';
            self::assertSelectorExists($offer . ' a.button-primary[href="/download"]');
            self::assertSelectorTextContains($offer . ' a.button-primary', 'PREPISKA');
            self::assertSelectorTextContains($offer, '1.2.0');
            self::assertSelectorTextContains($offer, '3,0');
            self::assertStringContainsString('Steam', $crawler->filter($offer)->first()->text());
        }
    }
}
