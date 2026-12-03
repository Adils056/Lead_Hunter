@extends('layouts.app')
@section('title', 'What you sell')
@section('content')
@php $custom = $mode === 'custom'; @endphp
<div class="mb-3">
    <h3 class="fw-bold mb-1"><i class="bi bi-bag-check text-primary me-1"></i>What you sell</h3>
    <p class="text-muted small mb-0">Every e-mail opens with one true thing about the prospect and offers one thing that fits. Here you say what that thing is.</p>
</div>
@if($errors->any())<div class="alert alert-danger py-2 small">{{ $errors->first() }}</div>@endif

<div class="row g-3 mb-3">
    @foreach([['web', 'I sell websites, software or digital marketing', 'Use the built-in offers. They are matched to what the website check finds on each prospect (not mobile-friendly, slow, no enquiry button ...).'], ['custom', 'I sell something else', 'Write your own offers. A prospect is matched when it is listed as the kind of business your offer fits (for example a dental clinic in Lahore). Website findings are not used.']] as [$key, $title, $text])
        <div class="col-md-6">
            <form method="POST" action="{{ route('settings.offers.mode') }}" class="h-100">@csrf
                <input type="hidden" name="mode" value="{{ $key }}">
                <div class="card h-100 {{ $chosen && $mode === $key ? 'border-primary border-2' : '' }}">
                    <div class="card-body">
                        <div class="fw-bold">{{ $title }} @if($chosen && $mode === $key)<span class="badge bg-primary">in use</span>@endif</div>
                        <p class="small text-muted mt-1 mb-2">{{ $text }}</p>
                        <button class="btn btn-sm {{ $chosen && $mode === $key ? 'btn-outline-secondary' : 'btn-primary' }}" @disabled($chosen && $mode === $key)>{{ $chosen && $mode === $key ? 'Selected' : 'Choose this' }}</button>
                    </div>
                </div>
            </form>
        </div>
    @endforeach
</div>

@unless($custom)
    <div class="card shadow-sm"><div class="card-body small"><strong>Built-in offers:</strong> {{ $builtIn->implode(', ') }}.</div></div>
@else
    <div class="card shadow-sm mb-3">
        <div class="card-header bg-white fw-bold">Add an offer</div>
        <form method="POST" action="{{ route('settings.offers.store') }}" class="card-body">@csrf
            @include('settings._offer_fields', ['o' => null, 'signals' => $signals])
            <button class="btn btn-success btn-sm mt-2">Add offer</button>
        </form>
    </div>

    @forelse($offers as $o)
        <div class="card shadow-sm mb-2 {{ $o->is_active ? '' : 'opacity-50' }}">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div>
                        <div class="fw-bold">{{ $o->label }} @unless($o->is_active)<span class="badge bg-secondary">off</span>@endunless</div>
                        <div class="small">We help businesses like yours with <em>{{ $o->pitch }}</em>.</div>
                        <div class="small text-muted">Fits: {{ $o->industries ? implode(', ', $o->industries) : 'every kind of business' }}@if($o->triggers) · also when: {{ collect($o->triggers)->map(fn ($t) => strtolower($signals[$t] ?? $t))->implode(', ') }}@endif</div>
                    </div>
                    <div class="d-flex gap-1">
                        <form method="POST" action="{{ route('settings.offers.update', $o) }}">@csrf @method('PUT')<input type="hidden" name="toggle" value="1"><button class="btn btn-outline-secondary btn-sm">{{ $o->is_active ? 'Switch off' : 'Switch on' }}</button></form>
                        <button class="btn btn-outline-primary btn-sm" data-bs-toggle="collapse" data-bs-target="#edit{{ $o->id }}">Edit</button>
                        <form method="POST" action="{{ route('settings.offers.destroy', $o) }}" onsubmit="return confirm('Remove this offer?')">@csrf @method('DELETE')<button class="btn btn-outline-danger btn-sm"><i class="bi bi-trash"></i></button></form>
                    </div>
                </div>
                <div class="collapse mt-2" id="edit{{ $o->id }}">
                    <form method="POST" action="{{ route('settings.offers.update', $o) }}">@csrf @method('PUT')
                        @include('settings._offer_fields', ['o' => $o, 'signals' => $signals])
                        <button class="btn btn-primary btn-sm mt-2">Save</button>
                    </form>
                </div>
            </div>
        </div>
    @empty
        <div class="alert alert-warning small">No offers yet. Add one: until you do, no e-mail can be written.</div>
    @endforelse
@endunless
@endsection
