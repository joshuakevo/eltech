@extends('layouts.app')
@section('title', 'Segment Check')
@section('breadcrumb')
    <li class="breadcrumb-item">Accounting</li>
    <li class="breadcrumb-item active">Segment Check</li>
@endsection
@section('content')
<div class="page-header">
    <div>
        <h4 class="fw-bold mb-0"><i class="bi bi-tags me-1 text-primary"></i>Segment Check</h4>
        <div class="text-muted small">Income and expense lines in <strong>no segment</strong>, or counted under a segment only because of their <strong>account's default</strong> (e.g. KDF) — tick them and tag the right segment. A line belongs to a segment through its <strong>member</strong>, else the <strong>segment tagged on the line</strong>, else the member the journal is for, else its <strong>account's segment</strong> (Chart of Accounts). Tagged lines leave this list.</div>
    </div>
</div>

<form method="GET" class="row g-2 align-items-end mb-3">
    <div class="col-6 col-md-2"><label class="form-label small mb-1">From</label><input type="date" name="from_date" class="form-control" value="{{ $from }}"></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-1">To</label><input type="date" name="to_date" class="form-control" value="{{ $to }}"></div>
    @if($accountId)<input type="hidden" name="account_id" value="{{ $accountId }}">@endif
    <div class="col-auto"><button class="btn btn-outline-primary">Check</button></div>
</form>

<div class="row g-3 mb-3">
    <div class="col-6 col-md-3"><div class="stat-card"><div class="text-muted small">Income & expense lines</div><div class="fs-4 fw-bold">{{ number_format($lines->count()) }}</div></div></div>
    <div class="col-6 col-md-3"><div class="stat-card"><div class="text-muted small">In no segment</div><div class="fs-4 fw-bold {{ $unassigned->count() ? 'text-danger' : 'text-success' }}">{{ number_format($unassigned->count()) }}</div><div class="small text-muted">{{ number_format($unassigned->sum(fn ($l) => (float) $l->debit + (float) $l->credit), $dp) }}</div></div></div>
    <div class="col-6 col-md-3"><div class="stat-card"><div class="text-muted small">On the account's default segment</div><div class="fs-4 fw-bold {{ $defaulted->count() ? 'text-warning' : 'text-success' }}">{{ number_format($defaulted->count()) }}</div><div class="small text-muted">{{ number_format($defaulted->sum(fn ($l) => (float) $l->debit + (float) $l->credit), $dp) }}</div></div></div>
    <div class="col-6 col-md-3"><div class="stat-card"><div class="text-muted small">Member has no segment</div><div class="fs-4 fw-bold {{ $memberNoSegment ? 'text-warning' : '' }}">{{ $memberNoSegment }}</div></div></div>
</div>

@if($unassigned->isEmpty() && $defaulted->isEmpty())
    <div class="alert alert-success"><i class="bi bi-check-circle me-1"></i>Every income and expense line in this period counts under its member's segment or a segment tagged on the line.</div>
@else
<div class="row g-3">
    <div class="col-lg-4">
        <div class="card">
            <div class="card-header">By account</div>
            <div class="card-body small text-muted pb-0">Click an account to list only its lines. If an account always belongs to one segment, set it on the account once instead.</div>
            <ul class="list-group list-group-flush small">
                @if($accountId)
                <li class="list-group-item"><a href="{{ route('segments.check', ['from_date' => $from, 'to_date' => $to]) }}"><i class="bi bi-x-circle me-1"></i>Show all accounts</a></li>
                @endif
                @foreach($byAccount as $a)
                <li class="list-group-item d-flex justify-content-between align-items-center {{ (int) $accountId === (int) $a['account']->id ? 'active-row bg-primary-subtle' : '' }}">
                    <a class="text-reset text-decoration-none" href="{{ route('segments.check', ['from_date' => $from, 'to_date' => $to, 'account_id' => $a['account']->id]) }}">
                        <span class="font-monospace">{{ $a['account']->account_code }}</span> {{ $a['account']->account_name }}<br>
                        <span class="text-muted">{{ $a['lines'] }} line(s) · {{ number_format($a['amount'], $dp) }}@if($a['none']) · <span class="text-danger">{{ $a['none'] }} in none</span>@endif</span>
                    </a>
                    @can('edit accounts')<a href="{{ route('accounts.edit', $a['account']->id) }}" class="btn btn-sm btn-outline-secondary py-0 text-nowrap">Account segment</a>@endcan
                </li>
                @endforeach
            </ul>
        </div>
    </div>
    <div class="col-lg-8">
        <form method="POST" action="{{ route('segments.assign') }}">
            @csrf
            <div class="card">
                <div class="card-header d-flex flex-wrap gap-2 justify-content-between align-items-center">
                    <span>Lines to sort ({{ number_format($listed->count()) }})</span>
                    <div class="d-flex gap-2">
                        <select name="segment_id" class="form-select form-select-sm" required style="width:200px">
                            <option value="">Tag ticked lines to…</option>
                            @foreach($allSegments as $sg)<option value="{{ $sg->id }}">{{ $sg->name }}</option>@endforeach
                        </select>
                        <button class="btn btn-sm btn-primary">Tag</button>
                    </div>
                </div>
                <div class="table-responsive" style="max-height:65vh">
                    <table class="table table-sm table-hover mb-0 align-middle">
                        <thead class="table-light" style="position:sticky;top:0"><tr>
                            <th class="ps-3"><input type="checkbox" class="form-check-input" onclick="document.querySelectorAll('.sg-line').forEach(c => c.checked = this.checked)"></th>
                            <th>Date</th><th>Journal</th><th>Account</th><th>Description</th><th>Now</th><th class="text-end pe-3">Amount</th></tr></thead>
                        <tbody class="small">
                        @foreach($listed->take(1000) as $l)
                            <tr>
                                <td class="ps-3">@if(!$l->client_id)<input type="checkbox" name="line_ids[]" value="{{ $l->id }}" class="form-check-input sg-line">@endif</td>
                                <td class="text-nowrap">{{ \Carbon\Carbon::parse($l->date)->format('d M Y') }}</td>
                                <td class="font-monospace"><a href="{{ route('transactions.show', $l->transaction_id) }}">{{ $l->reference }}</a></td>
                                <td><span class="font-monospace">{{ $l->account->account_code }}</span> {{ $l->account->account_name }}</td>
                                <td class="text-muted">{{ $l->description ?: $l->tx_description }}@if($l->client_id)<div class="text-warning">member has no segment — set it on the member</div>@endif</td>
                                <td class="text-nowrap">@if($l->current_segment_id)<span class="badge bg-light text-secondary border" title="From the account's default segment">{{ $segmentNames[$l->current_segment_id] ?? '' }} (default)</span>@else<span class="badge bg-danger-subtle text-danger">none</span>@endif</td>
                                <td class="text-end pe-3">{{ number_format((float) $l->debit + (float) $l->credit, $dp) }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                @if($listed->count() > 1000)<div class="card-footer small text-muted">Showing the first 1,000 — pick an account or narrow the dates to see the rest.</div>@endif
            </div>
        </form>
    </div>
</div>
@endif
@endsection
