@extends('layouts.app')
@section('title', $loan->loan_number)
@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('loans.index') }}">Loans</a></li>
    <li class="breadcrumb-item active">{{ $loan->loan_number }}</li>
@endsection
@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h4 class="fw-bold mb-0">{{ $loan->loan_number }}</h4>
        <span class="text-muted">{{ $loan->client->name }} &bull; {{ $loan->product->name }}</span>
    </div>
    <div class="d-flex gap-2">
        @can('disburse loans')
        @if($loan->status === 'pending')
            <button class="btn btn-success btn-sm" data-bs-toggle="modal" data-bs-target="#disburseModal">
                <i class="bi bi-send me-1"></i>Disburse Loan
            </button>
        @endif
        @endcan
        @can('create loans')
        @if($loan->status === 'pending')
            <button class="btn btn-outline-danger btn-sm" data-bs-toggle="modal" data-bs-target="#deleteLoanModal">
                <i class="bi bi-trash me-1"></i>Delete
            </button>
        @endif
        @endcan
        @can('repay loans')
        @if($loan->acceptsRepayment())
            <a href="{{ route('loans.repay-form', $loan) }}" class="btn btn-success btn-sm"><i class="bi bi-cash"></i> {{ $loan->status === 'closed' ? 'Collect Penalty' : ($loan->isLockedUp() ? 'Record Recovery' : 'Record Repayment') }}</a>
        @endif
        @endcan
        @if($loan->status === 'active')
            <a href="{{ route('loans.schedule', $loan) }}" class="btn btn-outline-secondary btn-sm"><i class="bi bi-calendar3"></i> Schedule</a>
        @endif
        @can('correct loans')
        @if(in_array($loan->status, ['active', 'defaulted', 'closed']))
            <button type="button" class="btn btn-outline-warning btn-sm" data-bs-toggle="modal" data-bs-target="#correctLoanModal"><i class="bi bi-wrench-adjustable"></i> Correct Balance</button>
        @endif
        @if(in_array($loan->status, ['active', 'defaulted', 'closed']))
            <button type="button" class="btn btn-outline-danger btn-sm" data-bs-toggle="modal" data-bs-target="#penaltyBfModal"><i class="bi bi-exclamation-octagon"></i> Penalty b/f{{ $loan->penalty_bf_imported !== null ? ': ' . number_format($loan->penalty_bf_imported, 0) : '' }}</button>
        @endif
        @if(in_array($loan->status, ['active', 'defaulted']) && !$loan->isLockedUp() && $currentPenalty - (float) $loan->penalty_brought_forward > 0.005)
            <button type="button" class="btn btn-outline-danger btn-sm" data-bs-toggle="modal" data-bs-target="#penaltyWaiveModal"><i class="bi bi-eraser"></i> Waive penalty</button>
        @endif
        @if($loan->isLockedUp() && $loan->status === 'defaulted')
            <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#lockedUpInterestModal"><i class="bi bi-percent"></i> Charge interest</button>
            <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#activateLoanModal"><i class="bi bi-arrow-repeat"></i> Move to active loans</button>
        @endif
        @endcan
        @can('write off loans')
        @if($loan->isLockedUp() && $loan->status === 'defaulted')
            <button type="button" class="btn btn-danger btn-sm" data-bs-toggle="modal" data-bs-target="#writeOffLoanModal"><i class="bi bi-x-octagon"></i> Write off</button>
        @endif
        @endcan
        @can('disburse loans')
        @if(!$loan->isLockedUp() && in_array($loan->status, ['active', 'defaulted']))
            <button type="button" class="btn btn-outline-success btn-sm" data-bs-toggle="modal" data-bs-target="#topUpLoanModal"><i class="bi bi-plus-circle"></i> Top up loan</button>
        @endif
        @endcan
        @can('initiate loan lockup')
        @if(!$loan->isLockedUp() && in_array($loan->status, ['active', 'defaulted']) && !\App\Models\LoanLockup::where('loan_id', $loan->id)->where('status', 'pending')->exists())
            <button type="button" class="btn btn-outline-danger btn-sm" data-bs-toggle="modal" data-bs-target="#lockupLoanModal"><i class="bi bi-lock"></i> Lock up loan</button>
        @endif
        @endcan
        <div class="dropdown">
            <button class="btn btn-outline-primary btn-sm dropdown-toggle" data-bs-toggle="dropdown">
                <i class="bi bi-download me-1"></i> Export
            </button>
            <ul class="dropdown-menu dropdown-menu-end">
                <li><a class="dropdown-item" href="{{ route('loans.statement', $loan) }}"><i class="bi bi-file-earmark-text me-2 text-primary"></i>View Loan Statement</a></li>
                <li><a class="dropdown-item" href="{{ route('loans.statement-pdf', $loan) }}" target="_blank"><i class="bi bi-file-earmark-pdf me-2 text-danger"></i>Loan Statement (PDF)</a></li>
                <li><a class="dropdown-item" href="{{ route('loans.schedule-pdf', $loan) }}" target="_blank"><i class="bi bi-file-earmark-pdf me-2 text-danger"></i>Repayment Schedule (PDF)</a></li>
            </ul>
        </div>
    </div>
</div>

