@extends('layouts.app')
@section('title', 'Businesses')
@section('content')
@php
    $badge = ['active' => 'bg-success', 'trial' => 'bg-info text-dark', 'suspended' => 'bg-danger'];
    $sum = fn ($rows) => collect($rows)->sum();
    $beatAge = $system['beat'] ? $system['beat']->diffInMinutes(now()) : null;
@endphp
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h3 class="fw-bold mb-1"><i class="bi bi-buildings text-primary me-1"></i>Businesses <span class="badge bg-dark fs-6 align-middle">Super admin</span></h3>
        <p class="text-muted small mb-0">The whole software at a glance. Each business sees only its own leads, e-mails and people. Open a business to work inside it as its admin.</p>
    </div>
    <button class="btn btn-primary btn-sm" data-bs-toggle="collapse" data-bs-target="#newTenant"><i class="bi bi-plus-lg me-1"></i>New business</button>
</div>

@if($errors->any())
    <div class="alert alert-danger py-2 small">{{ $errors->first() }}</div>
@endif

<div class="row g-3 mb-3">
    @foreach([
        ['Businesses', $tenants->count(), 'bi-buildings', null],
        ['People', $sum($users), 'bi-people', null],
        ['Leads', $sum($leads), 'bi-bullseye', null],
        ['E-mails sent (7 days)', $sum($sent7), 'bi-send', null],
        ['Replies (7 days)', $sum($replies7), 'bi-reply', null],
    ] as [$label, $value, $icon])
        <div class="col-6 col-md"><div class="card shadow-sm h-100"><div class="card-body py-2"><div class="text-muted small"><i class="bi {{ $icon }} me-1"></i>{{ $label }}</div><div class="fs-4 fw-bold">{{ number_format($value) }}</div></div></div></div>
    @endforeach
    <div class="col-12 col-md">
        <div class="card shadow-sm h-100"><div class="card-body py-2">
            <div class="text-muted small"><i class="bi bi-heart-pulse me-1"></i>System</div>
            <div class="small">
                Scheduler:
                @if($beatAge === null) <span class="text-danger fw-semibold">no beat yet</span>
                @elseif($beatAge <= 5) <span class="text-success fw-semibold">running</span>
                @else <span class="text-danger fw-semibold">stopped {{ $system['beat']->diffForHumans() }}</span> @endif
            </div>
            <div class="small">Failed jobs: <strong class="{{ $system['failed_jobs'] ? 'text-danger' : '' }}">{{ $system['failed_jobs'] }}</strong> · Waiting: <strong>{{ $system['queued_jobs'] }}</strong></div>
        </div></div>
    </div>
</div>

<div class="collapse {{ $errors->any() && old('owner_email') ? 'show' : '' }} mb-3" id="newTenant">
    <form method="POST" action="{{ route('tenants.store') }}" class="card card-body shadow-sm">
        @csrf
        <div class="row g-2">
            <div class="col-md-4"><label class="form-label small">Business name</label><input name="name" value="{{ old('name') }}" class="form-control form-control-sm" required></div>
            <div class="col-md-2"><label class="form-label small">Plan</label>
                <select name="plan" class="form-select form-select-sm">@foreach($plans as $k => $v)<option value="{{ $k }}" @selected(old('plan', 'trial') === $k)>{{ $v }}</option>@endforeach</select></div>
            <div class="col-md-6"></div>
            <div class="col-md-3"><label class="form-label small">Admin name</label><input name="owner_name" value="{{ old('owner_name') }}" class="form-control form-control-sm" required></div>
            <div class="col-md-4"><label class="form-label small">Admin e-mail</label><input type="email" name="owner_email" value="{{ old('owner_email') }}" class="form-control form-control-sm" required></div>
            <div class="col-md-3"><label class="form-label small">First password</label><input type="password" name="owner_password" class="form-control form-control-sm" autocomplete="new-password" required></div>
            <div class="col-md-2 d-flex align-items-end"><button class="btn btn-success btn-sm w-100">Create</button></div>
        </div>
        <div class="form-text">The business starts in dry-run mode: nothing is e-mailed until its own mailbox is connected and it is switched on. Its admin adds the rest of its people.</div>
    </form>
</div>

