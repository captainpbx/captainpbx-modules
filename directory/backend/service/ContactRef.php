<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Directory\Service;

use CaptainPbx\CaptainCore\Database\Validation\ValidationException;

/** Stable refs: extension:{ulid} | contact:{ulid} */
final class ContactRef
{
    public const KIND_EXTENSION = 'extension';

    public const KIND_CONTACT = 'contact';

    /**
     * @return array{kind: string, id: string}
     */
    public static function parse(string $ref): array
    {
        $ref = trim($ref);
        if (!preg_match('/^(extension|contact):([0-9A-HJKMNP-TV-Z]{26})$/i', $ref, $m)) {
            throw new ValidationException(['ref' => ['invalid']]);
        }

        return ['kind' => strtolower($m[1]), 'id' => strtoupper($m[2])];
    }

    public static function encode(string $kind, string $id): string
    {
        $kind = strtolower($kind);
        if ($kind !== self::KIND_EXTENSION && $kind !== self::KIND_CONTACT) {
            throw new ValidationException(['ref' => ['invalid']]);
        }

        return $kind . ':' . strtoupper($id);
    }

    /**
     * @param array{kind?: string, id?: string, ref?: string} $payload
     * @return array{kind: string, id: string}
     */
    public static function fromPayload(array $payload): array
    {
        if (isset($payload['ref']) && is_string($payload['ref']) && $payload['ref'] !== '') {
            return self::parse($payload['ref']);
        }
        $kind = strtolower(trim((string) ($payload['kind'] ?? '')));
        $id = strtoupper(trim((string) ($payload['id'] ?? '')));
        if ($kind === '' || $id === '') {
            throw new ValidationException(['ref' => ['required']]);
        }

        return self::parse(self::encode($kind, $id));
    }
}
