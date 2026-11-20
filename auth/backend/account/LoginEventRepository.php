<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Auth\Account;

use CaptainPbx\CaptainCore\Database\Repository\Records;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;

final class LoginEventRepository
{
    private readonly Records $records;

    public function __construct(RecordsFactory $factory)
    {
        $this->records = $factory->system('auth_login_events');
    }

    public function record(
        ?string $accountId,
        string $login,
        string $ip,
        ?string $userAgent,
        ?string $requestId,
        bool $success,
    ): void {
        $this->records->insert([
            'account_id' => $accountId,
            'login' => strtolower($login),
            'ip' => $ip,
            'user_agent' => $userAgent,
            'request_id' => $requestId,
            'success' => $success ? 1 : 0,
        ]);
    }

    public function failedCountForIpSince(string $ip, \DateTimeImmutable $since): int
    {
        $rows = $this->records->where(['ip' => $ip, 'success' => 0]);
        $ts = $since->format('Y-m-d H:i:s.u');
        $n = 0;
        foreach ($rows as $row) {
            if ((string) ($row['created_at'] ?? '') >= $ts) {
                $n++;
            }
        }

        return $n;
    }
}
