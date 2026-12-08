<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Who gets the Drive Thru and timed visits, read from what pizzasys returned for the
 * caller's token (AuthTokenStoreScopeMiddleware puts it on the request). The drive-thru
 * permission normally comes through a role held AT the store: pizzasys lists the caller's
 * permissions at the request's store in ext.store.per_store_permissions when the route's
 * rule is scoped (as /tokens/supervisor is). A global grant counts too.
 */
final class DriveThruAccess
{
    public const SUPER_ADMIN_ROLE = 'super-admin';

    public static function holdsPermission(Request $request): bool
    {
        $permission = config('livekit.drive_thru_permission');

        if (in_array($permission, (array) $request->attributes->get('authz_permissions', []), true)) {
            return true;
        }

        $perStore = (array) data_get($request->attributes->get('authz_ext', []), 'store.per_store_permissions', []);
        foreach ($perStore as $permissions) {
            if (in_array($permission, (array) $permissions, true)) {
                return true;
            }
        }

        return false;
    }

    public static function isSuperAdmin(Request $request): bool
    {
        return in_array(self::SUPER_ADMIN_ROLE, (array) $request->attributes->get('authz_roles', []), true);
    }

    /** Holders of the permission see the other stations only through timed visits. Super admins never. */
    public static function mustVisit(Request $request): bool
    {
        return self::holdsPermission($request) && !self::isSuperAdmin($request);
    }
}
