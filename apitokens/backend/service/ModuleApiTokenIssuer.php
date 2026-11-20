<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\ApiTokens\Service;

use CaptainPbx\CaptainCore\Security\ApiToken\ApiTokenIssuer;

/** Tokens other modules hand to integrations (for example a Captain Connect app). */
final class ModuleApiTokenIssuer implements ApiTokenIssuer
{
    public function __construct(
        private readonly ApiTokenService $tokens,
    ) {
    }

    public function issue(string $name, array $access, ?string $notes = null): array
    {
        $out = $this->tokens->create(['name' => mb_substr($name, 0, 128), 'access' => $access, 'notes' => $notes]);

        return [
            'id' => (string) $out['token']['id'],
            'refresh_token' => (string) $out['refresh_token'],
            'access_token' => (string) $out['access_token'],
            'expires_in' => (int) $out['expires_in'],
        ];
    }

    public function revoke(string $id): void
    {
        try {
            $this->tokens->revoke($id);
        } catch (\Throwable) {
            // Already gone.
        }
    }
}
