<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainConnect\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Presence\PortalSignal;

/**
 * Screen pop: when an extension rings, its users' open portal tabs show a card with a link to the
 * caller in the organization's own system (the address is set on the Settings tab).
 */
final class ScreenPop
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly PortalSignal $signals,
        private readonly ConnectSettings $settings,
    ) {
    }

    public function url(TenantContext $ctx): string
    {
        return $this->settings->get($ctx)['screen_pop_url'];
    }

    /** "{from}" and "{call_id}" in the address are replaced; values are URL-encoded. */
    public static function fill(string $template, string $from, string $callId, string $extension): string
    {
        return strtr($template, [
            '{from}' => rawurlencode($from),
            '{call_id}' => rawurlencode($callId),
            '{extension}' => rawurlencode($extension),
        ]);
    }

    public function ringing(TenantContext $ctx, string $extension, string $from, string $callId): void
    {
        $template = $this->url($ctx);
        if ($template === '' || $extension === '') {
            return;
        }
        $ext = $this->factory->tenant('extensions_extensions', $ctx)->where(['number' => $extension])[0] ?? null;
        if ($ext === null) {
            return;
        }
        $users = [];
        foreach ($this->factory->tenant('users_user_extensions', $ctx)->where(['extension_id' => (string) $ext['id']]) as $l) {
            $users[] = (string) $l['user_id'];
        }
        $this->signals->toUsers((string) $ctx->tenantId(), $users, 'captainconnect.screen_pop', [
            'from' => $from,
            'call_id' => $callId,
            'extension' => $extension,
            'url' => self::fill($template, $from, $callId, $extension),
        ]);
    }
}
