@extends('layouts.app')
@section('title', 'Change Payment Account')
@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('transactions.index') }}">Journal Entries</a></li>
    <li class="breadcrumb-item active">Change Payment Account</li>
@endsection
@section('content')
<div class="mb-3">
    <h4 class="fw-bold mb-1"><i class="bi bi-wallet2 me-2"></i>Change Payment Account</h4>
    <div class="text-muted small">Move posted journals from one cash / bank / mobile money account to another — for example loans disbursed from
        <strong>1001 Cash on Hand</strong> that really went out by mobile money or bank. Only the account on that line changes:
        amounts, loans, schedules and members' statements are untouched. Reversed journals and closed periods are skipped.</div>
</div>

<div class="card mb-3">
    <div class="card-body">
        <form class="row g-2 align-items-end" method="GET">
            <div class="col-md-3">
                <label class="form-label small mb-1">Currently on</label>
                <select name="account_id" class="form-select form-select-sm">
                    @foreach($accounts as $acc)
                        <option value="{{ $acc->id }}" @selected((int) $accountId === (int) $acc->id)>{{ $acc->account_code }} — {{ $acc->account_name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small mb-1">Kind</label>
                <select name="kind" class="form-select form-select-sm">
                    @foreach(['loan_disbursement' => 'Loan disbursements', 'loan_repayment' => 'Loan repayments', 'loan_topup' => 'Loan top-ups', 'savings' => 'Savings deposits / withdrawals', 'all' => 'All journals'] as $k => $label)
                        <option value="{{ $k }}" @selected($kind === $k)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small mb-1">From</label>
                <input type="date" name="from_date" class="form-control form-control-sm" value="{{ $from }}">
            </div>
            <div class="col-md-2">
                <label class="form-label small mb-1">To</label>
                <input type="date" name="to_date" class="form-control form-control-sm" value="{{ $to }}">
            </div>
            <div class="col-md-2">
                <label class="form-label small mb-1">Search</label>
                <input type="text" name="search" class="form-control form-control-sm" placeholder="LN-2026-… / ref" value="{{ request('search') }}">
            </div>
            <div class="col-auto"><button class="btn btn-sm btn-outline-primary">Show</button></div>
        </form>
    </div>
</div>

<form method="POST" action="{{ route('transactions.payment-account.bulk') }}"
      onsubmit="return confirm('Move the ticked lines to the chosen payment account? Amounts and member records stay the same.')">
    @csrf
    <div class="card">
        <div class="card-header d-flex flex-wrap align-items-center gap-2">
            <span class="fw-semibold">{{ $lines->count() }} line(s)</span>
            <span class="text-muted small">· total {{ number_format($lines->sum(fn ($l) => $l->debit + $l->credit), $dp) }}</span>
            <div class="ms-auto d-flex align-items-center gap-2">
                <span class="small text-muted">Move ticked to</span>
                <select name="account_id" class="form-select form-select-sm" style="width:auto" required>
                    <option value="">— choose account —</option>
                    @foreach($accounts as $acc)
                        @continue((int) $acc->id === (int) $accountId)
                        <option value="{{ $acc->id }}">{{ $acc->account_code }} — {{ $acc->account_name }}</option>
                    @endforeach
                </select>
                <button class="btn btn-sm btn-primary" @disabled($lines->isEmpty())><i class="bi bi-arrow-left-right me-1"></i>Move</button>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th style="width:32px"><input type="checkbox" class="form-check-input" onclick="document.querySelectorAll('.pa-line').forEach(c => c.checked = this.checked)"></th>
                        <th>Date</th><th>Reference</th><th>Description</th><th>Line</th><th class="text-end">Amount</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($lines as $l)
                    <tr>
                        <td><input type="checkbox" name="line_ids[]" value="{{ $l->id }}" class="form-check-input pa-line"></td>
                        <td class="text-nowrap">{{ $l->transaction->date->format('d/m/Y') }}</td>
                        <td><a href="{{ route('transactions.show', $l->transaction_id) }}" class="font-monospace small">{{ $l->transaction->reference }}</a></td>
                        <td class="small">{{ $l->transaction->description }}</td>
                        <td class="small text-muted">{{ $l->debit > 0 ? 'Into' : 'Out of' }} {{ $l->account->account_code }}</td>
                        <td class="text-end">{{ number_format($l->debit + $l->credit, $dp) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-center text-muted py-4">No journals on this account for these filters.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
</form>
@endsection
