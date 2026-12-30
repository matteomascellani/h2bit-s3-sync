<?php

declare(strict_types=1);

namespace H2bit\S3Sync\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AuthorizeSettingsAccess
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        abort_unless($user, 401);

        $role = trim((string) config('s3-sync.authorization.role', ''));
        if ($role !== '') {
            abort_unless($this->userHasRole($user, $role), 403);

            return $next($request);
        }

        if (!\Illuminate\Support\Facades\Schema::hasTable('s3_sync_authorized_users')) {
            abort(403, 'Run the S3 Sync setup command and authorize an administrator first.');
        }

        $authorized = DB::table('s3_sync_authorized_users')
            ->where('user_id', (string) $user->getAuthIdentifier())
            ->exists();

        abort_unless($authorized, 403);

        return $next($request);
    }

    private function userHasRole(object $user, string $role): bool
    {
        if (method_exists($user, 'roles')) {
            $assignedRoles = $user->roles;
            if (is_iterable($assignedRoles)) {
                foreach ($assignedRoles as $assignedRole) {
                    $name = is_object($assignedRole) ? ($assignedRole->name ?? null) : $assignedRole;
                    if (is_string($name) && strcasecmp($name, $role) === 0) {
                        return true;
                    }
                }
            }
        }

        return method_exists($user, 'hasRole') && (bool) $user->hasRole($role);
    }
}
