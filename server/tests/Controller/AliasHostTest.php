<?php

namespace App\Tests\Controller;

use App\Tests\DatabaseWebTestCase;

final class AliasHostTest extends DatabaseWebTestCase
{
    public function testPublicPagesRedirectToTheOfficialHostAndKeepTheLanguageQuery(): void
    {
        foreach (['/?lang=en', '/dayz-qe?lang=en', '/dzsa-launcher', '/krasnyy-launcher-dayz', '/dzsa-launcher-ne-rabotaet', '/support?lang=en', '/monitoring?page=2&lang=en'] as $url) {
            $this->client->request('GET', $url, server: ['HTTP_HOST' => 'dayz.sonetcord.ru']);
            self::assertResponseRedirects('https://prepiskadayz.ru' . $url, 301, $url);
        }
    }

    public function testLauncherApiAndDownloadStayOnTheAliasHost(): void
    {
        $this->client->request('GET', '/api/launcher/update?version=1.0.0', server: ['HTTP_HOST' => 'dayz.sonetcord.ru']);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-type', 'application/json');

        $this->client->request('GET', '/download', server: ['HTTP_HOST' => 'dayz.sonetcord.ru']);
        self::assertResponseStatusCodeSame(404);
    }
}
