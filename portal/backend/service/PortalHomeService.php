<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Portal\Service;

use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\FeatureCode\FeatureCodeRegistry;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\CaptainCore\Telephony\ExtensionSelfService;
use CaptainPbx\CaptainCore\Telephony\RecentCallList;
use CaptainPbx\CaptainCore\Queue\QueueMembership;
use CaptainPbx\CaptainCore\Telephony\SoftphoneBootstrap;
use CaptainPbx\CaptainCore\Telephony\VoicemailSelfService;

final class PortalHomeService
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly CurrentTenant $current,
        private readonly TenantLookup $tenants,
        private readonly ExtensionSelfService $features,
        private readonly VoicemailSelfService $voicemail,
        private readonly RecentCallList $calls,
        private readonly ApplyState $applyState,
        private readonly SoftphoneBootstrap $phone,
        private readonly FeatureCodeRegistry $codes,
        private readonly ?QueueMembership $membership = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function home(): array
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, 'portal.read');
        $ctx = $this->current->requireTenant();
        $tenantId = $ctx->tenantId();
        $unread = 0;
        $vm = [];
        if ($this->authorizer->can($identity, 'voicemail.messages.read')) {
            $unread = $this->voicemail->unreadCount($identity->id);
            $vm = $this->voicemail->recent($identity->id, 8);
        }
        $recent = [];
        if ($this->authorizer->can($identity, 'cdr.read')) {
            $recent = $this->calls->recent(8);
        }
        $queueDesk = 'none';
        if ($this->membership !== null) {
            try {
                $extId = $this->membership->extensionIdForUser($ctx, $identity->id);
                if ($extId !== null && method_exists($this->membership, 'desksForExtension')) {
                    foreach ($this->membership->desksForExtension($ctx, $extId) as $row) {
                        if ($row['desk'] === 'supervisor' || $row['desk'] === 'both') {
                            $queueDesk = 'supervisor';
                            break;
                        }
                        $queueDesk = 'agent';
                    }
                } elseif ($extId !== null) {
                    $queueDesk = 'agent';
                }
            } catch (\Throwable) {
                $queueDesk = 'none';
            }
        }

        return [
            'user' => $identity->toArray(),
            'tenant' => [
                'id' => $tenantId,
                'name' => $this->tenants->name($tenantId),
                'slug' => $this->tenants->slug($tenantId),
                'sip_domain' => $this->tenants->sipDomain($tenantId),
            ],
            'extension' => $this->features->snapshot($identity->id),
            'unread_voicemail' => $unread,
            'voicemail' => $vm,
            'calls' => $recent,
            'apply_pending' => $this->applyState->pending(),
            'queue_desk' => $queueDesk,
            'phone_load' => $this->phone->clientLoad(),
            'echo_code' => $this->echoCode($ctx),
        ];
    }

    /** What the browser phone dials for Test audio. Empty when the administrator turned the code off. */
    private function echoCode(TenantContext $ctx): string
    {
        foreach ($this->codes->resolve($ctx) as $code) {
            if ($code->id === 'call.echo_test') {
                return $code->enabled ? $code->pattern : '';
            }
        }

        return '';
    }
}
