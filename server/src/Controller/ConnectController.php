<?php

namespace App\Controller;

use App\Release\ReleaseRepository;
use App\Seo\SeoIndex;
use App\Traffic\AnalyticsConsent;
use App\Traffic\BrowserTraffic;
use App\Traffic\LauncherLinkStore;
use App\Traffic\TrafficRecorder;
use App\Traffic\TrafficSource;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/** Подключение к серверу: сохранить выбор и открыть лаунчер или установку. */
final class ConnectController extends AbstractController
{
    public function __construct(
        private readonly SeoIndex $index,
        private readonly ReleaseRepository $releases,
        private readonly AnalyticsConsent $consent,
        private readonly LauncherLinkStore $links,
        private readonly BrowserTraffic $browser,
    ) {
    }

    #[Route('/connect/{slug}', name: 'connect_server', requirements: ['slug' => '[0-9a-f.:]{3,45}-[0-9]{1,5}'], methods: ['GET'])]
    public function server(string $slug, Request $request): Response
    {
        $server = $this->index->server($slug) ?? throw new NotFoundHttpException('Сервер не найден');
        $token = null;
        if ($this->consent->allowed($request)) {
            $visit = $this->browser->currentVisit($request);
            $token = $this->links->issue(
                $visit['visitor_id'] ?? $this->browser->visitorId($request),
                $visit['source'] ?? TrafficSource::UNKNOWN,
                $visit['landing_path'] ?? $request->getPathInfo(),
                $slug,
            );
        }

        $response = $this->render('landing/connect.html.twig', [
            'release' => $this->releases->latestPublished(),
            'server' => $server,
            'token' => $token,
            'consent' => $this->consent->allowed($request),
        ]);
        $response->headers->set('X-Robots-Tag', 'noindex, follow');
        $response->setPrivate();

        return $response;
    }
}
