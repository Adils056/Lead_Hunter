<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\IcpProfile;
use App\Models\Offer;
use App\Models\OutreachSetting;
use App\Models\ScoringSetting;
use App\Models\Tenant;
use App\Support\OfferCatalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Settings → What you sell. A business either uses the built-in website and software offers (matched to what the website
 * audit finds) or writes its own: a name, one sentence and the kinds of business it fits. The first business always uses
 * the built-in ones.
 */
class OfferController extends Controller
{
    protected function admin(Request $request): void
    {
        abort_unless($request->user()?->isAdmin(), 403);
        abort_if(app(TenantContext::class)->isDefault(), 404); // the first business keeps the built-in offers
    }

    public function index(Request $request)
    {
        $this->admin($request);

        return view('settings.offers', ['mode' => OfferCatalog::mode(), 'chosen' => OfferCatalog::chosen(), 'offers' => Offer::orderBy('id')->get(), 'signals' => Offer::SIGNALS,
            'builtIn' => collect(config('leadpilot.services'))->map(fn ($d) => $d['label'])->values()]);
    }

    public function mode(Request $request)
    {
        $this->admin($request);
        $mode = $request->validate(['mode' => ['required', Rule::in([OfferCatalog::WEB, OfferCatalog::CUSTOM])]])['mode'];
        $tenant = Tenant::findOrFail(app(TenantContext::class)->id());
        $tenant->update(['profile' => array_merge((array) $tenant->profile, ['offers_mode' => $mode])]);
        $this->sync();
        AuditLog::record('offers_mode_set', $tenant, null, ['mode' => $mode, 'by' => $request->user()->email]);

        return redirect()->route('settings.offers')->with('success', $mode === OfferCatalog::CUSTOM
            ? 'You will write your own offers. Add at least one below.' : 'The built-in website and software offers are on.');
    }

    protected function rules(): array
    {
        return [
            'label' => ['required', 'string', 'max:80'],
            'pitch' => ['required', 'string', 'min:8', 'max:220', 'not_regex:/https?:|www\.|@/i'],
            'industries' => ['nullable', 'string', 'max:300'],
            'triggers' => ['nullable', 'array'],
            'triggers.*' => [Rule::in(array_keys(Offer::SIGNALS))],
        ];
    }

    protected function fields(array $data): array
    {
        return ['label' => trim($data['label']), 'pitch' => rtrim(trim($data['pitch']), ". \t"), // it finishes a sentence: no full stop of its own
            'industries' => array_values(array_filter(array_map('trim', explode(',', (string) ($data['industries'] ?? ''))))),
            'triggers' => array_values($data['triggers'] ?? [])];
    }

    public function store(Request $request)
    {
        $this->admin($request);
        $data = $request->validate($this->rules(), ['pitch.not_regex' => 'Write plain words: no links or e-mail addresses in the sentence.']);
        $offer = new Offer($this->fields($data) + ['is_active' => true]);
        $offer->slug = Offer::slugFor($data['label']);
        $offer->save();
        $this->sync();
        AuditLog::record('offer_added', $offer, null, ['by' => $request->user()->email]);

        return redirect()->route('settings.offers')->with('success', "{$offer->label} was added.");
    }

    public function update(Request $request, Offer $offer)
    {
        $this->admin($request);
        if ($request->has('toggle')) {
            $offer->update(['is_active' => !$offer->is_active]);
        } else {
            $offer->update($this->fields($request->validate($this->rules(), ['pitch.not_regex' => 'Write plain words: no links or e-mail addresses in the sentence.'])));
        }
        $this->sync();

        return redirect()->route('settings.offers')->with('success', "{$offer->label} updated.");
    }

    public function destroy(Request $request, Offer $offer)
    {
        $this->admin($request);
        $name = $offer->label;
        $offer->delete();
        $this->sync();
        AuditLog::record('offer_removed', null, ['label' => $name], ['by' => $request->user()->email]);

        return redirect()->route('settings.offers')->with('success', "{$name} was removed.");
    }

    /** Keeps the approved services and the target profiles in line with the offers in use. */
    protected function sync(): void
    {
        $settings = OutreachSetting::current();
        $valid = OfferCatalog::isCustom() ? array_keys(OfferCatalog::definitions()) : array_keys((array) config('leadpilot.services'));
        $settings->update(['approved_services' => OfferCatalog::isCustom() ? $valid : array_merge($valid, ['database_optimization'])]);

        // a business with its own offers is scored on fit and contact, not on website gaps it never pitches
        $row = ScoringSetting::query()->latest('id')->first();
        if (OfferCatalog::isCustom()) {
            if (!$row || (array) $row->weights !== ScoringSetting::CUSTOM_OFFER_WEIGHTS) {
                ScoringSetting::create(['weights' => ScoringSetting::CUSTOM_OFFER_WEIGHTS, 'thresholds' => $row?->thresholds ?? config('leadpilot.scoring.thresholds'), 'updated_by' => auth()->id()]);
            }
        } elseif ($row && (array) $row->weights === ScoringSetting::CUSTOM_OFFER_WEIGHTS) {
            $row->delete(); // back to the built-in weights (a hand-tuned set is left alone)
        }

        // a target profile that names offers this business no longer has gets the ones it does have
        $fallback = OfferCatalog::isCustom() ? $valid : array_slice($valid, 0, 4);
        IcpProfile::query()->get()->each(function (IcpProfile $p) use ($valid, $fallback) {
            $own = (array) $p->target_services;
            $kept = array_values(array_intersect($own, $valid));
            if ($kept !== $own || $own === []) {
                $p->update(['target_services' => $kept ?: $fallback]);
            }
        });
    }
}