@php $writeOff = $loan->status === 'written_off' ? \App\Models\LoanWriteOff::with('createdBy', 'recoveries.paymentAccount', 'recoveries.savingsAccount', 'recoveries.createdBy')->where('loan_id', $loan->id)->where('status', 'applied')->latest('id')->first() : null; @endphp
@if($writeOff)
<div class="alert alert-danger d-flex justify-content-between align-items-center flex-wrap gap-2">
    <div><i class="bi bi-x-octagon me-1"></i><b>Written off</b> on {{ $writeOff->writeoff_date->format('d M Y') }}
        — principal {{ number_format($writeOff->principal, 2) }}, interest {{ number_format($writeOff->interest, 2) }}@if($writeOff->penalty > 0), penalty b/f {{ number_format($writeOff->penalty, 2) }}@endif.
        <span class="text-muted">{{ $writeOff->reason }}@if($writeOff->createdBy) · by {{ $writeOff->createdBy->name }}@endif</span>
        @if($writeOff->transaction_id) · <a href="{{ route('transactions.show', $writeOff->transaction_id) }}">journal</a>@endif
    </div>
    <div class="d-flex gap-2">
    @can('repay loans')
        <button type="button" class="btn btn-sm btn-success" data-bs-toggle="modal" data-bs-target="#badDebtRecoveryModal"><i class="bi bi-arrow-down-circle me-1"></i>Record bad debt recovery</button>
    @endcan
    @can('write off loans')
    @if($writeOff->recoveries->isEmpty())
    <form method="POST" action="{{ route('loans.write-off.undo', [$loan, $writeOff]) }}" onsubmit="return confirm('Undo this write-off? The journal is reversed and the loan goes back to Locked-Up Loans with its balances.')">
        @csrf
        <button class="btn btn-sm btn-outline-danger"><i class="bi bi-arrow-counterclockwise me-1"></i>Undo write-off</button>
    </form>
    @endif
    @endcan
    </div>
</div>
@if($writeOff->recoveries->isNotEmpty())
<div class="card mb-3">
    <div class="card-header fw-semibold d-flex justify-content-between"><span><i class="bi bi-arrow-down-circle me-1 text-success"></i>Bad debts recovered</span>
        <span class="small text-muted">{{ number_format($writeOff->recoveries->sum('amount'), 2) }} of {{ number_format($writeOff->total(), 2) }}</span></div>
    <div class="table-responsive">
        <table class="table table-sm small mb-0 align-middle">
            <thead class="table-light"><tr><th class="ps-3">Date</th><th>From</th><th class="text-end">Amount</th><th>Notes</th><th>By</th><th class="pe-3"></th></tr></thead>
            <tbody>
            @foreach($writeOff->recoveries as $r)
                <tr>
                    <td class="ps-3">{{ $r->recovery_date->format('d M Y') }}</td>
                    <td>{{ $r->source === 'savings' ? 'Savings ' . ($r->savingsAccount->account_number ?? '') : (($r->paymentAccount->account_code ?? '') . ' ' . ($r->paymentAccount->account_name ?? '')) }}</td>
                    <td class="text-end fw-semibold">{{ number_format($r->amount, 2) }}</td>
                    <td>{{ $r->notes }}</td>
                    <td>{{ $r->createdBy->name ?? '' }}</td>
                    <td class="pe-3 text-end text-nowrap">
                        @if($r->transaction_id)<a href="{{ route('transactions.show', $r->transaction_id) }}" class="btn btn-sm btn-outline-secondary py-0">Journal</a>@endif
                        @can('correct loans')
                        <form method="POST" action="{{ route('loans.bad-debt-recover.undo', [$loan, $r]) }}" class="d-inline" onsubmit="return confirm('Undo this recovery of {{ number_format($r->amount, 2) }}? The journal is reversed{{ $r->source === 'savings' ? ' and the money goes back to savings' : '' }}.')">
                            @csrf @method('DELETE')
                            <button class="btn btn-sm btn-outline-danger py-0">Undo</button>
                        </form>
                        @endcan
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif
@can('repay loans')
    @include('loans._bad-debt-recovery')
@endcan
@endif

