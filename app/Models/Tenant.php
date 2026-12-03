<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A business that uses LeadPilot. Its data is kept apart from every other tenant's (see BelongsToTenant).
 * Billing is manual for now: the super admin sets the plan and status.
 */
class Tenant extends Model
{
    public const STATUSES = ['active', 'trial', 'suspended'];

    protected $fillable = ['name', 'slug', 'status', 'plan', 'limits', 'owner_email', 'trial_ends_at', 'paid_until', 'notes'];

    protected $casts = [
        'limits' => 'array',
        'trial_ends_at' => 'datetime',
        'paid_until' => 'datetime',
    ];

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function isUsable(): bool
    {
        return in_array($this->status, ['active', 'trial'], true);
    }

    /**
     * Tenants whose automatic work (discovery, sending, replies) runs on the schedule. Read when the schedule is
     * built, so it must not fail before the tenants table exists (fresh install, tests): then only the default runs.
     *
     * @return int[]
     */
    public static function scheduledIds(): array
    {
        $default = max(1, (int) config('tenancy.default_id', 1));
        try {
            $ids = static::query()->whereIn('status', ['active', 'trial'])->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        } catch (\Throwable) {
            return [$default];
        }

        return $ids ?: [$default];
    }
}
