<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Company extends Model
{
    use BelongsToTenant;
    use HasFactory, SoftDeletes;

    protected static function booted(): void
    {
        // the short, fixed industry list used by filters and reports (raw category stays in `industry`)
        static::saving(function (Company $c) {
            // a website is shown as a link: only http(s) is kept, a bare domain gets https://, anything else
            // (javascript:, data:, mailto: from a CSV or a scraped page) is dropped
            if ($c->isDirty('website') && $c->website !== null) {
                $w = trim((string) $c->website);
                if ($w !== '' && !preg_match('#^[a-z][a-z0-9+.-]*:#i', $w) && preg_match('#^[\w-]+(\.[\w-]+)+(/.*)?$#u', $w)) {
                    $w = 'https://' . $w;
                }
                $c->website = preg_match('#^https?://[^\s/]+#i', $w) ? $w : null;
            }
            static $hasColumn = null; // the code can be pulled a minute before `migrate` adds the column
            $hasColumn ??= \Illuminate\Support\Facades\Schema::hasColumn('companies', 'industry_group');
            if ($hasColumn && ($c->isDirty('industry') || ($c->industry && !$c->industry_group))) {
                $c->industry_group = \App\Support\Industry::group($c->industry);
            }
        });
    }

    protected $fillable = [
        'name',
        'local_name',
        'incorporated_on',
        'domain_registered_on',
        'website',
        'domain',
        'industry',
        'industry_group',
        'country',
        'city',
        'size_range',
        'description',
        'public_email',
        'public_phone',
        'public_address',
        'tech_stack',
        'source_url',
        'source_provider',
        'ats_board',
        'ats_checked_at',
        'discovery_date',
        'last_verified_at',
        'status',
        'notes',
        'assigned_user_id',
        'ai_research',
        'ai_researched_at',
        'external_id',
        'google_rating',
        'google_review_count',
        'business_status',
        'website_opportunity_score',
        'website_audited_at',
    ];

    protected function casts(): array
    {
        return [
            'tech_stack' => 'array',
            'ai_research' => 'array',
            'discovery_date' => 'datetime',
            'last_verified_at' => 'datetime',
            'ai_researched_at' => 'datetime',
            'website_audited_at' => 'datetime',
            'ats_checked_at' => 'datetime',
            'google_rating' => 'float',
            'incorporated_on' => 'date',
            'domain_registered_on' => 'date',
            'domain_checked_at' => 'datetime',
        ];
    }

    /** Started within the last year: registered as a company, or its own domain is that new. */
    public function isNewBusiness(): bool
    {
        $since = now()->subYear();

        return ($this->incorporated_on && $this->incorporated_on->gt($since)) || ($this->domain_registered_on && $this->domain_registered_on->gt($since));
    }

    public static function extractDomain(?string $url): ?string
    {
        if (empty($url)) {
            return null;
        }

        // Add scheme if missing so parse_url functions reliably
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'https://' . $url;
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (!$host) {
            return null;
        }

        $host = strtolower(trim($host));
        return preg_replace('/^www\./', '', $host);
    }

    public static function normalizeDomain(?string $url): ?string
    {
        return static::extractDomain($url);
    }

    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }

    public function websiteReports(): HasMany
    {
        return $this->hasMany(WebsiteReport::class);
    }

    public function latestWebsiteReport(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(WebsiteReport::class)->latestOfMany();
    }

    public function buyingSignals(): HasMany
    {
        return $this->hasMany(BuyingSignal::class);
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function deals(): HasMany
    {
        return $this->hasMany(Deal::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function websiteAudits(): HasMany
    {
        return $this->hasMany(WebsiteAudit::class);
    }

    public function latestWebsiteAudit(): HasOne
    {
        return $this->hasOne(WebsiteAudit::class)->latestOfMany('audited_at');
    }

    /** The latest audit that actually reached the website (a later failed attempt does not wipe its findings). */
    public function latestCompletedWebsiteAudit(): HasOne
    {
        return $this->hasOne(WebsiteAudit::class)->ofMany(['audited_at' => 'max', 'id' => 'max'], fn ($q) => $q->where('status', 'completed'));
    }

    public function provenance(): MorphMany
    {
        return $this->morphMany(DataProvenance::class, 'subject');
    }

    /** Company domain from an email, unless it is a free-mail provider. */
    public static function domainFromEmail(?string $email): ?string
    {
        if (!$email || !str_contains($email, '@')) {
            return null;
        }
        $domain = strtolower(trim(substr(strrchr($email, '@'), 1)));

        return in_array($domain, config('leadpilot.free_mail_domains', []), true) ? null : $domain;
    }

    public function enrichmentRecords(): MorphMany
    {
        return $this->morphMany(EnrichmentRecord::class, 'enrichable');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', '!=', 'archived');
    }

    public function scopeByCountry(Builder $query, ?string $country): Builder
    {
        return $country ? $query->where('country', $country) : $query;
    }

    public function scopeByIndustry(Builder $query, ?string $industry): Builder
    {
        return $industry ? $query->where('industry', $industry) : $query;
    }
}
