<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Http;

use CaptainPbx\Modules\Voicemail\Service\EmailSendService;
use CaptainPbx\Modules\Voicemail\Service\GreetingService;
use CaptainPbx\Modules\Voicemail\Service\MailboxService;
use CaptainPbx\Modules\Voicemail\Service\MessageService;
use CaptainPbx\Modules\Voicemail\Service\TemplateRenderer;
use CaptainPbx\Modules\Voicemail\Service\TemplateService;
use CaptainPbx\Modules\Voicemail\Service\VoicemailIngestService;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

final class VoicemailController
{
    public function __construct(
        private readonly MailboxService $mailboxes,
        private readonly MessageService $messages,
        private readonly TemplateService $templates,
        private readonly VoicemailIngestService $ingest,
        private readonly EmailSendService $email,
        private readonly GreetingService $greetings,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/voicemail/mailboxes', name: 'captain_vm_mailboxes_list', methods: ['GET'])]
    public function listMailboxes(): JsonResponse
    {
        return new JsonResponse(['mailboxes' => $this->mailboxes->list()]);
    }

    #[Route('/api/v1/voicemail/mailboxes', name: 'captain_vm_mailboxes_enable', methods: ['POST'])]
    public function enableMailbox(Request $request): JsonResponse
    {
        return new JsonResponse([
            'mailbox' => $this->mailboxes->enable($request->toArray()),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/voicemail/mailboxes/{id}', name: 'captain_vm_mailboxes_get', methods: ['GET'])]
    public function getMailbox(string $id): JsonResponse
    {
        return new JsonResponse(['mailbox' => $this->mailboxes->get($id)]);
    }

    #[Route('/api/v1/voicemail/mailboxes/{id}', name: 'captain_vm_mailboxes_update', methods: ['PATCH'])]
    public function updateMailbox(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'mailbox' => $this->mailboxes->update($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/voicemail/mailboxes/{id}/disable', name: 'captain_vm_mailboxes_disable', methods: ['POST'])]
    public function disableMailbox(string $id): JsonResponse
    {
        return new JsonResponse([
            'mailbox' => $this->mailboxes->disable($id),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/voicemail/settings', name: 'captain_vm_settings_get', methods: ['GET'])]
    public function getSettings(): JsonResponse
    {
        return new JsonResponse(['settings' => $this->mailboxes->tenantSettings()]);
    }

    #[Route('/api/v1/voicemail/settings', name: 'captain_vm_settings_update', methods: ['PUT'])]
    public function updateSettings(Request $request): JsonResponse
    {
        return new JsonResponse([
            'settings' => $this->mailboxes->updateTenantSettings($request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/voicemail/report', name: 'captain_vm_report', methods: ['GET'], priority: 20)]
    public function report(Request $request): JsonResponse
    {
        return new JsonResponse($this->messages->report($request->query->all()));
    }

    #[Route('/api/v1/voicemail/summary', name: 'captain_vm_summary', methods: ['GET'], priority: 20)]
    public function summary(Request $request): JsonResponse
    {
        return new JsonResponse($this->messages->summary($request->query->all()));
    }

    #[Route('/api/v1/voicemail/export', name: 'captain_vm_export', methods: ['GET'], priority: 20)]
    public function export(Request $request): Response
    {
        $file = $this->messages->export($request->query->all());
        $response = new Response($file['body']);
        $response->headers->set('Content-Type', $file['content_type']);
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $file['filename'] . '"');

        return $response;
    }

    #[Route('/api/v1/voicemail/messages', name: 'captain_vm_messages_list', methods: ['GET'])]
    public function listMessages(Request $request): JsonResponse
    {
        return new JsonResponse($this->messages->page($request->query->all()));
    }

    #[Route('/api/v1/voicemail/messages/ingest', name: 'captain_vm_messages_ingest', methods: ['POST'])]
    public function ingest(Request $request): JsonResponse
    {
        return new JsonResponse([
            'message' => $this->ingest->ingest($request->toArray()),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/voicemail/messages/{id}', name: 'captain_vm_messages_get', methods: ['GET'])]
    public function getMessage(string $id): JsonResponse
    {
        return new JsonResponse(['message' => $this->messages->get($id)]);
    }

    #[Route('/api/v1/voicemail/messages/{id}/audio', name: 'captain_vm_messages_audio', methods: ['GET'])]
    public function audio(string $id): BinaryFileResponse
    {
        $audio = $this->messages->audio($id);
        $response = new BinaryFileResponse($audio['path']);
        $response->headers->set('Content-Type', $audio['mime']);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, $audio['filename']);

        return $response;
    }

    #[Route('/api/v1/voicemail/messages/read', name: 'captain_vm_messages_bulk_read', methods: ['POST'], priority: 20)]
    public function markReadMany(Request $request): JsonResponse
    {
        $n = $this->messages->markReadMany($this->idsFrom($request));

        return new JsonResponse(['ok' => true, 'updated' => $n, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/voicemail/messages/unread', name: 'captain_vm_messages_bulk_unread', methods: ['POST'], priority: 20)]
    public function markUnreadMany(Request $request): JsonResponse
    {
        $n = $this->messages->markUnreadMany($this->idsFrom($request));

        return new JsonResponse(['ok' => true, 'updated' => $n, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/voicemail/messages/move', name: 'captain_vm_messages_bulk_move', methods: ['POST'], priority: 20)]
    public function moveMany(Request $request): JsonResponse
    {
        $body = $request->toArray();
        $folder = (string) ($body['folder'] ?? '');
        $n = $this->messages->moveMany($this->idsFrom($request), $folder);

        return new JsonResponse(['ok' => true, 'updated' => $n, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/voicemail/messages/{id}/read', name: 'captain_vm_messages_read', methods: ['POST'])]
    public function markRead(string $id): JsonResponse
    {
        return new JsonResponse([
            'message' => $this->messages->markRead($id),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/voicemail/messages/{id}/unread', name: 'captain_vm_messages_unread', methods: ['POST'])]
    public function markUnread(string $id): JsonResponse
    {
        return new JsonResponse([
            'message' => $this->messages->markUnread($id),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/voicemail/messages/{id}/archive', name: 'captain_vm_messages_archive', methods: ['POST'])]
    public function archive(string $id): JsonResponse
    {
        return new JsonResponse([
            'message' => $this->messages->archive($id),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/voicemail/messages/{id}/unarchive', name: 'captain_vm_messages_unarchive', methods: ['POST'])]
    public function unarchive(string $id): JsonResponse
    {
        return new JsonResponse([
            'message' => $this->messages->unarchive($id),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/voicemail/messages/{id}/move', name: 'captain_vm_messages_move', methods: ['POST'])]
    public function move(string $id, Request $request): JsonResponse
    {
        $folder = (string) ($request->toArray()['folder'] ?? '');

        return new JsonResponse([
            'message' => $this->messages->move($id, $folder),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/voicemail/messages', name: 'captain_vm_messages_bulk_delete', methods: ['DELETE'], priority: 20)]
    public function deleteMessages(Request $request): JsonResponse
    {
        $n = $this->messages->deleteMany($this->idsFrom($request));

        return new JsonResponse(['ok' => true, 'deleted' => $n, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/voicemail/messages/{id}', name: 'captain_vm_messages_delete', methods: ['DELETE'])]
    public function deleteMessage(string $id): JsonResponse
    {
        $this->messages->delete($id);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/voicemail/messages/{id}/email-retry', name: 'captain_vm_messages_email_retry', methods: ['POST'])]
    public function emailRetry(string $id): JsonResponse
    {
        $this->email->retryForCurrentTenant($id);

        return new JsonResponse([
            'message' => $this->messages->get($id),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/voicemail/templates', name: 'captain_vm_email_get', methods: ['GET'])]
    public function getEmail(): JsonResponse
    {
        return new JsonResponse([
            'email' => $this->templates->current(),
            'variables' => TemplateRenderer::catalog(),
        ]);
    }

    #[Route('/api/v1/voicemail/templates', name: 'captain_vm_email_save', methods: ['PUT'])]
    public function saveEmail(Request $request): JsonResponse
    {
        return new JsonResponse([
            'email' => $this->templates->save($request->toArray()),
            'variables' => TemplateRenderer::catalog(),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/voicemail/templates/preview', name: 'captain_vm_email_preview', methods: ['POST'])]
    public function previewEmail(Request $request): JsonResponse
    {
        return new JsonResponse([
            'preview' => $this->templates->preview($request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/voicemail/usage', name: 'captain_vm_usage', methods: ['GET'])]
    public function usage(): JsonResponse
    {
        return new JsonResponse($this->messages->usage());
    }

    #[Route('/api/v1/voicemail/mailbox/greetings', name: 'captain_vm_own_greetings', methods: ['GET'], priority: 30)]
    public function ownGreetings(): JsonResponse
    {
        return new JsonResponse($this->greetings->listOwn());
    }

    #[Route('/api/v1/voicemail/mailbox/greetings', name: 'captain_vm_own_greetings_refresh', methods: ['POST'], priority: 30)]
    public function refreshOwnGreetings(): JsonResponse
    {
        return new JsonResponse($this->greetings->listOwn(true) + ['csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/voicemail/mailbox/greetings/{slot}/audio', name: 'captain_vm_own_greeting_audio', methods: ['GET'], priority: 35)]
    public function ownGreetingAudio(string $slot): BinaryFileResponse
    {
        return $this->greetingFile($this->greetings->streamOwn($slot));
    }

    #[Route('/api/v1/voicemail/mailbox/greetings/{slot}', name: 'captain_vm_own_greeting_upload', methods: ['POST'], priority: 30)]
    public function uploadOwnGreeting(string $slot, Request $request): JsonResponse
    {
        return new JsonResponse($this->greetings->uploadOwn(
            $slot,
            $request->files->get('file'),
            $request->request->get('source'),
        ) + [
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/voicemail/mailbox/greetings/{slot}', name: 'captain_vm_own_greeting_delete', methods: ['DELETE'], priority: 30)]
    public function deleteOwnGreeting(string $slot): JsonResponse
    {
        return new JsonResponse($this->greetings->deleteOwn($slot) + ['csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/voicemail/mailboxes/{id}/greetings', name: 'captain_vm_mailbox_greetings', methods: ['GET'], priority: 25)]
    public function mailboxGreetings(string $id): JsonResponse
    {
        return new JsonResponse($this->greetings->listForMailbox($id));
    }

    #[Route('/api/v1/voicemail/mailboxes/{id}/greetings', name: 'captain_vm_mailbox_greetings_refresh', methods: ['POST'], priority: 25)]
    public function refreshMailboxGreetings(string $id): JsonResponse
    {
        return new JsonResponse($this->greetings->listForMailbox($id, true) + ['csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/voicemail/mailboxes/{id}/greetings/{slot}/audio', name: 'captain_vm_mailbox_greeting_audio', methods: ['GET'], priority: 30)]
    public function mailboxGreetingAudio(string $id, string $slot): BinaryFileResponse
    {
        return $this->greetingFile($this->greetings->streamForMailbox($id, $slot));
    }

    #[Route('/api/v1/voicemail/mailboxes/{id}/greetings/{slot}', name: 'captain_vm_mailbox_greeting_upload', methods: ['POST'], priority: 25)]
    public function uploadMailboxGreeting(string $id, string $slot, Request $request): JsonResponse
    {
        return new JsonResponse($this->greetings->uploadForMailbox(
            $id,
            $slot,
            $request->files->get('file'),
            $request->request->get('source'),
        ) + [
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/voicemail/mailboxes/{id}/greetings/{slot}', name: 'captain_vm_mailbox_greeting_delete', methods: ['DELETE'], priority: 25)]
    public function deleteMailboxGreeting(string $id, string $slot): JsonResponse
    {
        return new JsonResponse($this->greetings->deleteForMailbox($id, $slot) + ['csrf' => $this->csrf->token()]);
    }

    /**
     * @param array{path: string, filename: string, mime: string} $audio
     */
    private function greetingFile(array $audio): BinaryFileResponse
    {
        $response = new BinaryFileResponse($audio['path']);
        $response->headers->set('Content-Type', $audio['mime']);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, $audio['filename']);

        return $response;
    }

    /**
     * @return list<mixed>
     */
    private function idsFrom(Request $request): array
    {
        $body = $request->toArray();
        $ids = $body['ids'] ?? [];
        if (!is_array($ids) || $ids === []) {
            $one = (string) ($body['id'] ?? '');
            $ids = $one !== '' ? [$one] : [];
        }

        return $ids;
    }
}
