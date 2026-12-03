<?php

namespace App\Auth;

use Illuminate\Auth\EloquentUserProvider;

/**
 * Logging in happens before anyone knows the visitor's tenant, and e-mail addresses are unique across all tenants,
 * so users are looked up across tenants here. Once logged in, SetTenantContext switches to the user's tenant.
 */
class TenantAwareUserProvider extends EloquentUserProvider
{
    protected function newModelQuery($model = null)
    {
        return parent::newModelQuery($model)->withoutGlobalScope('tenant');
    }
}
