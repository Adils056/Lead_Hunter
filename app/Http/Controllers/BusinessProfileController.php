<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Tenant;
use App\Support\Agency;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;

/** Settings → Business profile: who is writing. Signs every e-mail, report and WhatsApp text of this business. */
class BusinessProfileController extends Controller
{
    protected function tenant(Request $request): Tenant
    {
        abort_unless($request->user()?->isAdmin(), 403);

        return Tenant::findOrFail(app(TenantContext::class)->id() ?: app(TenantContext::class)->defaultId());
    }

    public function show(Request $request)
    {
        $tenant = $this->tenant($request);

        return view('settings.business', ['tenant' => $tenant, 'own' => (array) $tenant->profile, 'shown' => Agency::all(), 'missing' => Agency::missing(),
            'isFirst' => app(TenantContext::class)->isDefault()]);
    }

    public function update(Request $request)
    {
        $tenant = $this->tenant($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'sender_name' => ['required', 'string', 'max:80'],
            'website' => ['required', 'url:http,https', 'max:190'],
        ]);
        $old = (array) $tenant->profile;
        $tenant->update(['profile' => array_merge($old, ['name' => trim($data['name']), 'sender_name' => trim($data['sender_name']), 'website' => trim($data['website'])])]);
        AuditLog::record('business_profile_saved', $tenant, $old, ['by' => $request->user()->email]);

        return redirect()->route('settings.business')->with('success', 'Saved. Your e-mails, reports and WhatsApp texts now use these.');
    }
}
