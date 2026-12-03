<?php

namespace App\Services\Autopilot;

use App\Models\AutonomyPolicy;

/** action => automatic | approval | prohibited. DB overrides config defaults. Unknown actions default to approval. */
class AutonomyPolicyService
{
    public const MODES = ['automatic', 'approval', 'prohibited'];

    /** @var array<int, array> per business: the scheduler and the queue worker serve every business from one process */
    protected static array $cache = [];

    public function all(): array
    {
        $key = (int) app(\App\Support\Tenancy\TenantContext::class)->id();
        if (!isset(static::$cache[$key])) {
            $modes = config('leadpilot.autonomy_defaults', []);
            foreach (AutonomyPolicy::all() as $p) {
                if (in_array($p->mode, self::MODES, true)) {
                    $modes[$p->action] = $p->mode;
                }
            }
            static::$cache[$key] = $modes;
        }

        return static::$cache[$key];
    }

    public function mode(string $action): string
    {
        return $this->all()[$action] ?? 'approval';
    }

    public function isAutomatic(string $action): bool
    {
        return $this->mode($action) === 'automatic';
    }

    public function isProhibited(string $action): bool
    {
        return $this->mode($action) === 'prohibited';
    }

    public function set(string $action, string $mode, ?int $userId = null): void
    {
        abort_unless(in_array($mode, self::MODES, true), 422);
        AutonomyPolicy::updateOrCreate(['action' => $action], ['mode' => $mode, 'updated_by' => $userId]);
        static::$cache = [];
    }

    public static function flush(): void
    {
        static::$cache = [];
    }
}
