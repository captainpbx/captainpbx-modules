<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\SystemWatch\Widget;

use CaptainPbx\CaptainCore\SystemWatch\WidgetProvider;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;

final class NotesWidget implements WidgetProvider
{
    public function __construct(
        private readonly CurrentTenant $current,
    ) {
    }

    public function id(): string
    {
        return 'notes';
    }

    public function title(): string
    {
        return 'Notepad';
    }

    public function workspaces(): array
    {
        return ['system', 'tenant'];
    }

    public function defaultLayout(): array
    {
        $tenant = $this->current->context()->isTenant();

        return $tenant
            ? ['order' => 30, 'w' => 12, 'h' => 4]
            : ['order' => 60, 'w' => 12, 'h' => 4];
    }

    public function data(): array
    {
        $tenant = $this->current->context()->isTenant();

        return [
            'managed' => true,
            'scoped' => true,
            'workspace' => $tenant ? 'tenant' : 'system',
            'hint' => $tenant
                ? 'Personal notes are only visible to you. Public notes are visible to everyone who can open Watch here.'
                : 'Platform notepad for system administrators.',
        ];
    }
}
