<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Service;

use CaptainPbx\CaptainCore\Telephony\VoicemailSelfService;

final class VoicemailSelfInbox implements VoicemailSelfService
{
    public function __construct(
        private readonly MessageService $messages,
    ) {
    }

    public function unreadCount(string $userId): int
    {
        if ($userId === '') {
            return 0;
        }

        return (int) ($this->messages->folderCounts(null, true)['inbox'] ?? 0);
    }

    public function recent(string $userId, int $limit = 5): array
    {
        if ($userId === '') {
            return [];
        }
        $limit = max(1, min(20, $limit));

        return array_slice($this->messages->page([
            'folder' => 'inbox',
            'page' => 1,
            'per_page' => $limit,
            'sort' => 'when',
            'dir' => 'desc',
        ])['messages'] ?? [], 0, $limit);
    }
}
