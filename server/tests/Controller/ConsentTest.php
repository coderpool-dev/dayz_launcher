<?php

namespace App\Tests\Controller;

use App\Entity\TrafficEvent;
use App\Tests\DatabaseWebTestCase;
use App\Traffic\AnalyticsConsent;
use Symfony\Component\BrowserKit\Cookie;

final class ConsentTest extends DatabaseWebTestCase
{
    private const BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/150.0.0.0 Safari/537.36';

    public function testVisitWithoutConsentDoesNotSetVisitorCookiesOrStoreIp(): void
    {
        $this->client->getCookieJar()->expire(AnalyticsConsent::COOKIE);
        $this->client->request('GET', '/', server: ['HTTP_USER_AGENT' => self::BROWSER]);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#consent-banner');
        self::assertNull($this->client->getCookieJar()->get('pt_visitor'));
        self::assertCount(0, $this->em->getRepository(TrafficEvent::class)->findAll());
    }

    public function testConsentEndpointRemembersChoice(): void
    {
        $this->client->request('POST', '/api/analytics/consent', server: ['CONTENT_TYPE' => 'application/json'], content: '{"allow":true}');
        self::assertResponseIsSuccessful();
        self::assertSame('yes', $this->client->getCookieJar()->get(AnalyticsConsent::COOKIE)?->getValue());
    }
}
