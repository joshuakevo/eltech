@extends('layouts.app')
@section('title', $member->name . ' — Statement')
@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('groups.index') }}">Groups</a></li>
    <li class="breadcrumb-item"><a href="{{ route('groups.show', $group) }}">{{ $group->name }}</a></li>
    <li class="breadcrumb-item active">{{ $member->name }}</li>
@endsection
@section('content')

<div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-4">
    <div>
        <h4 class="fw-bold mb-0">{{ $member->name }}</h4>
        <div class="text-muted small">
            {{ $group->name }} &bull; {{ $group->group_number }}
            &bull; <span class="badge {{ $member->is_leader ? 'bg-primary' : 'bg-secondary' }}">{{ $member->is_leader ? 'Leader' : 'Member' }}</span>
        </div>
    </div>
    <div class="d-flex gap-2">
        <button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#feeModal">
            <i class="bi bi-cash-coin me-1"></i>Charge withdrawal fee
        </button>
        <a href="{{ route('groups.show', $group) }}" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i>Back to Group
        </a>
    </div>
</div>

{{-- A withdrawal fee on its own, e.g. one missed on an earlier withdrawal --}}
<div class="modal fade" id="feeModal" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" action="{{ route('groups.members.withdrawal-fee', [$group, $member]) }}" class="modal-content"
              onsubmit="return confirm('Charge a withdrawal fee of ' + Number(this.fee.value).toLocaleString() + ' to {{ addslashes($member->name) }}?')">
            @csrf
            <div class="modal-header"><h6 class="modal-title fw-bold">Charge withdrawal fee — {{ $member->name }}</h6><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                <p class="small text-muted">For a fee missed on an earlier withdrawal. Taken from the member's balance on the date chosen: DR group savings / CR 4006 Withdrawal Fee Income. Reverse the journal to take it back.</p>
                <div class="row g-2">
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Fee (UGX)</label>
                        <input type="number" name="fee" class="form-control" min="1" step="1" value="{{ app(\App\Services\GroupService::class)->withdrawalFee() + 0 }}" required>
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Date (of the withdrawal)</label>
                        <input type="date" name="transaction_date" class="form-control" max="{{ today()->toDateString() }}" required>
                    </div>
                    <div class="col-12">
                        <label class="form-label small fw-semibold">Note</label>
                        <input type="text" name="notes" class="form-control" maxlength="200" placeholder="e.g. on the 300,000 withdrawal of 11/09/2026">
                    </div>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-danger">Charge fee</button></div>
        </form>
    </div>
</div>

{{-- Summary cards (for the chosen period when From / To is set) --}}
@php $inPeriod = ($s['from'] || $s['to']) ? ' (period)' : ''; @endphp
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="stat-card text-center">
            <div class="text-muted small">{{ $s['to'] ? 'Balance at ' . \Carbon\Carbon::parse($s['to'])->format('d M Y') : 'Current Balance' }}</div>
            <div class="fw-bold fs-5 text-primary font-monospace">{{ number_format($s['closing'], 0) }}</div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="stat-card text-center">
            <div class="text-muted small">Total Deposited{{ $inPeriod }}</div>
            <div class="fw-bold fs-5 text-success font-monospace">{{ number_format($s['deposits'], 0) }}</div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="stat-card text-center">
            <div class="text-muted small">Total Withdrawn / Transferred{{ $inPeriod }}</div>
            <div class="fw-bold fs-5 text-danger font-monospace">{{ number_format($s['withdrawals'], 0) }}</div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="stat-card text-center">
            <div class="text-muted small">Interest Earned{{ $inPeriod }}</div>
            <div class="fw-bold fs-5 text-info font-monospace">{{ number_format($s['interest'], 0) }}</div>
        </div>
    </div>
</div>

{{-- Member details --}}
<div class="card mb-4">
    <div class="card-header fw-semibold py-2 small">Member Details</div>
    <div class="card-body py-2">
        <div class="row g-2 small">
            @if($member->phone)
            <div class="col-md-3"><span class="text-muted">Phone:</span> {{ $member->phone }}</div>
            @endif
            @if($member->email)
            <div class="col-md-3"><span class="text-muted">Email:</span> {{ $member->email }}</div>
            @endif
            @if($member->national_id)
            <div class="col-md-3"><span class="text-muted">National ID:</span> {{ $member->national_id }}</div>
            @endif
            <div class="col-md-3"><span class="text-muted">Status:</span>
                <span class="badge {{ $member->status === 'active' ? 'bg-success' : 'bg-secondary' }}">{{ ucfirst($member->status) }}</span>
            </div>
            <div class="col-md-3"><span class="text-muted">Portal:</span>
                @if($member->user_id)
                <span class="badge bg-success-subtle text-success">Active — {{ $member->user->email ?? '—' }}</span>
                @else
                <span class="text-muted">No portal account</span>
                @endif
            </div>
        </div>
    </div>
