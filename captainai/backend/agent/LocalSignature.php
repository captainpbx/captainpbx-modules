<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Agent;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Keys used only between this server's phone system, agent bridge and API. */
final class LocalSignature
{
    private const MAX_AGE = 30;

    public function __construct(#[Autowire('%kernel.secret%')] private readonly string $secret)
    {
        if ($secret === '') {
            throw new \RuntimeException('APP_SECRET is required');
        }
    }

    /** Key written in one organization's generated dialplan. */
    public function tenantKey(string $tenantId): string
    {
        return hash_hmac('sha256', 'captainai-dialplan:' . $tenantId, $this->secret);
    }

    /** Header the agent bridge sends: unix time, a colon, then a signature of the time and the request. */
    public function bridge(string $request, int $time): string
    {
        return $time . ':' . hash_hmac('sha256', 'captainai-bridge:' . $time . ':' . $request, $this->secret);
    }

    public function validBridge(string $request, string $header): bool
    {
        $time = (int) explode(':', $header, 2)[0];

        return abs(time() - $time) <= self::MAX_AGE && hash_equals($this->bridge($request, $time), $header);
    }
}
