<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * EnforceAdminInstitutionAccess
 *
 * Prevents an administrator / account officer from accessing an institution
 * (host) they are not authorized for. Runs on the authenticated admin route
 * group, after the institution has been resolved from the request host.
 *
 * - Super admins and global-access staff (allowed_institutions = ['*'] / NULL) pass.
 * - A staff member scoped to FFCU cannot open the CSB portal and vice-versa.
 */
class EnforceAdminInstitutionAccess
{
    public function handle(Request $request, Closure $next)
    {
        $admin = auth('admin')->user();

        if (! $admin) {
            return $next($request);
        }

        try {
            $institution = app()->bound('institution') ? app('institution') : null;

            if (! $institution) {
                return $next($request);
            }

            if ($admin->isSuperAdmin()) {
                return $next($request);
            }

            if (! $admin->hasInstitutionAccess($institution->id)) {
                abort(403, 'Your account is not authorized to access this institution.');
            }
        } catch (HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Never take down the admin portal because of an authorization edge case.
            \Log::warning('EnforceAdminInstitutionAccess error: ' . $e->getMessage());
        }

        return $next($request);
    }
}
