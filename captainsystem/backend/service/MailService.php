<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainSystem\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Mail\MailRoute;
use CaptainPbx\CaptainCore\Mail\MailSettingsStore;
use CaptainPbx\CaptainCore\Mail\MailTestMessage;
use CaptainPbx\CaptainCore\Ops\SystemAgent;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class MailService
{
    public function __construct(
        private readonly MailSettingsStore $store,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly RecordsFactory $factory,
        private readonly SystemAgent $agent,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function get(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainsystem.read');

        return $this->store->publicConfig();
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function save(array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainsystem.write');
        $saved = $this->store->save($payload);
        $saved['relay_apply'] = $this->applyRelay($this->store->resolve());

        return $saved;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok: bool, to: string, message: string}
     */
    public function sendTest(array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainsystem.write');
        $to = trim((string) ($payload['to'] ?? ''));
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new ValidationException(['to' => ['invalid']]);
        }

        $cfg = $this->store->resolve();
        if (!$cfg['enabled']) {
            throw new ConflictException('Enable SMTP before sending a test email');
        }
        if ($cfg['from_address'] === '') {
            throw new ConflictException('Set a From address before sending a test email');
        }
        if (MailRoute::requiresProviderRelay($cfg, $to)) {
            throw new ConflictException(MailRoute::INTERNET_NEEDS_RELAY);
        }

        $product = 'CaptainPBX';
        try {
            $row = $this->factory->system('settings_platform')->all()[0] ?? null;
            if (is_string($row['product_name'] ?? null) && $row['product_name'] !== '') {
                $product = (string) $row['product_name'];
            }
        } catch (\Throwable) {
            // keep default product name
        }

        $when = gmdate('Y-m-d H:i:s') . ' UTC';
        try {
            $this->store->createMailer()->send(
                $to,
                MailTestMessage::SUBJECT,
                MailTestMessage::textBody($product, $when),
                MailTestMessage::htmlBody($product, $when),
            );
        } catch (\Throwable $e) {
            throw new ConflictException('Test email failed: ' . $e->getMessage());
        }

        $host = strtolower(trim($cfg['host']));
        $localMta = MailRoute::isLocalMta($host);
        $message = 'Test email handed to ' . $cfg['host'] . ':' . $cfg['port'] . ' for ' . $to;
        if ($localMta) {
            $message .= '. Delivered through the local mailer on this appliance.';
        } else {
            $message .= '. Check the inbox (and spam). If nothing arrives, confirm relay credentials and that From is allowed by the provider.';
        }

        return [
            'ok' => true,
            'to' => $to,
            'message' => $message,
            'via' => $cfg['host'] . ':' . $cfg['port'],
            'local_mta' => $localMta,
        ];
    }

    /**
     * @param array{enabled: bool, host: string, port: int, encryption: string, from_address: string, username: string, password: string} $cfg
     * @return array{queued: bool, applied: bool, message: string}
     */
    private function applyRelay(array $cfg): array
    {
        if ($this->environment === 'test') {
            return [
                'queued' => false,
                'applied' => false,
                'message' => 'Test environment does not change the local mailer.',
            ];
        }
        $result = $this->agent->call('mail.relay', [
            'enabled' => $cfg['enabled'] ? '1' : '0',
            'host' => $cfg['host'],
            'port' => (string) $cfg['port'],
            'encryption' => $cfg['encryption'],
            'username' => $cfg['username'],
            'password' => $cfg['password'],
            'from_address' => $cfg['from_address'],
        ]);

        return [
            'queued' => false,
            'applied' => $result->ok,
            'message' => $result->ok
                ? $result->message
                : (string) ($result->error ?? 'Local mailer relay apply failed'),
        ];
    }
}
