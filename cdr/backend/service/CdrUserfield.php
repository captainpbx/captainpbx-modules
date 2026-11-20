<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CDR\Service;

/**
 * Parses CHANNEL(userfield) stamps from dialplan.
 * Format: sip=<domain>;dir=inbound|outbound|internal;did=<n>;rec=1
 * Legacy bare sip_domain (no keys) is accepted as sip only.
 */
final class CdrUserfield
{
    public const DIRECTIONS = ['inbound', 'outbound', 'internal', 'unknown'];

    /**
     * @return array{sip: string, dir: string, did: string, rec: bool}
     */
    public static function parse(string $userfield): array
    {
        $userfield = trim($userfield);
        $out = ['sip' => '', 'dir' => 'unknown', 'did' => '', 'rec' => false];
        if ($userfield === '') {
            return $out;
        }
        if (!str_contains($userfield, '=')) {
            $out['sip'] = $userfield;

            return $out;
        }
        foreach (explode(';', $userfield) as $part) {
            $part = trim($part);
            if ($part === '' || !str_contains($part, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $part, 2);
            $key = strtolower(trim($key));
            $value = trim($value);
            match ($key) {
                'sip' => $out['sip'] = $value,
                'dir', 'direction' => $out['dir'] = self::normalizeDirection($value),
                'did' => $out['did'] = $value,
                'rec', 'record', 'recording' => $out['rec'] = in_array(strtolower($value), ['1', 'yes', 'true'], true),
                default => null,
            };
        }

        return $out;
    }

    public static function normalizeDirection(string $value): string
    {
        $value = strtolower(trim($value));
        if (in_array($value, ['in', 'incoming'], true)) {
            return 'inbound';
        }
        if (in_array($value, ['out', 'outgoing'], true)) {
            return 'outbound';
        }
        if (in_array($value, self::DIRECTIONS, true)) {
            return $value;
        }

        return 'unknown';
    }

    /**
     * Fallback when CHANNEL(userfield) is empty (CHAN_START before dialplan Set).
     * Context names: tenant-{slug}-inbound|outbound|from-internal|…
     */
    public static function inferDirectionFromContext(string $context): string
    {
        $context = strtolower(trim($context));
        if ($context === '') {
            return 'unknown';
        }
        if (str_contains($context, '-outbound')) {
            return 'outbound';
        }
        if (
            str_contains($context, '-inbound')
            || str_contains($context, '-from-pstn')
            || str_contains($context, '-ivr-')
            || str_contains($context, '-announcement-')
            || str_contains($context, '-businesshours-')
        ) {
            return 'inbound';
        }
        if (
            str_contains($context, '-from-internal')
            || str_contains($context, '-from-foreign')
            || str_contains($context, '-extensions')
            || str_contains($context, '-guard')
            || str_contains($context, '-features')
            || str_contains($context, '-transfer')
            || str_contains($context, '-ringgroups')
            || str_contains($context, '-parking')
            || str_contains($context, '-page')
            || str_contains($context, '-intertenant')
        ) {
            return 'internal';
        }

        return 'unknown';
    }

    /**
     * Relative MixMonitor path under the tenant recordings directory.
     */
    public static function recordingRelative(string $linkedid, string $when): string
    {
        $linkedid = preg_replace('/[^A-Za-z0-9._-]/', '', $linkedid) ?? '';
        if ($linkedid === '') {
            return '';
        }
        $ts = strtotime($when);
        if ($ts === false) {
            $ts = time();
        }

        return date('Y/m', $ts) . '/' . $linkedid . '.wav';
    }
}
