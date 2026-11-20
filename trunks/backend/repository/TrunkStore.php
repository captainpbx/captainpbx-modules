<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Trunks\Repository;

use CaptainPbx\CaptainCore\Database\Repository\Records;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Http\NotFoundException;

final class TrunkStore
{
    public function __construct(private readonly RecordsFactory $factory)
    {
    }

    public function records(TenantContext $context): Records
    {
        return $this->factory->tenant('trunks_trunks', $context);
    }

    /** @return array<string, mixed> */
    public function require(TenantContext $context, string $id): array
    {
        return $this->records($context)->find($id) ?? throw new NotFoundException('Trunk not found');
    }
}
