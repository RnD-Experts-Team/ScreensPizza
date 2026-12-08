<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Who gets the Drive Thru and timed visits, read from what pizzasys returned for the
 * caller's token (AuthTokenStoreScopeMiddleware puts it on the request). The drive-thru
 * permission is held globally, so the global permission list is the right one to read.
 */
final class DriveThruAccess
{
    public const SUPER_ADMIN_ROLE = 'super-admin';

    public static function holdsPermission(Request $request): bool
    {
        $permissions = (array) $request->attributes->get('authz_permissions', []);

        return in_array(config('livekit.drive_thru_permission'), $permissions, true);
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
