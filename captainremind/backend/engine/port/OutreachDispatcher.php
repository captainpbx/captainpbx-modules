<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Engine\Port;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;

/**
 * The only way reminder code places calls. Nothing outside the engine talks to AMI or the
 * outreach_* tables, so the engine can move into its own module later without a rewrite.
 */
interface OutreachDispatcher
{
    /** Check calling rules (window, opt-out, daily cap, international) without queueing anything. */
    public function check(CallRequest $request): GuardVerdict;

    /** Queue a call. Returns the attempt id. Throws when the request is refused by the calling rules. */
    public function submit(CallRequest $request): string;

    /** Cancel a queued attempt. Calls already ringing are left alone. */
    public function cancel(TenantContext $ctx, string $attemptId): void;

    /** Dial queued attempts within the pacing limits. Returns how many calls were started. */
    public function dispatchDue(TenantContext $ctx, int $maxConcurrent, int $callsPerMinute): int;

    /** Close attempts that never reported back (Asterisk restart, lost events). Returns the number closed. */
    public function reapStale(TenantContext $ctx): int;

    /** @return array<string, mixed>|null */
    public function attempt(TenantContext $ctx, string $attemptId): ?array;

    /**
     * @param list<string> $attemptIds
     * @return list<array<string, mixed>>
     */
    public function attempts(TenantContext $ctx, array $attemptIds): array;

    public function isSuppressed(TenantContext $ctx, string $number): bool;

    public function suppress(TenantContext $ctx, string $number, string $reason, string $source): void;

    public function unsuppress(TenantContext $ctx, string $number): void;

    /** @return list<array<string, mixed>> */
    public function suppressions(TenantContext $ctx): array;

    /** Remove attempts older than $days. Returns rows removed. */
    public function purge(TenantContext $ctx, int $days): int;
}
