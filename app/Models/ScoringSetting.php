<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class ScoringSetting extends Model
{
    use BelongsToTenant;
    protected $fillable = ['weights', 'thresholds', 'updated_by'];

    /** Per-process cache so batch rescoring doesn't hit the DB for every lead. Cleared on save. One entry per business: the scheduler runs every business in one process. */
    protected static array $cache = [];

    /**
     * Weights for a business with its own offers. The built-in weights reward a website gap, a tender or a developer hire;
     * a restaurant or clinic found by a target profile has none of these, so it could never reach the sending threshold.
     * Here the match to the target profile, the contact and the offer fit carry the score instead (sums to 100).
     */
    public const CUSTOM_OFFER_WEIGHTS = [
        'explicit_request' => 10, 'software_need' => 0, 'website_gap' => 0, 'growth_initiative' => 7, 'icp_match' => 25,
        'contact_role' => 15, 'service_fit' => 20, 'contact_verification' => 12, 'data_completeness' => 6, 'signal_freshness' => 5,
    ];

    protected static function booted(): void
    {
        static::saved(fn () => static::$cache = []);
        static::deleted(fn () => static::$cache = []);
    }

    public static function flushCache(): void
    {
        static::$cache = [];
    }

    protected function casts(): array
    {
        return ['weights' => 'array', 'thresholds' => 'array'];
    }

    /** Effective weights: DB override merged onto config defaults (unknown keys dropped). */
    public static function effective(): array
    {
        $key = (int) app(\App\Support\Tenancy\TenantContext::class)->id();

        return static::$cache[$key] ??= static::loadEffective();
    }

    protected static function loadEffective(): array
    {
        $defaults = config('leadpilot.scoring');
        $row = static::query()->latest('id')->first();

        $weights = $defaults['weights'];
        $thresholds = $defaults['thresholds'];
        if ($row) {
            foreach ((array) $row->weights as $k => $v) {
                if (array_key_exists($k, $weights)) {
                    $weights[$k] = max(0, (int) $v);
                }
            }
            foreach ((array) $row->thresholds as $k => $v) {
                if (array_key_exists($k, $thresholds)) {
                    $thresholds[$k] = max(0, min(100, (int) $v));
                }
            }
        }

        return ['weights' => $weights, 'thresholds' => $thresholds];
    }
}
