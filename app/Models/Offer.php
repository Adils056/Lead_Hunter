<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * One thing a business sells, written by its admin: a name, one sentence ("We help businesses like yours with ...")
 * and which kinds of business it fits. Used instead of the built-in web and software services when the business sells
 * something else (see App\Support\OfferCatalog).
 */
class Offer extends Model
{
    use BelongsToTenant;

    /** Buying signals an offer can also react to, label by signal type. */
    public const SIGNALS = [
        'developer_hiring' => 'They are hiring',
        'business_expansion' => 'They are expanding',
        'business_launch' => 'They just launched or opened',
        'funding_announcement' => 'They raised money',
    ];

    protected $fillable = ['slug', 'label', 'pitch', 'industries', 'triggers', 'is_active'];

    protected function casts(): array
    {
        return ['industries' => 'array', 'triggers' => 'array', 'is_active' => 'boolean'];
    }

    public static function slugFor(string $label): string
    {
        $base = 'custom_' . (Str::slug($label, '_') ?: 'offer');
        $slug = $base;
        for ($i = 2; static::where('slug', $slug)->exists(); $i++) {
            $slug = $base . '_' . $i;
        }

        return $slug;
    }

    /** Does this offer fit a business of the given kind? An offer with no kinds listed fits every business. */
    public function fits(?string $industry): bool
    {
        $keywords = array_filter(array_map(fn ($k) => mb_strtolower(trim((string) $k)), (array) $this->industries));
        if (!$keywords) {
            return true;
        }
        $industry = mb_strtolower((string) $industry);

        return $industry !== '' && collect($keywords)->contains(fn ($k) => str_contains($industry, $k));
    }
}
