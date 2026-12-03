<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Integration;
use App\Services\Integrations\CalendlyClient;
use App\Services\Integrations\TenantConnections;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;

/**
 * Settings → Connections: the Calendly and WhatsApp accounts of a business other than the first (which uses the install's
 * own from .env). Keys are stored encrypted and never shown again. The Calendly token is tested before it is used; the
 * WhatsApp number is for answering people who write first, never for first messages to strangers.
 */
class ConnectionsController extends Controller
{
    protected function admin(Request $request): void
    {
        abort_unless($request->user()?->isAdmin(), 403);
        abort_if(app(TenantContext::class)->isDefault(), 404); // the first business is set up on the server
    }

    public function show(Request $request, TenantConnections $c)
    {
        $this->admin($request);
        $cal = $c->row(TenantConnections::CALENDLY);
        $wa = $c->row(TenantConnections::WHATSAPP);
        $token = $wa ? (string) ($wa->getDecryptedCredentials()['webhook_token'] ?? '') : '';

        return view('settings.connections', ['cal' => $cal, 'wa' => $wa, 'waSettings' => $wa?->settings ?? [], 'hasAppkey' => $wa && !empty($wa->getDecryptedCredentials()['appkey']),
            'webhookUrl' => $token !== '' ? route('webhooks.whatsapp', $token) : null]);
    }

    public function saveCalendly(Request $request, TenantConnections $c, CalendlyClient $client)
    {
        $this->admin($request);
        $token = trim($request->validate(['token' => ['required', 'string', 'min:20', 'max:2000']])['token']);

        // the account name proves the token is real; a token that fails is never saved
        try {
            $me = $client->withToken($token)->me();
        } catch (\Throwable $e) {
            return redirect()->route('settings.connections')->withErrors(['calendly' => 'Calendly did not accept this token. Create a Personal access token in Calendly → Integrations → API & Webhooks and paste it here.']);
        }
        $i = $c->row(TenantConnections::CALENDLY) ?: new Integration(['provider' => TenantConnections::CALENDLY, 'name' => 'Calendly']);
        $i->encrypted_credentials = ['token' => $token];
        $i->settings = ['name' => (string) ($me['name'] ?? ''), 'email' => (string) ($me['email'] ?? '')];
        $i->is_active = true;
        $i->status = 'verified';
        $i->last_tested_at = now();
        $i->last_error = null;
        $i->save();
        AuditLog::record('calendly_connected', $i, null, ['by' => $request->user()->email]);

        return redirect()->route('settings.connections')->with('success', 'Calendly connected' . (!empty($me['name']) ? ' as ' . $me['name'] : '') . '. Bookings are read every 10 minutes.');
    }

    public function disconnect(Request $request, TenantConnections $c, string $provider)
    {
        $this->admin($request);
        abort_unless(in_array($provider, [TenantConnections::CALENDLY, TenantConnections::WHATSAPP], true), 404);
        $c->row($provider)?->delete();
        AuditLog::record($provider . '_disconnected', null, null, ['by' => $request->user()->email]);

        return redirect()->route('settings.connections')->with('success', ucfirst($provider) . ' was disconnected and its keys deleted.');
    }

    public function saveWhatsapp(Request $request, TenantConnections $c)
    {
        $this->admin($request);
        $tenant = app(TenantContext::class)->id();
        $i = $c->row(TenantConnections::WHATSAPP);
        $old = $i ? $i->getDecryptedCredentials() : [];
        $data = $request->validate([
            'appkey' => [$old ? 'nullable' : 'required', 'string', 'max:200'],
            'authkey' => [$old ? 'nullable' : 'required', 'string', 'max:200'],
            'chat_number' => ['required', 'regex:/^\+?[0-9 ()-]{8,20}$/'],
        ], ['chat_number.regex' => 'Write the number with its country code, for example 923001234567.']);

        $appkey = ($data['appkey'] ?? '') !== '' ? trim($data['appkey']) : (string) ($old['appkey'] ?? '');
        $authkey = ($data['authkey'] ?? '') !== '' ? trim($data['authkey']) : (string) ($old['authkey'] ?? '');
        if (TenantConnections::appkeyTaken($appkey, $tenant)) {
            // one number, one business: sharing a key would send this business's messages from someone else's number
            return back()->withInput($request->only('chat_number'))->withErrors(['appkey' => 'This app key is already used by another business. Use the key of your own WhatsApp number.']);
        }

        $token = (string) ($old['webhook_token'] ?? '') ?: TenantConnections::newWebhookToken();
        $i ??= new Integration(['provider' => TenantConnections::WHATSAPP, 'name' => 'WhatsApp']);
        $i->encrypted_credentials = ['appkey' => $appkey, 'authkey' => $authkey, 'webhook_token' => $token];
        $i->settings = ['chat_number' => preg_replace('/\D/', '', $data['chat_number']), 'webhook_hash' => hash('sha256', $token)];
        $i->is_active = true;
        $i->status = 'connected';
        $i->save();
        AuditLog::record('whatsapp_connected', $i, null, ['by' => $request->user()->email]);

        return redirect()->route('settings.connections')->with('success', 'WhatsApp saved. Now paste the webhook address into your EZIMK device so replies reach LeadPilot.');
    }
}
