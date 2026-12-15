<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class RestrictExternalStaff
{
    // Pages that show real customer data or administration tools
    private const BLOCKED = [
        'customers.index', 'customers.show',
        'staff.policy-search.*',
        'settings', 'settings.*', 'organization',
        'agents.*', 'branches.*', 'departments.*',
        'staff.create', 'staff.edit', 'staff.store', 'staff.update', 'staff.destroy',
        'staff.glims.*',
    ];

    public static function isExternal($user): bool
    {
        return $user && fnmatch('ecl-*@example.com', mb_strtolower((string) $user->email));
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (self::isExternal($request->user())) {
            $name = $request->route()?->getName();

            if ($name && Str::is(self::BLOCKED, $name)) {
                abort(403, 'This page is not available for this account.');
            }
        }

        return $next($request);
    }
}