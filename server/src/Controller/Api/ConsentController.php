<?php

namespace App\Controller\Api;

use App\Traffic\AnalyticsConsent;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class ConsentController
{
    #[Route('/api/analytics/consent', name: 'api_analytics_consent', methods: ['POST'])]
    public function save(Request $request, AnalyticsConsent $consent): JsonResponse
    {
        $payload = json_decode($request->getContent(), true);
        $allowed = is_array($payload) && ($payload['allow'] ?? false) === true;
        $response = new JsonResponse(['ok' => true, 'allowed' => $allowed], headers: ['Cache-Control' => 'private, no-store']);
        $consent->remember($request, $response, $allowed);

        return $response;
    }
}