<div class="row g-3 mb-4">
    <div class="col-md-4">
        <div class="card h-100">
            <div class="card-body">
                <h6 class="text-muted mb-3">Loan Details</h6>
                <dl class="row mb-0 small">
                    <dt class="col-6 fw-normal text-muted">Principal</dt><dd class="col-6 fw-semibold">{{ number_format($loan->principal, $dp) }}</dd>
                    <dt class="col-6 fw-normal text-muted">Rate</dt><dd class="col-6">{{ $loan->interest_rate }}% ({{ ucfirst($loan->interest_method) }})</dd>
                    <dt class="col-6 fw-normal text-muted">Term</dt><dd class="col-6">{{ $loan->term_months }} months</dd>
                    <dt class="col-6 fw-normal text-muted">Disbursed</dt><dd class="col-6">{{ $loan->disbursement_date?->format('d M Y') ?? '—' }}</dd>
                    <dt class="col-6 fw-normal text-muted">Maturity</dt><dd class="col-6">{{ $loan->maturity_date?->format('d M Y') ?? '—' }}</dd>
                    <dt class="col-6 fw-normal text-muted">Status</dt>
                    <dd class="col-6"><span class="badge badge-status-{{ $loan->status }}">{{ ucfirst($loan->status) }}</span></dd>
                    @if($loan->total_fees > 0)
                    @if($loan->application_fee > 0)
                    <dt class="col-6 fw-normal text-muted">Application Fee</dt>
                    <dd class="col-6">{{ number_format($loan->application_fee, $dp) }}
                        <span class="text-muted small">(flat · from {{ $loan->application_fee_method }})</span>
                    </dd>
                    @endif
                    @if($loan->management_fee > 0)
                    <dt class="col-6 fw-normal text-muted">Management Fee</dt>
                    <dd class="col-6">{{ number_format($loan->management_fee, $dp) }}
                        <span class="text-muted small">({{ $loan->management_fee_rate }}% · from {{ $loan->management_fee_method }})</span>
                    </dd>
                    @endif
                    @if($loan->insurance_fee > 0)
                    <dt class="col-6 fw-normal text-muted">Insurance Fee</dt>
                    <dd class="col-6">{{ number_format($loan->insurance_fee, $dp) }}
                        <span class="text-muted small">({{ $loan->insurance_fee_rate }}% · from {{ $loan->insurance_fee_method }})</span>
                    </dd>
                    @endif
                    @endif
                </dl>
            </div>
        </div>
    </div>
    <div class="col-md-8">
        <div class="row g-2">
            <div class="col-4">
                <div class="stat-card text-center">
                    <div class="text-muted small">Outstanding Principal</div>
                    <div class="fw-bold fs-5 text-warning">{{ number_format($loan->outstanding_principal, $dp) }}</div>
                </div>
            </div>
            <div class="col-4">
                <div class="stat-card text-center">
                    <div class="text-muted small">Outstanding Interest</div>
                    <div class="fw-bold fs-5 text-info">{{ number_format($loan->outstanding_interest, $dp) }}</div>
                </div>
            </div>
            <div class="col-4">
                <div class="stat-card text-center">
                    <div class="text-muted small">Accrued Penalty</div>
                    <div class="fw-bold fs-5 text-danger">{{ number_format($currentPenalty, $dp) }}</div>
                    @if($loan->penalty_brought_forward > 0)
                    <div style="font-size:.68rem" class="text-muted">incl. {{ number_format($loan->penalty_brought_forward, $dp) }} brought forward (31 Jul)</div>
                    @elseif($currentPenalty > 0)
                    <div style="font-size:.68rem" class="text-muted">flat per missed installment</div>
                    @endif
                </div>
            </div>
            <div class="col-4">
                <div class="stat-card text-center">
                    <div class="text-muted small">Total Paid</div>
                    <div class="fw-bold fs-5 text-success">{{ number_format($loan->repayments->sum('amount'), $dp) }}</div>
                </div>
            </div>
            <div class="col-4">
                <div class="stat-card text-center">
                    <div class="text-muted small">Total Outstanding</div>
                    @php $liveTotal = $loan->outstanding_principal + $loan->outstanding_interest + $currentPenalty; @endphp
                    <div class="fw-bold fs-5 text-danger">{{ number_format($liveTotal, $dp) }}</div>
                    @if($loan->interest_accrued_to)
                    <div style="font-size:.68rem" class="text-muted">interest charged to {{ $loan->interest_accrued_to->format('d M Y') }}</div>
                    @endif
                </div>
            </div>
            @if($asAt)
            <div class="col-12">
                <div class="stat-card border-primary border-opacity-25" style="background:#f5f8ff">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                        <div class="fw-semibold"><i class="bi bi-calendar-check me-1 text-primary"></i>Balance as at {{ \Carbon\Carbon::parse($asAt['date'])->format('d M Y') }}
                            <span class="text-muted small fw-normal">— what it takes to clear the loan on that date</span></div>
                        <form method="GET" class="d-flex gap-1 align-items-center">
                            <input type="date" name="as_at" value="{{ $asAt['date'] }}" @if($asAt['last_charge']) min="{{ $asAt['last_charge'] }}" @endif class="form-control form-control-sm" style="width:150px">
                            <button class="btn btn-sm btn-outline-primary">Show</button>
                            @if($asAt['date'] !== today()->toDateString())<a href="{{ route('loans.show', $loan) }}" class="btn btn-sm btn-link">Today</a>@endif
                        </form>
                    </div>
                    <div class="row g-2 text-center small">
                        <div class="col-6 col-md"><div class="text-muted">Principal</div><div class="fw-bold">{{ number_format($asAt['principal'], $dp) }}</div></div>
                        @if(isset($asAt['accrued']))
                        <div class="col-6 col-md"><div class="text-muted">Interest charged, unpaid</div><div class="fw-bold">{{ number_format($asAt['interest_owed'], $dp) }}</div></div>
                        <div class="col-6 col-md"><div class="text-muted">Interest since {{ \Carbon\Carbon::parse($asAt['from'])->format('d M') }}</div><div class="fw-bold">{{ number_format($asAt['accrued'], $dp) }}</div>
                            <div class="text-muted" style="font-size:.68rem">{{ $asAt['days'] }} day(s) @ {{ rtrim(rtrim(number_format($asAt['rate'], 2), '0'), '.') }}% p.a.</div></div>
                        @else
                        <div class="col-6 col-md"><div class="text-muted">Interest</div><div class="fw-bold">{{ number_format($asAt['interest'], $dp) }}</div></div>
                        @endif
                        <div class="col-6 col-md"><div class="text-muted">Penalty</div><div class="fw-bold">{{ number_format($asAt['penalty'], $dp) }}</div></div>
                        <div class="col-12 col-md"><div class="text-muted">Total to clear</div><div class="fw-bold fs-5 text-danger">{{ number_format($asAt['total'], $dp) }}</div></div>
                    </div>
                    @if(isset($asAt['accrued']))<div class="text-muted mt-1" style="font-size:.7rem">Interest after the last Run Loans charge is worked out by days (principal × rate × days ÷ 365; flat loans: the flat installment interest per period reached), the same as an early settlement on the repay form. Nothing is charged or saved by viewing it.</div>@endif
                </div>
            </div>
            @endif
        </div>
    </div>
