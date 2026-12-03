<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Works out the tenant for a web request:
 * - a super admin who entered a business (session `acting_tenant_id`) works inside that business as its admin;
 * - otherwise the logged-in user's own business;
 * - visitors who are not logged in (public report links, unsubscribe, webhooks) get the default business.
 * A user whose business is suspended is logged out; the super admin is never locked out.
 */
class SetTenantContext
{
    public const SESSION_KEY = 'acting_tenant_id';

    public function __construct(protected TenantContext $context)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        View::share('actingTenant', null);
        $user = Auth::user();
        $tenantId = $user?->tenant_id ?: $this->context->defaultId();

        if ($user?->isSuperAdmin() && $request->hasSession() && ($acting = (int) $request->session()->get(self::SESSION_KEY)) > 0) {
            if ($tenant = Tenant::find($acting)) {
                $tenantId = $tenant->id;
                View::share('actingTenant', $tenant); // the "you are inside ..." bar
            } else {
                $request->session()->forget(self::SESSION_KEY); // that business was removed
            }
        }
        $this->context->set($tenantId);

        if ($user && !$user->isSuperAdmin() && ($tenant = Tenant::find($user->tenant_id)) && !$tenant->isUsable()) {
            Auth::logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
            }

            return redirect()->route('login')->withErrors(['email' => 'This account is suspended. Please contact LeadPilot support.']);
        }

        return $next($request);
    }
}
