<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Sounds\Http;

use CaptainPbx\Modules\Sounds\Service\PromptService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

final class PhoneAnnouncementsController
{
    public function __construct(
        private readonly PromptService $service,
    ) {
    }

    #[Route('/api/v1/portal/phone/announcements', methods: ['GET'], priority: 20)]
    public function list(): JsonResponse
    {
        return new JsonResponse(['items' => $this->service->portalAnnouncements()]);
    }

    #[Route('/api/v1/portal/phone/announcements/{id}/audio', methods: ['GET'], priority: 25)]
    public function audio(string $id): BinaryFileResponse
    {
        $file = $this->service->portalAnnouncementAudio($id);
        $response = new BinaryFileResponse($file['path']);
        $response->headers->set('Content-Type', $file['mime']);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, $file['filename']);

        return $response;
    }
}
