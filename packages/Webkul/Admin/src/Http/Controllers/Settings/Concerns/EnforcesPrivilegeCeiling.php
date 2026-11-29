<?php

namespace Webkul\Admin\Http\Controllers\Settings\Concerns;

/**
 * Privilege ceiling for user and role management: a user who is not a full administrator
 * (permission_type = all) can never grant, through a role, more than he holds himself.
 */
trait EnforcesPrivilegeCeiling
{
    /**
     * Whether the authenticated user is a full administrator.
     */
    protected function authorIsFullAdmin(): bool
    {
        return auth()->guard('user')->user()?->role?->permission_type === 'all';
    }

    /**
     * Whether the authenticated user may grant a role with this type and these permissions.
     */
    protected function authorCanGrant(?string $permissionType, mixed $permissions): bool
    {
        if ($this->authorIsFullAdmin()) {
            return true;
        }

        if ($permissionType === 'all') {
            return false;
        }

        $authorPermissions = (array) (auth()->guard('user')->user()?->role?->permissions ?? []);

        $requested = array_filter((array) ($permissions ?? []), 'is_string');

        return array_diff($requested, $authorPermissions) === [];
    }

    /**
     * Whether the authenticated user may grant (or manage someone holding) the given role.
     */
    protected function authorCanGrantRole(?object $role): bool
    {
        if (! $role) {
            return $this->authorIsFullAdmin();
        }

        return $this->authorCanGrant($role->permission_type, $role->permissions);
    }
}