</div>

{{-- Statement: oldest first, opening balance, running balance (like a savings statement) --}}
<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <span class="fw-semibold"><i class="bi bi-clock-history me-1 text-muted"></i>Transaction History
            <span class="text-muted small fw-normal ms-1">{{ $s['rows']->count() }} record(s)</span></span>
        <form method="GET" class="d-flex align-items-center gap-2 flex-wrap">
            <label class="small text-muted mb-0">From</label>
            <input type="date" name="from" value="{{ $s['from'] }}" class="form-control form-control-sm" style="width:auto">
            <label class="small text-muted mb-0">To</label>
            <input type="date" name="to" value="{{ $s['to'] }}" class="form-control form-control-sm" style="width:auto">
            <button class="btn btn-sm btn-outline-primary">Show</button>
            @if($s['from'] || $s['to'])
                <a href="{{ route('groups.members.statement', [$group, $member]) }}" class="btn btn-sm btn-link">All</a>
            @endif
        </form>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-dark">
                <tr>
                    <th class="ps-3">Date</th>
                    <th>Type</th>
                    <th>Posting</th>
                    <th>Notes</th>
                    <th class="text-end">Money In</th>
                    <th class="text-end">Money Out</th>
                    <th class="text-end pe-3">Balance</th>
                </tr>
            </thead>
            <tbody>
            <tr class="table-light fw-semibold">
                <td class="ps-3 text-nowrap">{{ $s['from'] ? \Carbon\Carbon::parse($s['from'])->format('d M Y') : optional($s['rows']->first())->transaction_date?->format('d M Y') }}</td>
                <td colspan="5">Opening balance{{ $s['from'] ? '' : ' (brought forward)' }}</td>
                <td class="text-end font-monospace pe-3">{{ number_format($s['opening'], 0) }}</td>
            </tr>
            @forelse($s['rows'] as $tx)
            @php
                $isOut = $tx->is_out;
                $cls = match($tx->type) {
                    'deposit'      => 'bg-success',
                    'withdrawal'   => 'bg-danger',
                    'transfer_out' => 'bg-warning text-dark',
                    'interest'     => 'bg-primary',
                    default        => 'bg-secondary',
                };
            @endphp
            <tr>
                <td class="ps-3 text-nowrap">{{ $tx->transaction_date->format('d M Y') }}</td>
                <td><span class="badge {{ $cls }}">{{ $tx->type === 'transfer_out' ? 'Transfer Out' : ucfirst($tx->type) }}</span></td>
                <td class="text-muted small">{{ ucfirst(str_replace('_', ' ', $tx->posting_type ?? '—')) }}</td>
                <td class="text-muted small">{{ $tx->notes ?? '—' }}</td>
                <td class="text-end font-monospace text-success">{{ $isOut ? '' : number_format($tx->amount, 0) }}</td>
                <td class="text-end font-monospace text-danger">{{ $isOut ? number_format($tx->amount, 0) : '' }}</td>
                <td class="text-end font-monospace pe-3">{{ number_format($tx->running, 0) }}</td>
            </tr>
            @empty
            <tr><td colspan="7" class="text-center text-muted py-4">No transactions in this period.</td></tr>
            @endforelse
            </tbody>
            <tfoot class="table-light fw-semibold small">
                <tr>
                    <td colspan="4" class="ps-3">Closing balance{{ $s['to'] ? ' at ' . \Carbon\Carbon::parse($s['to'])->format('d M Y') : '' }}</td>
                    <td class="text-end font-monospace text-success">{{ number_format($s['deposits'] + $s['interest'], 0) }}</td>
                    <td class="text-end font-monospace text-danger">{{ number_format($s['withdrawals'], 0) }}</td>
                    <td class="text-end pe-3 text-primary font-monospace">{{ number_format($s['closing'], 0) }}</td>
                </tr>
            </tfoot>
        </table>
    </div>
</div>

@endsection
