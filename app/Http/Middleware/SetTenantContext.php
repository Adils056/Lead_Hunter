<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Works out the tenant for a web request: the logged-in user's tenant, otherwise (public report links, unsubscribe,
 * webhooks) the default tenant. A user whose tenant is suspended is logged out.
 */
class SetTenantContext
{
    public function __construct(protected TenantContext $context)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();
        $this->context->set($user?->tenant_id ?: $this->context->defaultId());

        if ($user && ($tenant = Tenant::find($user->tenant_id)) && !$tenant->isUsable()) {
            Auth::logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
            }

            return redirect()->route('login')->withErrors(['email' => 'This account is suspended. Please contact LeadPilot support.']);
        }

        return $next($request);
    }
}
