<?php

namespace App\Support;

use App\Models\Offer;
use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;

/**
 * The offers the current business sells, in the shape of config('leadpilot.services').
 * - 'web' (the default; always for the first business): the built-in website and software services, matched to what the
 *   website audit finds.
 * - 'custom': the offers the business wrote itself (Settings → What you sell). Their evidence is that the prospect is
 *   listed as the kind of business the offer fits, plus any buying signals the admin ticked. The website audit is not
 *   used to pitch anything.
 */
class OfferCatalog
{
    public const WEB = 'web';
    public const CUSTOM = 'custom';

    public static function mode(): string
    {
        $ctx = app(TenantContext::class);
        if ($ctx->isDefault()) {
            return self::WEB;
        }
        $mode = Tenant::identity($ctx->id())['profile']['offers_mode'] ?? self::WEB;

        return $mode === self::CUSTOM ? self::CUSTOM : self::WEB;
    }

    public static function isCustom(): bool
    {
        return self::mode() === self::CUSTOM;
    }

    /** Has this business chosen between the built-in offers and its own? (A new business is asked to.) */
    public static function chosen(): bool
    {
        $ctx = app(TenantContext::class);

        return $ctx->isDefault() || isset(Tenant::identity($ctx->id())['profile']['offers_mode']);
    }

    /** @return array<string, array{impact: float, label: string, pitch: string, triggers: array, typical_value_usd: array}> */
    public static function definitions(): array
    {
        if (!self::isCustom()) {
            return (array) config('leadpilot.services');
        }

        return Offer::where('is_active', true)->orderBy('id')->get()->mapWithKeys(fn (Offer $o) => [$o->slug => [
            'impact' => 1.0, 'label' => $o->label, 'pitch' => $o->pitch,
            'triggers' => array_values(array_unique(array_merge(['profile_match'], (array) $o->triggers))), 'typical_value_usd' => [0, 0],
        ]])->all();
    }

    /** One line for the AI prompts: who is writing. */
    public static function describe(): string
    {
        if (!self::isCustom()) {
            return 'a web design and digital marketing agency';
        }
        $labels = collect(self::definitions())->pluck('label')->take(5)->all();

        return $labels ? 'a business that offers ' . implode(', ', $labels) : 'a small business';
    }
}
