<?php

namespace App\Controller;

use App\Release\ReleaseRepository;
use App\Release\ReleaseStorage;
use App\Traffic\TrafficRecorder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Скачивание установщиков лаунчера.
 */
#[AsController]
final class DownloadController extends AbstractController
{
    public function __construct(
        private readonly ReleaseRepository $releases,
        private readonly ReleaseStorage $storage,
        private readonly UrlGeneratorInterface $urls,
        private readonly TrafficRecorder $traffic,
    ) {
    }

    /**
     * Документированный адрес скачивания. Браузер получает HTML со сведениями об установке.
     * Клиенты без text/html по-прежнему получают редирект на файл установщика.
     */
    #[Route('/download', name: 'download_latest', methods: ['GET'])]
    public function latest(Request $request): Response
    {
        $latest = $this->releases->latestPublished() ?? throw new NotFoundHttpException('Нет опубликованных версий.');
        $fileUrl = $this->urls->generate('download_release', ['version' => $latest->getVersion()]);

        if (!str_contains((string) $request->headers->get('Accept', ''), 'text/html')) {
            return new RedirectResponse($fileUrl, headers: ['Vary' => 'Accept']);
        }

        $response = $this->render('landing/download.html.twig', [
            'release' => $latest,
            'selectedServer' => preg_match('/^[0-9a-f.:]{3,45}-[0-9]{1,5}$/', (string) $request->query->get('server')) ? (string) $request->query->get('server') : null,
            'linkToken' => preg_match('/^[A-Za-z0-9_-]{16,64}$/', (string) $request->query->get('link')) ? (string) $request->query->get('link') : null,
        ]);
        $response->setPublic();
        $response->setVary('Accept', false);
        $response->setMaxAge(60);

        return $response;
    }

    #[Route('/download/{version}', name: 'download_release', requirements: ['version' => '\d+\.\d+\.\d+'], methods: ['GET'])]
    public function release(string $version, Request $request): Response
    {
        $release = $this->releases->findPublishedByVersion($version);
        if ($release === null || !$release->hasFile() || !is_file($path = $this->storage->path($release->getFileName()))) {
            throw new NotFoundHttpException('Версия не найдена.');
        }

        $this->traffic->recordDownload($request);

        $response = new BinaryFileResponse($path);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $release->getFileName());
        $response->headers->set('X-Content-SHA256', $release->getSha256());

        return $response;
    }
}
