<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Users\Rbac;

use CaptainPbx\CaptainCore\Module\ModuleCatalog;
use CaptainPbx\CaptainCore\Module\ModuleInstallListener;

/** When a module is installed, its permissions reach the built-in roles without a manual re-seed. */
final class ModuleRoleGrant implements ModuleInstallListener
{
    public function __construct(
        private readonly RoleCatalog $roles,
        private readonly ModuleCatalog $modules,
    ) {
    }

    public function moduleInstalled(string $moduleId): void
    {
        $this->modules->reload();
        foreach ($this->modules->all() as $manifest) {
            if ($manifest->id === $moduleId) {
                $this->roles->grantModulePermissions(array_values(array_map('strval', $manifest->permissions)));

                return;
            }
        }
    }
}
