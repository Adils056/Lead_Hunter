@extends('layouts.app')
@section('title', 'Connections')
@section('content')
<div class="mb-3">
    <h3 class="fw-bold mb-1"><i class="bi bi-plug text-primary me-1"></i>Connections</h3>
    <p class="text-muted small mb-0">Your own Calendly and WhatsApp. Keys are stored encrypted and never shown again. Both are optional.</p>
</div>
@if($errors->has('calendly'))<div class="alert alert-danger py-2 small">{{ $errors->first('calendly') }}</div>
@elseif($errors->any())<div class="alert alert-danger py-2 small">{{ $errors->first() }}</div>@endif

<div class="card shadow-sm mb-3">
    <div class="card-header bg-white d-flex justify-content-between align-items-center">
        <span class="fw-bold"><i class="bi bi-calendar-check me-1"></i>Calendly</span>
        @if($cal && $cal->status === 'verified')<span class="badge bg-success">Connected {{ !empty($cal->settings['name']) ? 'as ' . $cal->settings['name'] : '' }}</span>@else<span class="badge bg-secondary">Not connected</span>@endif
    </div>
    <form method="POST" action="{{ route('settings.connections.calendly') }}" class="card-body">@csrf
        <p class="small text-muted">When someone books a time, LeadPilot records the meeting, moves the lead to "meeting booked" and stops its follow-ups. In Calendly: Integrations → API &amp; Webhooks → Personal access token.</p>
        <div class="input-group input-group-sm" style="max-width:620px">
            <input type="password" name="token" class="form-control" placeholder="{{ $cal ? 'Paste a new token to replace it' : 'Personal access token' }}" autocomplete="new-password" required>
            <button class="btn btn-primary">{{ $cal ? 'Replace and test' : 'Connect and test' }}</button>
        </div>
    </form>
    @if($cal)<div class="card-footer bg-white"><form method="POST" action="{{ route('settings.connections.disconnect', 'calendly') }}" onsubmit="return confirm('Disconnect Calendly and delete its token?')">@csrf @method('DELETE')<button class="btn btn-outline-danger btn-sm">Disconnect</button></form></div>@endif
</div>

<div class="card shadow-sm">
    <div class="card-header bg-white d-flex justify-content-between align-items-center">
        <span class="fw-bold"><i class="bi bi-whatsapp me-1"></i>WhatsApp (EZIMK)</span>
        @if($wa)<span class="badge bg-success">Saved</span>@else<span class="badge bg-secondary">Not connected</span>@endif
    </div>
    <form method="POST" action="{{ route('settings.connections.whatsapp') }}" class="card-body">@csrf
        <p class="small text-muted mb-2">Use <strong>your own</strong> WhatsApp number's EZIMK keys. It answers people who <strong>write to you first</strong> (the "Chat with us on WhatsApp" link in your e-mails and reports). LeadPilot never sends a first WhatsApp message to a stranger for you: that is what gets a number banned.</p>
        <div class="row g-2">
            <div class="col-md-4"><label class="form-label small">App key @if($hasAppkey)<span class="text-muted">(saved; leave empty to keep)</span>@endif</label><input type="password" name="appkey" class="form-control form-control-sm" autocomplete="new-password" @required(!$wa)></div>
            <div class="col-md-4"><label class="form-label small">Auth key @if($hasAppkey)<span class="text-muted">(saved; leave empty to keep)</span>@endif</label><input type="password" name="authkey" class="form-control form-control-sm" autocomplete="new-password" @required(!$wa)></div>
            <div class="col-md-4"><label class="form-label small">Your WhatsApp number (with country code)</label><input name="chat_number" value="{{ old('chat_number', $waSettings['chat_number'] ?? '') }}" class="form-control form-control-sm" placeholder="923001234567" required></div>
        </div>
        <button class="btn btn-primary btn-sm mt-2">Save WhatsApp</button>
    </form>
    @if($webhookUrl)
        <div class="card-body border-top">
            <div class="fw-semibold small">Webhook address</div>
            <p class="small text-muted mb-1">In your EZIMK device settings, paste this as the Webhook Url, so replies reach LeadPilot. Keep it private: whoever has it can post messages to you.</p>
            <input class="form-control form-control-sm" readonly value="{{ $webhookUrl }}" onclick="this.select()">
        </div>
        <div class="card-footer bg-white"><form method="POST" action="{{ route('settings.connections.disconnect', 'whatsapp') }}" onsubmit="return confirm('Disconnect WhatsApp and delete its keys?')">@csrf @method('DELETE')<button class="btn btn-outline-danger btn-sm">Disconnect</button></form></div>
    @endif
</div>
@endsection
