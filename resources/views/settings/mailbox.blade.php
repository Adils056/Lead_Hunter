@extends('layouts.app')
@section('title', 'Mailbox')
@section('content')
@php
    $status = $integration?->status;
    $badge = ['verified' => ['Connected and tested', 'bg-success'], 'failed' => ['Test failed', 'bg-danger'], 'untested' => ['Saved, not tested yet', 'bg-warning text-dark']];
@endphp
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h3 class="fw-bold mb-1"><i class="bi bi-envelope-at text-primary me-1"></i>Mailbox</h3>
        <p class="text-muted small mb-0">The e-mail account this business sends from and reads replies in. Prospects see this address, and replies land in this inbox.</p>
    </div>
    @unless($own)
        @if($status && isset($badge[$status]))<span class="badge {{ $badge[$status][1] }} py-2 px-3">{{ $badge[$status][0] }}</span>
        @else<span class="badge bg-secondary py-2 px-3">Not connected</span>@endif
    @endunless
</div>

@if($errors->has('test'))<div class="alert alert-danger py-2 small"><strong>Test failed.</strong> {{ $errors->first('test') }}</div>
@elseif($errors->any())<div class="alert alert-danger py-2 small">{{ $errors->first() }}</div>@endif

@if($own)
    <div class="card shadow-sm"><div class="card-body">
        <p class="mb-1">This business uses the <strong>install's own mailbox</strong>: <code>{{ $installFrom }}</code>.</p>
        <p class="text-muted small mb-0">It is set on the server (.env), not here.</p>
    </div></div>
@else
<form method="POST" action="{{ route('settings.mailbox.update') }}" class="card shadow-sm mb-3">
    @csrf
    <div class="card-body">
        <div class="row g-2 mb-3">
            <div class="col-md-4"><label class="form-label small">Quick fill</label>
                <select id="preset" class="form-select form-select-sm">
                    <option value="">Choose your provider…</option>
                    <option value="gmail">Gmail / Google Workspace</option>
                    <option value="outlook">Outlook / Microsoft 365</option>
                    <option value="other">Other (cPanel, own domain)</option>
                </select></div>
            <div class="col-md-8 small text-muted d-flex align-items-end">Gmail needs an <strong>App Password</strong> (Google Account → Security → 2-Step Verification → App passwords), not your normal password.</div>
        </div>

        <h6 class="fw-bold">Who the e-mails come from</h6>
        <div class="row g-2 mb-3">
            <div class="col-md-5"><label class="form-label small">Sender name</label><input name="from_name" value="{{ old('from_name', $v['from_name'] ?? '') }}" class="form-control form-control-sm" placeholder="Ann at Acme Realty" required></div>
            <div class="col-md-7"><label class="form-label small">Sender e-mail address</label><input type="email" name="from_email" value="{{ old('from_email', $v['from_email'] ?? '') }}" class="form-control form-control-sm" placeholder="ann@acme.com" required></div>
        </div>

        <h6 class="fw-bold">Sending (SMTP)</h6>
        <div class="row g-2 mb-3">
            <div class="col-md-5"><label class="form-label small">Server</label><input id="smtp_host" name="smtp_host" value="{{ old('smtp_host', $v['smtp_host'] ?? '') }}" class="form-control form-control-sm" placeholder="smtp.gmail.com" required></div>
            <div class="col-md-2"><label class="form-label small">Port</label><input id="smtp_port" name="smtp_port" value="{{ old('smtp_port', $v['smtp_port'] ?? 587) }}" class="form-control form-control-sm" required></div>
            <div class="col-md-5"><label class="form-label small">Username</label><input name="smtp_username" value="{{ old('smtp_username', $v['smtp_username'] ?? '') }}" class="form-control form-control-sm" autocomplete="off" required></div>
            <div class="col-md-6"><label class="form-label small">Password @if($v['has_smtp_password'])<span class="text-muted">(saved; leave empty to keep it)</span>@endif</label>
                <input type="password" name="smtp_password" class="form-control form-control-sm" autocomplete="new-password" @required(!$v['has_smtp_password'])></div>
        </div>

        <h6 class="fw-bold">Reading replies (IMAP)</h6>
        <div class="row g-2 mb-2">
            <div class="col-md-5"><label class="form-label small">Server</label><input id="imap_host" name="imap_host" value="{{ old('imap_host', $v['imap_host'] ?? '') }}" class="form-control form-control-sm" placeholder="imap.gmail.com" required></div>
            <div class="col-md-2"><label class="form-label small">Port</label><input id="imap_port" name="imap_port" value="{{ old('imap_port', $v['imap_port'] ?? 993) }}" class="form-control form-control-sm" required></div>
            <div class="col-md-5"><label class="form-label small">Username <span class="text-muted">(empty = same as above)</span></label><input name="imap_username" value="{{ old('imap_username', $v['imap_username'] ?? '') }}" class="form-control form-control-sm" autocomplete="off"></div>
            <div class="col-md-6"><label class="form-label small">Password <span class="text-muted">(empty = same as above{{ $v['has_imap_password'] ? ', or keep the saved one' : '' }})</span></label>
                <input type="password" name="imap_password" class="form-control form-control-sm" autocomplete="new-password"></div>
        </div>
        <div class="form-text">LeadPilot reads this inbox only to find replies and bounces to e-mails it sent. Passwords are stored encrypted and are never shown again.</div>
    </div>
    <div class="card-footer bg-white d-flex flex-wrap gap-2"><button class="btn btn-primary btn-sm">Save</button></div>
</form>

@if($integration)
<form method="POST" action="{{ route('settings.mailbox.test') }}" class="card shadow-sm">
    @csrf
    <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-2">
        <div>
            <div class="fw-semibold">Test connection</div>
            <div class="small text-muted">Logs in to both servers. It sends nothing and reads nothing.@if($integration->last_tested_at) Last tested {{ $integration->last_tested_at->diffForHumans() }}.@endif</div>
            @if($status === 'failed' && $integration->last_error)<div class="small text-danger mt-1">{{ $integration->last_error }}</div>@endif
        </div>
        <button class="btn btn-success btn-sm">Test connection</button>
    </div>
</form>
@endif

<script>
document.getElementById('preset')?.addEventListener('change', function () {
    const p = {gmail: ['smtp.gmail.com', 587, 'imap.gmail.com', 993], outlook: ['smtp.office365.com', 587, 'outlook.office365.com', 993]}[this.value];
    if (!p) return;
    document.getElementById('smtp_host').value = p[0]; document.getElementById('smtp_port').value = p[1];
    document.getElementById('imap_host').value = p[2]; document.getElementById('imap_port').value = p[3];
});
</script>
@endif
@endsection
