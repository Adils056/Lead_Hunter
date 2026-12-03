<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Integration;
use App\Services\Mail\TenantMailbox;
use Illuminate\Http\Request;

/**
 * Settings → Mailbox: the e-mail account a business sends from and reads replies in. The first business uses the
 * install's own mailbox (.env); every other business connects its own SMTP + IMAP account here and must pass the test
 * before anything is sent in its name. Passwords are stored encrypted and never shown again.
 */
class MailboxController extends Controller
{
    protected function admin(Request $request): void
    {
        abort_unless($request->user()?->isAdmin(), 403);
    }

    public function show(Request $request, TenantMailbox $mailbox)
    {
        $this->admin($request);
        $i = $mailbox->integration();
        $s = $i ? ($i->settings ?? []) : [];
        $creds = $i ? $i->getDecryptedCredentials() : [];

        return view('settings.mailbox', [
            'own' => $mailbox->usesInstallMailbox(),
            'installFrom' => config('mail.from.address'),
            'integration' => $i,
            'v' => $s + ['smtp_username' => $creds['smtp_username'] ?? null, 'has_smtp_password' => !empty($creds['smtp_password']), 'has_imap_password' => !empty($creds['imap_password'])],
        ]);
    }

    public function update(Request $request, TenantMailbox $mailbox)
    {
        $this->admin($request);
        abort_if($mailbox->usesInstallMailbox(), 422, "The first business uses the install's own mailbox (.env).");
        $data = $request->validate([
            'from_name' => ['required', 'string', 'max:120'],
            'from_email' => ['required', 'email:rfc', 'max:255'],
            'smtp_host' => ['required', 'string', 'max:190'],
            'smtp_port' => ['required', 'integer'],
            'smtp_username' => ['required', 'string', 'max:255'],
            'smtp_password' => ['nullable', 'string', 'max:255'],
            'imap_host' => ['required', 'string', 'max:190'],
            'imap_port' => ['required', 'integer'],
            'imap_username' => ['nullable', 'string', 'max:255'],
            'imap_password' => ['nullable', 'string', 'max:255'],
        ]);
        if ($why = TenantMailbox::hostProblem($data['smtp_host'], (int) $data['smtp_port'], TenantMailbox::SMTP_PORTS)) {
            return back()->withInput($request->except('smtp_password', 'imap_password'))->withErrors(['smtp_host' => $why]);
        }
        if ($why = TenantMailbox::hostProblem($data['imap_host'], (int) $data['imap_port'], TenantMailbox::IMAP_PORTS)) {
            return back()->withInput($request->except('smtp_password', 'imap_password'))->withErrors(['imap_host' => $why]);
        }

        $i = $mailbox->integration() ?: new Integration(['provider' => TenantMailbox::PROVIDER, 'name' => 'Mailbox']);
        $old = $i->exists ? $i->getDecryptedCredentials() : [];
        $smtpPass = ($data['smtp_password'] ?? '') !== '' ? $data['smtp_password'] : ($old['smtp_password'] ?? '');
        if ($smtpPass === '') {
            return back()->withInput($request->except('smtp_password', 'imap_password'))->withErrors(['smtp_password' => 'Enter the mailbox password (Gmail: an App Password).']);
        }
        // a blank IMAP username / password means "the same as SMTP"
        $imapUser = trim((string) ($data['imap_username'] ?? '')) ?: $data['smtp_username'];
        $imapPass = ($data['imap_password'] ?? '') !== '' ? $data['imap_password'] : ($old['imap_password'] ?? $smtpPass);

        $i->settings = ['from_name' => $data['from_name'], 'from_email' => strtolower($data['from_email']), 'smtp_host' => strtolower(trim($data['smtp_host'])),
            'smtp_port' => (int) $data['smtp_port'], 'imap_host' => strtolower(trim($data['imap_host'])), 'imap_port' => (int) $data['imap_port'], 'imap_username' => $imapUser];
        $i->encrypted_credentials = ['smtp_username' => $data['smtp_username'], 'smtp_password' => $smtpPass, 'imap_password' => $imapPass];
        $i->is_active = true;
        $i->status = 'untested'; // any change must pass the test again before anything is sent
        $i->last_error = null;
        $i->save();
        AuditLog::record('mailbox_saved', $i, null, ['by' => $request->user()->email, 'smtp_host' => $data['smtp_host'], 'from' => $data['from_email']]);

        return redirect()->route('settings.mailbox')->with('success', 'Saved. Now press "Test connection": nothing is sent until the test passes.');
    }

    /** Logs in to SMTP and IMAP with the saved settings. Sends nothing and reads nothing. */
    public function test(Request $request, TenantMailbox $mailbox)
    {
        $this->admin($request);
        $i = $mailbox->integration();
        abort_unless($i, 422, 'Save the mailbox settings first.');

        $res = $mailbox->test(array_merge($i->settings ?? [], $i->getDecryptedCredentials()));
        $ok = $res['smtp'] === null && $res['imap'] === null;
        $i->forceFill(['status' => $ok ? 'verified' : 'failed', 'last_tested_at' => now(),
            'last_error' => $ok ? null : trim(($res['smtp'] ? 'Sending: ' . $res['smtp'] . ' ' : '') . ($res['imap'] ? 'Replies: ' . $res['imap'] : ''))])->save();
        AuditLog::record('mailbox_tested', $i, null, ['ok' => $ok, 'by' => $request->user()->email]);

        return $ok
            ? redirect()->route('settings.mailbox')->with('success', 'Both connections work. This business can now send and read replies. Sending still starts in dry-run: switch it on in Outreach Engine when you are ready.')
            : redirect()->route('settings.mailbox')->withErrors(['test' => $i->last_error]);
    }
}
