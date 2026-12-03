@extends('layouts.app')
@section('title', 'Businesses')
@section('content')
@php
    $badge = ['active' => 'bg-success', 'trial' => 'bg-info text-dark', 'suspended' => 'bg-danger'];
@endphp
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h3 class="fw-bold mb-1"><i class="bi bi-buildings text-primary me-1"></i>Businesses</h3>
        <p class="text-muted small mb-0">Every business that uses LeadPilot. Each sees only its own leads, e-mails and settings. Billing is manual for now: set the plan and the date it is paid until.</p>
    </div>
    <button class="btn btn-primary btn-sm" data-bs-toggle="collapse" data-bs-target="#newTenant"><i class="bi bi-plus-lg me-1"></i>New business</button>
</div>

@if($errors->any())
    <div class="alert alert-danger py-2 small">{{ $errors->first() }}</div>
@endif

<div class="collapse {{ $errors->any() ? 'show' : '' }} mb-3" id="newTenant">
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
        <div class="form-text">The business starts in dry-run mode: nothing is e-mailed until its own mailbox is connected and it is switched on.</div>
    </form>
</div>

<div class="card shadow-sm">
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead class="table-light"><tr><th>Business</th><th>Status</th><th class="text-end">Users</th><th class="text-end">Leads</th><th class="text-end">E-mailed</th><th>Plan</th><th>Paid until</th><th></th></tr></thead>
            <tbody>
            @foreach($tenants as $t)
                <tr>
                    <td><div class="fw-semibold">{{ $t->name }}</div><div class="text-muted small">#{{ $t->id }} · {{ $t->owner_email ?: 'owner of this install' }}</div></td>
                    <td><span class="badge {{ $badge[$t->status] ?? 'bg-secondary' }}">{{ ucfirst($t->status) }}</span>@if($t->status === 'trial' && $t->trial_ends_at)<div class="text-muted small">ends {{ $t->trial_ends_at->format('d M') }}</div>@endif</td>
                    <td class="text-end">{{ number_format($users[$t->id] ?? 0) }}</td>
                    <td class="text-end">{{ number_format($leads[$t->id] ?? 0) }}</td>
                    <td class="text-end">{{ number_format($emailed[$t->id] ?? 0) }}</td>
                    <td colspan="3">
                        <form method="POST" action="{{ route('tenants.update', $t) }}" class="d-flex flex-wrap gap-1 align-items-center">
                            @csrf @method('PUT')
                            <select name="plan" class="form-select form-select-sm w-auto">@foreach($plans as $k => $v)<option value="{{ $k }}" @selected($t->plan === $k)>{{ $v }}</option>@endforeach</select>
                            <input type="date" name="paid_until" value="{{ $t->paid_until?->format('Y-m-d') }}" class="form-control form-control-sm w-auto">
                            <select name="status" class="form-select form-select-sm w-auto">@foreach(\App\Models\Tenant::STATUSES as $s)<option value="{{ $s }}" @selected($t->status === $s)>{{ ucfirst($s) }}</option>@endforeach</select>
                            <input type="hidden" name="notes" value="{{ $t->notes }}">
                            <button class="btn btn-outline-primary btn-sm">Save</button>
                        </form>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
@endsection
