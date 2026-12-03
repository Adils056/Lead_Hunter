<?php

namespace App\Support\Tenancy;

/**
 * Which tenant (business) the current request, command or job works for. Every tenant-owned model is filtered to
 * this tenant and new rows are stamped with it (see BelongsToTenant).
 *
 * - Web: set by SetTenantContext from the logged-in user; a visitor who is not logged in gets the default tenant.
 * - Console: --tenant=ID, else the default tenant.
 * - Queue: the tenant that dispatched the job (carried in the job payload).
 */
class TenantContext
{
    protected ?int $id = null;

    /** True while migrations run: older migrations use the models before the tenant_id column exists. */
    protected bool $suspended = false;

    public function suspend(bool $on = true): void
    {
        $this->suspended = $on;
    }

    /** The tenant in force, or null on a web request that has not been resolved yet (login page). */
    public function id(): ?int
    {
        if ($this->suspended) {
            return null;
        }
        if ($this->id !== null) {
            return $this->id;
        }

        return app()->runningInConsole() ? $this->defaultId() : null;
    }

    public function set(?int $id): void
    {
        $this->id = $id ?: null;
    }

    /** The first business (Eziline) that owns the install's own mailbox, WhatsApp number and API keys. */
    public function isDefault(): bool
    {
        $id = $this->id();

        return $id === null || $id === $this->defaultId();
    }

    public function defaultId(): int
    {
        return max(1, (int) config('tenancy.default_id', 1));
    }

    /** Run $fn for one tenant, then restore the previous one. */
    public function run(int $tenantId, callable $fn): mixed
    {
        $previous = $this->id;
        $this->id = $tenantId;
        try {
            return $fn();
        } finally {
            $this->id = $previous;
        }
    }
}
