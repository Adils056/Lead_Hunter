<?php

namespace App\Support;

use App\Models\Lead;

/**
 * Plain-language answer to "how did this lead get here, and why is it a lead?", built only from what the system
 * already stored (source, discovery date, target profile, score breakdown, Win Ladder, buying signals). Nothing is
 * invented: a missing piece is simply left out.
 */
class LeadOrigin
{
    public const FACTORS = [
        'explicit_request' => 'asked for a project / sent an enquiry',
        'software_need' => 'active software need',
        'website_gap' => 'website gaps found',
        'growth_initiative' => 'growing / active business',
        'icp_match' => 'fits the target profile',
        'contact_role' => 'decision-maker reachable',
        'service_fit' => 'fits what we sell',
        'contact_verification' => 'contact verified',
        'data_completeness' => 'complete data',
        'signal_freshness' => 'fresh evidence',
    ];

    /** Strongest scoring factors of a lead (points earned, at least 1), best first. No queries: uses the stored breakdown. */
    public static function topFactors(Lead $lead, int $limit = 3): array
    {
        $scores = $lead->score_breakdown['scores'] ?? [];
        $reasons = $lead->score_breakdown['factor_reasons'] ?? [];
        $weights = $lead->score_breakdown['weights'] ?? [];
        arsort($scores);
        $out = [];
        foreach ($scores as $key => $points) {
            if ($points === null || $points < 1 || !isset(self::FACTORS[$key])) {
                continue;
            }
            $out[] = ['key' => $key, 'label' => self::FACTORS[$key], 'points' => (int) $points, 'of' => $weights[$key] ?? null, 'reason' => $reasons[$key] ?? null];
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /** How it was found, in words: "Google Places · 12 Nov". */
    public static function source(Lead $lead): string
    {
        $name = $lead->source_name ?: $lead->leadSource?->name;
        if (!$name) {
            return $lead->company?->source_provider === 'csv_importer' ? 'Imported from a CSV file' : 'Added by hand';
        }

        return $name;
    }

    /** One short line for lists: "Google Places · fits what we sell, website gaps found". */
    public static function oneLine(Lead $lead): string
    {
        $why = collect(self::topFactors($lead, 2))->pluck('label')->implode(', ');

        return self::source($lead) . ($why !== '' ? ' · ' . $why : '');
    }

    /**
     * Everything the lead page shows.
     *
     * @return array{how: array<int, array{label: string, value: string, url: ?string}>, why: array<int, array{text: string, detail: ?string, url: ?string}>, headline: string, blockers: array<int, string>}
     */
    public static function explain(Lead $lead): array
    {
        $lead->loadMissing(['company.buyingSignals', 'leadSource', 'icpProfile']);

        // ---- how it got here
        $how = [];
        $how[] = ['label' => 'Found through', 'value' => self::source($lead), 'url' => \App\Services\Audit\SafeFetcher::safeUrl($lead->source_url)];
        $found = $lead->discovery_date ?? $lead->created_at;
        if ($found) {
            $how[] = ['label' => 'Added on', 'value' => $found->format('d M Y, H:i') . ' (' . $found->diffForHumans() . ')', 'url' => null];
        }
        if ($icp = $lead->icpProfile) {
            $bits = collect([$icp->niches ?: $icp->industries, $icp->cities ?: $icp->countries])->flatten()->filter()->take(6)->implode(', ');
            $how[] = ['label' => 'Search that found it', 'value' => $icp->name . ($bits !== '' ? ' — ' . $bits : ''), 'url' => null];
        }
        if ($lead->company?->source_provider && $lead->company->source_provider !== ($lead->source_name ?? '')) {
            $how[] = ['label' => 'Company record from', 'value' => ucwords(str_replace('_', ' ', $lead->company->source_provider)), 'url' => \App\Services\Audit\SafeFetcher::safeUrl($lead->company->source_url)];
        }
        $contact = $lead->provenance()->orderBy('collected_at')->get()->groupBy('source');
        foreach ($contact as $source => $rows) {
            $how[] = ['label' => 'Contact data from ' . ucwords(str_replace('_', ' ', (string) $source)), 'value' => $rows->pluck('field')->unique()->implode(', '), 'url' => null];
        }

        // ---- why it is a lead
        $why = [];
        $band = ScoreBands::band($lead->overall_score);
        $why[] = ['text' => "Scores {$lead->overall_score}/100 ({$band})", 'detail' => $lead->score_explanation ?: ($lead->score_breakdown['score_note'] ?? null), 'url' => null];
        foreach (self::topFactors($lead, 4) as $f) {
            $why[] = ['text' => ucfirst($f['label']) . ' — ' . $f['points'] . ($f['of'] ? '/' . $f['of'] : '') . ' pts', 'detail' => $f['reason'], 'url' => null];
        }
        foreach (($lead->win_reasons ?? []) as $r) {
            $why[] = ['text' => is_array($r) ? ($r['text'] ?? $r['reason'] ?? json_encode($r)) : (string) $r, 'detail' => null, 'url' => null];
        }
        $services = collect($lead->relevant_services ?? [])->map(fn ($s) => OfferCatalog::definitions()[$s]['label'] ?? $s)->implode(', ');
        if ($services !== '') {
            $why[] = ['text' => 'Needs / fits: ' . $services, 'detail' => null, 'url' => null];
        }
        foreach ($lead->company?->buyingSignals()->where('verification_status', '!=', 'dismissed')->latest('observed_date')->limit(3)->get() ?? [] as $s) {
            $why[] = ['text' => 'Signal: ' . $s->title, 'detail' => $s->evidence_text ? \Illuminate\Support\Str::limit($s->evidence_text, 160) : null, 'url' => \App\Services\Audit\SafeFetcher::safeUrl($s->source_url)];
        }
        if ($lead->email_verification_status === EmailStatus::VERIFIED) {
            $why[] = ['text' => 'E-mail address confirmed to exist', 'detail' => null, 'url' => null];
        }

        $top = collect(self::topFactors($lead, 2))->pluck('label')->implode(' and ');
        $headline = 'Found through ' . self::source($lead) . ($found ? ' on ' . $found->format('d M Y') : '')
            . ($top !== '' ? '; kept because of ' . $top . '.' : '.');

        $blockers = collect($lead->win_blockers ?? [])->map(fn ($b) => is_array($b) ? ($b['text'] ?? $b['reason'] ?? json_encode($b)) : (string) $b)->values()->all();

        return compact('how', 'why', 'headline', 'blockers');
    }
}
