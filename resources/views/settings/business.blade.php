@extends('layouts.app')
@section('title', 'Business profile')
@section('content')
<div class="mb-3">
    <h3 class="fw-bold mb-1"><i class="bi bi-building text-primary me-1"></i>Business profile</h3>
    <p class="text-muted small mb-0">Who is writing. This appears in every e-mail signature, website report, WhatsApp text and automatic answer of this business.</p>
</div>
@if($errors->any())<div class="alert alert-danger py-2 small">{{ $errors->first() }}</div>@endif
@if($missing)<div class="alert alert-warning py-2 small">Still missing: <strong>{{ implode(', ', $missing) }}</strong>. Nothing is e-mailed until these are filled in.</div>@endif
<form method="POST" action="{{ route('settings.business.update') }}" class="card shadow-sm" style="max-width:720px">
    @csrf
    <div class="card-body">
        <div class="mb-3"><label class="form-label small">Business name</label>
            <input name="name" value="{{ old('name', $own['name'] ?? $shown['name']) }}" class="form-control" placeholder="Acme Realty" required></div>
        <div class="mb-3"><label class="form-label small">Sender name <span class="text-muted">(the person prospects hear from)</span></label>
            <input name="sender_name" value="{{ old('sender_name', $own['sender_name'] ?? $shown['sender_name']) }}" class="form-control" placeholder="Ann" required></div>
        <div class="mb-1"><label class="form-label small">Website</label>
            <input type="url" name="website" value="{{ old('website', $own['website'] ?? $shown['website']) }}" class="form-control" placeholder="https://acme.com" required></div>
        <div class="form-text mb-0">Your booking link and phone number are set in Outreach Engine.@if($isFirst) Left empty, the first business uses the values on the server (.env).@endif</div>
    </div>
    <div class="card-footer bg-white"><button class="btn btn-primary btn-sm">Save</button></div>
</form>
@endsection