</div>

<!-- Repayment History -->
<div class="card mb-3">
    <div class="card-header">Repayment History</div>
    <div class="table-responsive">
        <table class="table table-hover mb-0">
            <thead><tr>
                <th class="ps-3">Date</th><th class="text-end">Amount</th>
                <th class="text-end">Principal</th><th class="text-end">Interest</th>
                <th class="text-end">Penalty</th><th>Method</th><th>Receipt / Ref</th><th class="pe-3">Received By</th>
            </tr></thead>
            <tbody>
            @forelse($loan->repayments as $rp)
                <tr>
                    <td class="ps-3">{{ $rp->payment_date->format('d M Y') }}</td>
                    <td class="text-end fw-semibold">{{ number_format($rp->amount, $dp) }}</td>
                    <td class="text-end">{{ number_format($rp->principal_paid, $dp) }}</td>
                    <td class="text-end">{{ number_format($rp->interest_paid, $dp) }}</td>
                    <td class="text-end">{{ number_format($rp->penalty_paid, $dp) }}</td>
                    <td class="small">{{ ucfirst(str_replace('_',' ',$rp->payment_method)) }}</td>
                    <td class="font-monospace small">{{ $rp->reference ?? '—' }}</td>
                    <td class="pe-3 small text-muted">{{ $rp->receivedBy->name ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="8" class="text-center text-muted py-3">No repayments yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

@if($loan->interestCharges->isNotEmpty())
<div class="card mb-3">
    <div class="card-header fw-semibold d-flex justify-content-between">
        <span><i class="bi bi-percent me-1"></i>Interest Charges</span>
        <span class="small text-muted fw-normal">Charged up to {{ $loan->interest_accrued_to?->format('d M Y') }}@if($loan->interest_carried > 0.5) · {{ number_format($loan->interest_carried, $dp) }} carried forward @endif</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm mb-0 small align-middle">
            <thead><tr><th class="ps-3">Period</th><th class="text-end">Days</th><th class="text-end">Principal</th><th class="text-end">Rate</th><th class="text-end pe-3">Interest charged</th></tr></thead>
            <tbody>
            @foreach($loan->interestCharges as $ic)
                <tr>
                    <td class="ps-3">{{ $ic->from_date->format('d M Y') }} → {{ $ic->to_date->format('d M Y') }}</td>
                    <td class="text-end">{{ $ic->days }}</td>
                    <td class="text-end">{{ number_format($ic->principal, $dp) }}</td>
                    <td class="text-end">{{ rtrim(rtrim(number_format($ic->rate, 2), '0'), '.') }}%</td>
                    <td class="text-end pe-3 fw-semibold">{{ number_format($ic->amount, $dp) }}</td>
                </tr>
            @endforeach
            </tbody>
            <tfoot class="table-light fw-semibold"><tr><td class="ps-3" colspan="4">Total charged</td><td class="text-end pe-3">{{ number_format($loan->interestCharges->sum('amount'), $dp) }}</td></tr></tfoot>
        </table>
    </div>
</div>
@endif

@if($loan->lockedUpCharges->isNotEmpty())
@php $luNewest = $loan->lockedUpCharges->sortByDesc('id')->first(); @endphp
<div class="card mb-3">
    <div class="card-header fw-semibold d-flex justify-content-between">
        <span><i class="bi bi-percent me-1"></i>Interest Charged</span>
        <span class="small text-muted fw-normal">No journal: income (4001) when recovered</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm mb-0 small align-middle">
            <thead><tr><th class="ps-3">Date</th><th>Details</th><th>Note</th><th>By</th><th class="text-end">Interest charged</th><th class="pe-3"></th></tr></thead>
            <tbody>
            @foreach($loan->lockedUpCharges as $lc)
                <tr>
                    <td class="ps-3">{{ $lc->charge_date->format('d M Y') }}</td>
                    <td>{{ $lc->narration() }}</td>
                    <td class="text-muted">{{ $lc->notes ?? '—' }}</td>
                    <td class="text-muted">{{ $lc->createdBy->name ?? '—' }}</td>
                    <td class="text-end fw-semibold">{{ number_format($lc->amount, $dp) }}</td>
                    <td class="pe-3 text-end">
                        @can('correct loans')
                        @if($lc->id === $luNewest->id)
                        <form method="POST" action="{{ route('loans.locked-up-interest.undo', [$loan, $lc]) }}" onsubmit="return confirm('Undo this interest charge of {{ number_format($lc->amount, 2) }}? It is taken off the interest owed.')">
                            @csrf @method('DELETE')
                            <button class="btn btn-sm btn-outline-secondary py-0"><i class="bi bi-arrow-counterclockwise"></i> Undo</button>
                        </form>
                        @endif
                        @endcan
                    </td>
                </tr>
            @endforeach
            </tbody>
            <tfoot class="table-light fw-semibold"><tr><td class="ps-3" colspan="4">Total charged</td><td class="text-end">{{ number_format($loan->lockedUpCharges->sum('amount'), $dp) }}</td><td></td></tr></tfoot>
        </table>
    </div>
</div>
@endif

@include('loans._correction')
@include('loans._penalty-waiver')
@include('loans._lockup')
@can('correct loans')
    @include('loans._penalty-bf')
    @if($loan->isLockedUp() && $loan->status === 'defaulted')
        @include('loans._locked-up-interest')
    @endif
@endcan
@if($loan->isLockedUp() && $loan->status === 'defaulted')
    @include('loans._activate')
@endif
@can('write off loans')
    @if($loan->isLockedUp() && $loan->status === 'defaulted')
        @include('loans._write-off')
    @endif
@endcan
@can('disburse loans')
    @if(!$loan->isLockedUp() && in_array($loan->status, ['active', 'defaulted']))
        @include('loans._topup')
    @endif
@endcan
@php $topUps = \App\Models\LoanTopUp::with('createdBy')->where('loan_id', $loan->id)->where('status', 'applied')->orderBy('id')->get(); @endphp
@php $bdTopUp = $topUps->last(); $bdBefore = $bdTopUp && $bdTopUp->topup_date->toDateString() < \App\Services\LoanInterestService::TRANSFER_DATE && in_array($loan->status, ['active', 'defaulted']); @endphp
@if($bdBefore || $loan->backdated_interest)
<div class="alert {{ $loan->backdated_interest ? 'alert-info' : 'alert-warning' }} small d-flex justify-content-between align-items-center flex-wrap gap-2">
    <div>
        @if($loan->backdated_interest)
            <i class="bi bi-calendar-check me-1"></i><b>Back-dated loan:</b> interest and penalties count from its start date, not from the 31/07/2026 transfer.
        @else
            <i class="bi bi-exclamation-triangle me-1"></i>This top-up is dated <b>{{ $bdTopUp->topup_date->format('d M Y') }}</b>, before the 31/07/2026 transfer, so installments due up to 31/07/2026 carry no interest or penalties.
            Switch it to count from the top-up date to run it like a normal loan.
        @endif
    </div>
    @can('correct loans')
    <form method="POST" action="{{ route('loans.backdated-interest', $loan) }}" onsubmit="return confirm('{{ $loan->backdated_interest ? 'Count this loan from 31/07/2026 again?' : 'Charge interest and penalties from ' . $bdTopUp?->topup_date->format('d M Y') . '? The schedule is rebuilt with equal installments; Run Loans then catches up every installment from that date.' }}')">
        @csrf
        <input type="hidden" name="on" value="{{ $loan->backdated_interest ? 0 : 1 }}">
        <button class="btn btn-sm {{ $loan->backdated_interest ? 'btn-outline-secondary' : 'btn-warning' }}">
            {{ $loan->backdated_interest ? 'Count from 31/07/2026 again' : 'Count from the top-up date' }}
        </button>
    </form>
    @endcan
</div>
@endif
@if($topUps->isNotEmpty())
<div class="card mb-3">
    <div class="card-header fw-semibold"><i class="bi bi-plus-circle me-1 text-success"></i>Top-ups</div>
    <div class="table-responsive">
        <table class="table table-sm mb-0 small align-middle">
            <thead><tr><th class="ps-3">Date</th><th class="text-end">Balance before</th><th class="text-end">Top-up</th><th class="text-end">Fees</th><th class="text-end">New principal</th><th>New terms</th><th>Paid to</th><th>By</th><th class="pe-3"></th></tr></thead>
            <tbody>
            @foreach($topUps as $tu)
                <tr>
                    <td class="ps-3">{{ $tu->topup_date->format('d M Y') }}</td>
                    <td class="text-end">{{ number_format($tu->balance_before, $dp) }}</td>
                    <td class="text-end fw-semibold text-success">{{ number_format($tu->amount, $dp) }}</td>
                    <td class="text-end" title="Application {{ number_format($tu->application_fee, 0) }} ({{ $tu->application_fee_method }}) · Management {{ number_format($tu->management_fee, 0) }} ({{ $tu->management_fee_method }}) · Insurance {{ number_format($tu->insurance_fee, 0) }} ({{ $tu->insurance_fee_method }})">{{ number_format($tu->totalFees(), $dp) }}</td>
                    <td class="text-end fw-semibold">{{ number_format($tu->new_principal, $dp) }}</td>
                    <td>{{ $tu->interest_rate + 0 }}% {{ $tu->interest_method }}, {{ $tu->term_months }} months{{ $tu->installment_amount ? ', installment ' . number_format($tu->installment_amount, 0) : '' }}</td>
                    <td class="text-muted">{{ $tu->payout === 'savings' ? 'Savings ' . ($tu->savingsAccount->account_number ?? '') : ($tu->payoutAccount->account_name ?? '—') }}</td>
                    <td class="text-muted">{{ $tu->createdBy->name ?? '—' }}</td>
                    <td class="pe-3 text-end">
                        @can('correct loans')
                        @if($loop->last)
                        <form method="POST" action="{{ route('loans.topup.undo', [$loan, $tu]) }}" onsubmit="return confirm('Undo this top-up of {{ number_format($tu->amount, 2) }}? The loan goes back to how it was and the payout journal is reversed.')">
                            @csrf
                            <button class="btn btn-sm btn-outline-secondary py-0"><i class="bi bi-arrow-counterclockwise"></i> Undo</button>
                        </form>
                        @endif
                        @endcan
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif
@php $activeMove = \App\Models\LoanActivation::with('createdBy')->where('loan_id', $loan->id)->where('status', 'applied')->latest('id')->first(); @endphp
@if($activeMove)
<div class="alert alert-info d-flex flex-wrap justify-content-between align-items-center gap-2 small">
    <span><i class="bi bi-arrow-repeat me-1"></i>Moved from <b>Locked-Up Loans</b> on {{ $activeMove->start_date->format('d M Y') }}
        ({{ $activeMove->interest_rate + 0 }}% {{ $activeMove->interest_method }}, {{ $activeMove->term_months }} months) by {{ $activeMove->createdBy->name ?? '—' }}.</span>
    @can('correct loans')
    <form method="POST" action="{{ route('loans.activation.undo', [$loan, $activeMove]) }}" onsubmit="return confirm('Undo the move and return {{ $loan->loan_number }} to Locked-Up Loans?')">
        @csrf
        <button class="btn btn-sm btn-outline-secondary py-0"><i class="bi bi-arrow-counterclockwise me-1"></i>Undo move</button>
    </form>
    @endcan
</div>
@endif

<!-- Guarantors -->
<div class="card mb-3">
    <div class="card-header fw-semibold d-flex justify-content-between align-items-center">
        <span><i class="bi bi-person-check me-1"></i>Guarantors</span>
        @can('create loans')
        <button class="btn btn-sm btn-outline-success" data-bs-toggle="modal" data-bs-target="#addGuarantorModal">
            <i class="bi bi-plus-circle me-1"></i>Add Guarantor
        </button>
        @endcan
    </div>
    <div class="table-responsive">
        <table class="table table-hover mb-0 small">
            <thead class="table-light">
                <tr>
                    <th class="ps-3">Name</th><th>Phone</th><th>ID No.</th>
                    <th>Relationship</th><th>Employer</th><th class="text-end">Monthly Income</th>
                    @can('create loans')<th></th>@endcan
                </tr>
            </thead>
            <tbody>
            @forelse($loan->guarantors as $g)
                <tr>
                    <td class="ps-3 fw-semibold">{{ $g->name }}</td>
                    <td>{{ $g->phone ?? '—' }}</td>
                    <td>{{ $g->id_number ?? '—' }}</td>
                    <td>{{ $g->relationship ?? '—' }}</td>
                    <td>{{ $g->employer ?? '—' }}</td>
                    <td class="text-end">{{ $g->monthly_income ? number_format($g->monthly_income, $dp) : '—' }}</td>
                    @can('create loans')
                    <td class="text-end pe-3">
                        <form method="POST" action="{{ route('loans.guarantors.destroy', [$loan, $g]) }}" onsubmit="return confirm('Remove this guarantor?')">
                            @csrf @method('DELETE')
                            <button class="btn btn-sm btn-outline-danger py-0 px-2"><i class="bi bi-trash"></i></button>
                        </form>
                    </td>
                    @endcan
                </tr>
            @empty
                <tr><td colspan="7" class="text-center text-muted py-3">No guarantors recorded.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

<!-- Add Guarantor Modal -->
@can('create loans')
<div class="modal fade" id="addGuarantorModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST" action="{{ route('loans.guarantors.store', $loan) }}">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title">Add Guarantor</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body row g-3">
                    <div class="col-md-6">
                        <label class="form-label fw-semibold">Full Name <span class="text-danger">*</span></label>
                        <input type="text" name="name" class="form-control" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-semibold">Phone</label>
                        <input type="text" name="phone" class="form-control">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-semibold">ID Number</label>
                        <input type="text" name="id_number" class="form-control">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-semibold">Relationship</label>
                        <input type="text" name="relationship" class="form-control" placeholder="e.g. Spouse, Friend">
                    </div>
                    <div class="col-12">
                        <label class="form-label fw-semibold">Address</label>
                        <input type="text" name="address" class="form-control">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-semibold">Employer</label>
                        <input type="text" name="employer" class="form-control">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-semibold">Monthly Income</label>
                        <input type="number" name="monthly_income" class="form-control" step="0.01" min="0">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success"><i class="bi bi-check-circle me-1"></i>Save Guarantor</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endcan

<!-- Schedule preview (first 5 rows) -->
<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span>
            Repayment Schedule
            @if($loan->status === 'pending')
                <span class="badge bg-warning-subtle text-warning ms-1 small">Projected — assumes disbursement today</span>
            @endif
        </span>
        <a href="{{ route('loans.schedule', $loan) }}" class="btn btn-sm btn-outline-primary">View Full Schedule</a>
    </div>
    <div class="table-responsive">
        <table class="table table-hover mb-0">
            <thead><tr>
                <th class="ps-3">#</th><th>Due Date</th><th class="text-end">Principal</th>
                <th class="text-end">Interest</th>
                @if($loan->status !== 'pending')<th class="text-end">Penalty</th>@endif
                <th class="text-end">Total</th>
                <th class="text-end pe-3">Balance</th>
                @if($loan->status !== 'pending')<th>Status</th>@endif
            </tr></thead>
            <tbody>
            @if($loan->status === 'pending')
                @forelse(array_slice($schedulePreview, 0, 5) as $s)
                <tr>
                    <td class="ps-3">{{ $s['installment_no'] }}</td>
                    <td>{{ $s['due_date'] }}</td>
                    <td class="text-end">{{ number_format($s['principal_due'], $dp) }}</td>
                    <td class="text-end">{{ number_format($s['interest_due'], $dp) }}</td>
                    <td class="text-end fw-semibold">{{ number_format($s['total_due'], $dp) }}</td>
                    <td class="text-end pe-3">{{ number_format($s['balance_after'], $dp) }}</td>
                </tr>
                @empty
                    <tr><td colspan="6" class="text-center text-muted py-3">Unable to generate preview.</td></tr>
                @endforelse
            @else
                @forelse($loan->schedules->take(5) as $s)
                @php $rowPenalty = $penaltyBreakdown[$s->id] ?? 0; @endphp
                <tr class="{{ $s->isOverdue() ? 'table-danger' : ($s->status === 'paid' ? 'table-success bg-opacity-10' : '') }}">
                    <td class="ps-3">{{ $s->installment_no }}</td>
                    <td>{{ $s->due_date->format('d M Y') }}</td>
                    <td class="text-end">{{ number_format($s->principal_due, $dp) }}</td>
                    <td class="text-end">{{ number_format($s->interest_due, $dp) }}</td>
                    <td class="text-end {{ $rowPenalty > 0 ? 'text-danger fw-semibold' : 'text-muted' }}">
                        {{ $rowPenalty > 0 ? number_format($rowPenalty, $dp) : '—' }}
                    </td>
                    <td class="text-end fw-semibold">{{ number_format($s->total_due + $rowPenalty, $dp) }}</td>
                    <td class="text-end pe-3">{{ number_format($s->balance_after, $dp) }}</td>
                    <td><span class="badge badge-status-{{ $s->status }}">{{ ucfirst($s->status) }}</span></td>
                </tr>
                @empty
                    <tr><td colspan="8" class="text-center text-muted py-3">No schedule generated yet.</td></tr>
                @endforelse
            @endif
            </tbody>
        </table>
    </div>
</div>

@if($loan->status === 'pending')
@can('disburse loans')
{{-- Disburse Modal --}}
<div class="modal fade" id="disburseModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title"><i class="bi bi-send me-1"></i>Disburse Loan — {{ $loan->loan_number }}</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" action="{{ route('loans.disburse', $loan) }}">
                @csrf
                <div class="modal-body">

                    {{-- Per-fee rate + method table --}}
                    <div class="mb-3">
                        <label class="form-label fw-semibold small">Fees &amp; Deduction Method</label>
                        <table class="table table-sm table-bordered mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th style="width:130px">Fee</th>
                                    <th style="width:200px">Amount / Rate</th>
                                    <th class="text-end" style="width:140px">Amount</th>
                                    <th>Deduct From</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <td class="fw-semibold align-middle">Application Fees</td>
                                    <td>
                                        <input type="number" name="application_fee_amount" id="appFeeAmt"
                                               class="form-control" value="50000"
                                               step="1000" min="0" required oninput="recalcFees()">
                                        <input type="hidden" name="application_fee_rate" value="0">
                                    </td>
                                    <td class="text-end align-middle fw-semibold" id="appFeeDisplay">50,000.00</td>
                                    <td class="align-middle">
                                        <div class="btn-group w-100" role="group">
                                            <input type="radio" class="btn-check" name="application_fee_method" id="appFromLoan" value="loan" checked onchange="recalcFees()">
                                            <label class="btn btn-outline-secondary" for="appFromLoan">Loan</label>
                                            <input type="radio" class="btn-check" name="application_fee_method" id="appFromSav" value="savings" onchange="recalcFees()">
                                            <label class="btn btn-outline-primary" for="appFromSav">Savings</label>
                                        </div>
                                    </td>
                                </tr>
                                <tr>
                                    <td class="fw-semibold align-middle">Management</td>
                                    <td>
                                        <div class="input-group">
                                            <input type="number" name="management_fee_rate" id="mgmtFeeRate"
                                                   class="form-control" value="1.5" step="any" min="0" max="100"
                                                   required oninput="recalcFees()">
                                            <span class="input-group-text">%</span>
                                        </div>
                                    </td>
                                    <td class="text-end align-middle fw-semibold" id="mgmtFeeAmt">0.00</td>
                                    <td class="align-middle">
                                        <div class="btn-group w-100" role="group">
                                            <input type="radio" class="btn-check" name="management_fee_method" id="mgmtFromLoan" value="loan" checked onchange="recalcFees()">
                                            <label class="btn btn-outline-secondary" for="mgmtFromLoan">Loan</label>
                                            <input type="radio" class="btn-check" name="management_fee_method" id="mgmtFromSav" value="savings" onchange="recalcFees()">
                                            <label class="btn btn-outline-primary" for="mgmtFromSav">Savings</label>
                                        </div>
                                    </td>
                                </tr>
                                <tr>
                                    <td class="fw-semibold align-middle">Insurance</td>
                                    <td>
                                        <div class="input-group">
                                            <input type="number" name="insurance_fee_rate" id="insFeeRate"
                                                   class="form-control" value="1.5" step="any" min="0" max="100"
                                                   required oninput="recalcFees()">
                                            <span class="input-group-text">%</span>
                                        </div>
                                    </td>
                                    <td class="text-end align-middle fw-semibold" id="insFeeAmt">0.00</td>
                                    <td class="align-middle">
                                        <div class="btn-group w-100" role="group">
                                            <input type="radio" class="btn-check" name="insurance_fee_method" id="insFromLoan" value="loan" checked onchange="recalcFees()">
                                            <label class="btn btn-outline-secondary" for="insFromLoan">Loan</label>
                                            <input type="radio" class="btn-check" name="insurance_fee_method" id="insFromSav" value="savings" onchange="recalcFees()">
                                            <label class="btn btn-outline-primary" for="insFromSav">Savings</label>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    {{-- Fee Summary Banner --}}
                    <div class="card border-0 bg-light mb-3">
                        <div class="card-body py-2">
                            <div class="row text-center">
                                <div class="col-4">
                                    <div class="text-muted">Principal</div>
                                    <div class="fw-bold">{{ number_format($loan->principal, $dp) }}</div>
                                </div>
                                <div class="col-4">
                                    <div class="text-muted">Loan-deducted Fees</div>
                                    <div class="fw-bold text-danger" id="totalFeesDisplay">0.00</div>
                                    <div style="font-size:.68rem" class="text-muted" id="savFeeNote">Savings fees: 0.00</div>
                                </div>
                                <div class="col-4">
                                    <div class="text-muted">Net Cash to Client</div>
                                    <div class="fw-bold text-success" id="netDisb">{{ number_format($loan->principal, $dp) }}</div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Disbursement Date <span class="text-danger">*</span></label>
                            <input type="date" name="disbursement_date" class="form-control" value="{{ today()->toDateString() }}" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Disbursement Channel <span class="text-danger">*</span></label>
                            <select name="disbursement_account_id" class="form-select" required>
                                <option value="">— Select channel —</option>
                                @foreach($paymentSourceAccounts as $acc)
                                <option value="{{ $acc->id }}">{{ $acc->account_code }} — {{ $acc->account_name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    <div id="savingsAccountRow" style="display:none" class="mb-3">
                        <label class="form-label fw-semibold">Savings Account (for fees) <span class="text-danger">*</span></label>
                        <select name="fee_savings_account_id" id="feeSavingsAccount" class="form-select" onchange="recalcFees()">
                            <option value="">— Select savings account —</option>
                            @foreach($clientSavingsAccounts as $sa)
                            <option value="{{ $sa->id }}" data-balance="{{ $sa->balance }}">
                                {{ $sa->account_number }} — {{ $sa->product->name }}
                                (Bal: {{ number_format($sa->balance, $dp) }})
                            </option>
                            @endforeach
                        </select>
                        <div class="form-text" id="savingsBalNote"></div>
                        @if($clientSavingsAccounts->isEmpty())
                            <div class="form-text text-danger">This client has no active savings accounts.</div>
                        @endif
                    </div>

                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button class="btn btn-sm btn-success"><i class="bi bi-send me-1"></i>Confirm Disbursement</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endcan
@endif

{{-- Delete Loan Modal --}}
@can('create loans')
@if($loan->status === 'pending')
<div class="modal fade" id="deleteLoanModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="{{ route('loans.destroy', $loan) }}" class="modal-content">
            @csrf @method('DELETE')
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold"><i class="bi bi-trash-fill text-danger me-2"></i>Delete Loan</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p>You are about to permanently delete <strong>{{ $loan->loan_number }}</strong> for <strong>{{ $loan->client->name }}</strong>.</p>
                <div class="alert alert-danger py-2 small">
                    <i class="bi bi-exclamation-triangle-fill me-1"></i>
                    This action cannot be undone. All loan data will be removed.
                </div>
            </div>
            <div class="modal-footer border-0">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-danger px-4"><i class="bi bi-trash me-1"></i>Delete Loan</button>
            </div>
        </form>
    </div>
</div>
@endif
@endcan

@push('scripts')
<script>
const _principal = {{ $loan->principal }};

function fmt(n) { return n.toLocaleString('en-US', {minimumFractionDigits:2, maximumFractionDigits:2}); }

function feeMethod(name) {
    const el = document.querySelector('input[name="' + name + '"]:checked');
    return el ? el.value : 'loan';
}

function recalcFees() {
    const appFee   = parseFloat(document.getElementById('appFeeAmt').value)   || 0;
    const mgmtRate = parseFloat(document.getElementById('mgmtFeeRate').value) || 0;
    const insRate  = parseFloat(document.getElementById('insFeeRate').value)  || 0;
    const mgmtFee  = _principal * mgmtRate / 100;
    const insFee   = _principal * insRate  / 100;

    document.getElementById('appFeeDisplay').textContent = fmt(appFee);
    document.getElementById('mgmtFeeAmt').textContent    = fmt(mgmtFee);
    document.getElementById('insFeeAmt').textContent     = fmt(insFee);

    const appMethod  = feeMethod('application_fee_method');
    const mgmtMethod = feeMethod('management_fee_method');
    const insMethod  = feeMethod('insurance_fee_method');

    const loanFees    = (appMethod  === 'loan'    ? appFee  : 0)
                      + (mgmtMethod === 'loan'    ? mgmtFee : 0)
                      + (insMethod  === 'loan'    ? insFee  : 0);
    const savingsFees = (appMethod  === 'savings' ? appFee  : 0)
                      + (mgmtMethod === 'savings' ? mgmtFee : 0)
                      + (insMethod  === 'savings' ? insFee  : 0);

    document.getElementById('totalFeesDisplay').textContent = fmt(loanFees);
    document.getElementById('savFeeNote').textContent       = 'Savings fees: ' + fmt(savingsFees);
    document.getElementById('netDisb').textContent          = fmt(_principal - loanFees);

    // Show savings account row if any fee is set to savings
    document.getElementById('savingsAccountRow').style.display = savingsFees > 0 ? '' : 'none';

    checkSavBal(savingsFees);
}

function checkSavBal(savingsFees) {
    if (savingsFees <= 0) return;
    const sel  = document.getElementById('feeSavingsAccount');
    const opt  = sel?.options[sel.selectedIndex];
    const note = document.getElementById('savingsBalNote');
    if (!opt?.dataset.balance) { if(note) note.textContent = ''; return; }
    const bal = parseFloat(opt.dataset.balance) || 0;
    note.textContent = 'Available: ' + fmt(bal) + ' — Required: ' + fmt(savingsFees);
    note.className   = 'form-text ' + (bal >= savingsFees ? 'text-success' : 'text-danger');
}

// Initialise on page load
recalcFees();
</script>
@endpush

@endsection