<div class="card shadow-sm">
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead class="table-light"><tr><th>Business</th><th>Status</th><th class="text-end">People</th><th class="text-end">Leads</th><th class="text-end">E-mailed</th><th class="text-end">Sent 7d</th><th class="text-end">Replies 7d</th><th>Last login</th><th>Plan &amp; billing</th><th></th></tr></thead>
            <tbody>
            @foreach($tenants as $t)
                <tr class="{{ $acting === $t->id ? 'table-primary' : '' }}">
                    <td><div class="fw-semibold">{{ $t->name }}</div><div class="text-muted small">#{{ $t->id }} · {{ $t->owner_email ?: 'owner of this install' }}</div></td>
                    <td><span class="badge {{ $badge[$t->status] ?? 'bg-secondary' }}">{{ ucfirst($t->status) }}</span>@if($t->status === 'trial' && $t->trial_ends_at)<div class="text-muted small">ends {{ $t->trial_ends_at->format('d M') }}</div>@endif</td>
                    <td class="text-end">{{ number_format($users[$t->id] ?? 0) }}</td>
                    <td class="text-end">{{ number_format($leads[$t->id] ?? 0) }}</td>
                    <td class="text-end">{{ number_format($emailed[$t->id] ?? 0) }}</td>
                    <td class="text-end">{{ number_format($sent7[$t->id] ?? 0) }}</td>
                    <td class="text-end">{{ number_format($replies7[$t->id] ?? 0) }}</td>
                    <td class="small">{{ ($lastLogin[$t->id] ?? null) ? \Illuminate\Support\Carbon::parse($lastLogin[$t->id])->diffForHumans() : 'never' }}</td>
                    <td>
                        <form method="POST" action="{{ route('tenants.update', $t) }}" class="d-flex flex-wrap gap-1 align-items-center">
                            @csrf @method('PUT')
                            <select name="plan" class="form-select form-select-sm w-auto">@foreach($plans as $k => $v)<option value="{{ $k }}" @selected($t->plan === $k)>{{ $v }}</option>@endforeach</select>
                            <input type="date" name="paid_until" value="{{ $t->paid_until?->format('Y-m-d') }}" class="form-control form-control-sm w-auto" title="Paid until">
                            <select name="status" class="form-select form-select-sm w-auto">@foreach(\App\Models\Tenant::STATUSES as $s)<option value="{{ $s }}" @selected($t->status === $s)>{{ ucfirst($s) }}</option>@endforeach</select>
                            <input type="hidden" name="notes" value="{{ $t->notes }}">
                            <button class="btn btn-outline-primary btn-sm">Save</button>
                        </form>
                    </td>
                    <td class="text-end text-nowrap">
                        <form method="POST" action="{{ route('tenants.enter', $t) }}" class="d-inline">@csrf<button class="btn btn-primary btn-sm" title="Work inside this business as its admin"><i class="bi bi-box-arrow-in-right me-1"></i>Open</button></form>
                        @if($t->id !== (int) config('tenancy.default_id', 1))
                            <button class="btn btn-outline-danger btn-sm" data-bs-toggle="modal" data-bs-target="#remove{{ $t->id }}" title="Remove this business and all its data"><i class="bi bi-trash"></i></button>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>

@foreach($tenants as $t)
    @if($t->id !== (int) config('tenancy.default_id', 1))
    <div class="modal fade" id="remove{{ $t->id }}" tabindex="-1"><div class="modal-dialog"><form method="POST" action="{{ route('tenants.destroy', $t) }}" class="modal-content">
        @csrf @method('DELETE')
        <div class="modal-header"><h5 class="modal-title text-danger">Remove {{ $t->name }}?</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
        <div class="modal-body">
            <p class="small mb-2">This deletes the business, its {{ number_format($users[$t->id] ?? 0) }} people and its {{ number_format($leads[$t->id] ?? 0) }} leads, e-mails, replies and settings. <strong>It cannot be undone.</strong> Nothing of any other business is touched.</p>
            @if($t->status !== 'suspended')<div class="alert alert-warning py-2 small">Suspend it first (set Status to Suspended and Save). Only a suspended business can be removed.</div>@endif
            <label class="form-label small">Type the business name to confirm: <strong>{{ $t->name }}</strong></label>
            <input name="confirm_name" class="form-control" autocomplete="off">
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-danger" @disabled($t->status !== 'suspended')>Remove for good</button></div>
    </form></div></div>
    @endif
@endforeach
@endsection
