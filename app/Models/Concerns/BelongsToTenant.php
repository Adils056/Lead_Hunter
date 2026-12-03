<?php

namespace App\Models\Concerns;

use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A row that belongs to one tenant (business). Queries see only the current tenant's rows, and a new row is stamped
 * with the current tenant. Use withoutGlobalScope('tenant') only for work that is meant to cross tenants
 * (the super-admin panel, login).
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('tenant', function (Builder $query) {
            if ($id = app(TenantContext::class)->id()) {
                $query->where($query->getModel()->qualifyColumn('tenant_id'), $id);
            }
        });

        static::creating(function ($model) {
            if (empty($model->tenant_id) && ($id = app(TenantContext::class)->id())) {
                $model->tenant_id = $id;
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
