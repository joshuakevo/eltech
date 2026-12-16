@extends('layouts.app')
@section('title', 'Group Interest Brought Forward')
@section('breadcrumb')
    <li class="breadcrumb-item">Accounting</li>
    <li class="breadcrumb-item"><a href="{{ route('savings-interest.index', ['tab' => 'groups']) }}">Running Interest</a></li>
    <li class="breadcrumb-item active">Group interest brought forward</li>
@endsection
@section('content')
<div class="page-header">
    <div>
        <h4 class="fw-bold mb-0"><i class="bi bi-journal-arrow-down me-1 text-primary"></i>Group Interest Brought Forward</h4>
        <div class="text-muted small">Interest group members earned in the old system from 1 Jan to 31 Jul 2026, put on their group statements.</div>
    </div>
    <a href="{{ route('savings-interest.index', ['tab' => 'groups']) }}" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left me-1"></i>Running Interest</a>
</div>

<div class="row g-3">
    <div class="col-lg-4">
        <div class="card mb-3">
            <div class="card-header">How it works</div>
            <div class="card-body small text-muted">
                <p class="mb-2">The transfer brought each member's group balance across <strong>without</strong> the interest earned in 2026
                    ("Month End Interest" / "Interest Auto Comp" lines from 1 Jan to 31 Jul 2026); that interest was left in
                    <strong>2016 Group Interest Payable</strong>.</p>
                <p class="mb-2">Upload the old system's <strong>Group Detailed Report</strong> (PDF as exported, one group per file) — or a CSV with
                    <code>name, interest</code> (optional <code>code</code>, <code>old_balance</code>). Members are matched by name within the group.</p>
                <p class="mb-0">Posting: one journal per group, dated <strong>31/07/2026</strong>, DR 2016 / CR group savings, and a line
                    "Interest brought forward to 31/07/2026" on each member's statement. Undo below, or reverse the journal.</p>
            </div>
        </div>
        <div class="card mb-3">
            <div class="card-body small">
                <div class="d-flex justify-content-between"><span class="text-muted">2016 Group Interest Payable now</span><strong>{{ number_format($payable, $dp) }}</strong></div>
                @if($preview)
                <div class="d-flex justify-content-between"><span class="text-muted">After this import</span><strong>{{ number_format($payable - $preview['total'], $dp) }}</strong></div>
                @endif
            </div>
        </div>
    </div>

    <div class="col-lg-8">
        @unless($preview)
        <div class="card mb-3">
            <div class="card-body">
                <form method="POST" action="{{ route('group-interest-bf.preview') }}" enctype="multipart/form-data" class="row g-2 align-items-end">
                    @csrf
                    <div class="col-md-5">
                        <label class="form-label small fw-semibold mb-1">Old report (PDF) or CSV</label>
                        <input type="file" name="file" accept=".pdf,.csv,.txt" class="form-control" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-semibold mb-1">Group</label>
                        <select name="group_id" class="form-select">
                            <option value="">Find from the names</option>
                            @foreach($groups as $g)<option value="{{ $g->id }}">{{ $g->name }}</option>@endforeach
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold mb-1">Amount per member</label>
                        <select name="mode" class="form-select">
                            <option value="balance">Brings the balance to the old 31/07 balance</option>
                            <option value="lines">Interest lines on the report</option>
                        </select>
                    </div>
                    <div class="col-12"><button class="btn btn-primary"><i class="bi bi-eye me-1"></i>Preview</button></div>
                </form>
            </div>
        </div>
        @endunless

        @if($preview)
        @php $g = $preview['group']; @endphp
        <div class="card mb-3">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span>Preview — <strong>{{ $g->name }}</strong> <span class="text-muted">{{ $g->group_number }}</span> <span class="text-muted small">· {{ $file }}</span></span>
                <form method="POST" action="{{ route('group-interest-bf.options') }}" class="d-flex gap-2">
                    @csrf
                    <select name="group_id" class="form-select form-select-sm" onchange="this.form.submit()">
                        @foreach($groups as $og)<option value="{{ $og->id }}" @selected($og->id === $g->id)>{{ $og->name }}</option>@endforeach
                    </select>
                    <select name="mode" class="form-select form-select-sm" onchange="this.form.submit()">
                        <option value="balance" @selected($preview['mode'] === 'balance')>To the old 31/07 balance</option>
                        <option value="lines" @selected($preview['mode'] === 'lines')>Interest lines</option>
                    </select>
                </form>
            </div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead class="table-light small">
                        <tr>
                            <th class="ps-3">Member</th>
                            <th class="text-end" title="Interest lines dated 1 Jan – 31 Jul 2026 on the old report">Interest Jan–Jul 2026</th>
                            <th class="text-end" title="Member's balance here at 31/07/2026">Balance here 31/07</th>
                            <th class="text-end" title="Old system balance at 31/07/2026 (from the report)">Old balance 31/07</th>
                            <th class="text-end">To post</th>
                            <th class="text-end pe-3">Balance 31/07 after</th>
                        </tr>
                    </thead>
                    <tbody class="small">
                    @foreach($preview['rows'] as $r)
                        <tr class="{{ $r['status'] === 'ok' ? '' : 'text-muted' }}">
                            <td class="ps-3">
                                {{ $r['member']->name ?? $r['name'] }} <span class="text-muted">{{ $r['code'] }}</span>
                                @switch($r['status'])
                                    @case('no_member')<span class="badge bg-danger-subtle text-danger ms-1">not in this group</span>@break
                                    @case('duplicate')<span class="badge bg-danger-subtle text-danger ms-1">listed twice</span>@break
                                    @case('done')<span class="badge bg-success-subtle text-success ms-1">already brought forward</span>@break
                                    @case('nothing')<span class="badge bg-secondary-subtle text-secondary ms-1">nothing to post</span>@break
                                @endswitch
                                @if($r['mismatch'])<span class="badge bg-warning-subtle text-warning-emphasis ms-1" title="The interest lines and the difference to the old balance are not the same">check: differs by {{ number_format($r['to_old'] - $r['interest'], $dp) }}</span>@endif
                            </td>
                            <td class="text-end">{{ number_format($r['interest'], $dp) }}</td>
                            <td class="text-end">{{ $r['ours'] === null ? '—' : number_format($r['ours'], $dp) }}</td>
                            <td class="text-end">{{ $r['old_balance'] === null ? '—' : number_format($r['old_balance'], $dp) }}</td>
                            <td class="text-end fw-semibold">{{ $r['status'] === 'ok' ? number_format($r['amount'], $dp) : '—' }}</td>
                            <td class="text-end pe-3">{{ $r['ours'] === null ? '—' : number_format($r['ours'] + ($r['status'] === 'ok' ? $r['amount'] : 0), $dp) }}</td>
                        </tr>
                    @endforeach
                    @foreach($preview['missing'] as $m)
                        <tr class="text-muted"><td class="ps-3">{{ $m->name }} <span class="badge bg-secondary-subtle text-secondary ms-1">member here, not on the report</span></td><td colspan="5"></td></tr>
                    @endforeach
                    </tbody>
                    <tfoot class="table-light fw-bold small">
                        <tr><td class="ps-3">Total ({{ $preview['count'] }} members)</td><td class="text-end">{{ number_format($preview['interest'], $dp) }}</td><td colspan="2"></td><td class="text-end">{{ number_format($preview['total'], $dp) }}</td><td class="pe-3"></td></tr>
                    </tfoot>
                </table>
            </div>
            <div class="card-footer d-flex flex-wrap justify-content-between gap-2">
                <form method="POST" action="{{ route('group-interest-bf.cancel') }}">@csrf<button class="btn btn-outline-secondary btn-sm">Cancel</button></form>
                @if($preview['total'] > 0)
                <form method="POST" action="{{ route('group-interest-bf.confirm') }}" onsubmit="return confirm('Post {{ number_format($preview['total'], 2) }} of interest brought forward to 31/07/2026 for {{ addslashes($g->name) }} ({{ $preview['count'] }} members)?')">
                    @csrf
                    <input type="hidden" name="expected_total" value="{{ $preview['total'] }}">
                    <button class="btn btn-success"><i class="bi bi-check2-circle me-1"></i>Post {{ number_format($preview['total'], $dp) }}</button>
                </form>
                @endif
            </div>
        </div>
        @endif

        <div class="card">
            <div class="card-header">Brought forward so far</div>
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead class="table-light"><tr><th class="ps-3">Group</th><th class="text-end">Members</th><th class="text-end">Interest</th><th>Journal</th><th class="pe-3"></th></tr></thead>
                    <tbody class="small">
                    @forelse($imported as $i)
                        <tr>
                            <td class="ps-3">{{ $i['group']->name ?? '—' }}</td>
                            <td class="text-end">{{ $i['members'] }}</td>
                            <td class="text-end">{{ number_format($i['total'], $dp) }}</td>
                            <td>@if($i['journal'])<a href="{{ route('transactions.show', $i['journal']) }}">{{ $i['journal']->reference }}</a>@endif</td>
                            <td class="pe-3 text-end">
                                @if($i['group'])
                                <form method="POST" action="{{ route('group-interest-bf.undo', $i['group']) }}" class="d-inline"
                                      onsubmit="const v = prompt('Type UNDO to delete the interest brought forward for this group (journal and member rows)'); if (v !== 'UNDO') return false; this.confirm.value = v;">
                                    @csrf
                                    <input type="hidden" name="confirm" value="">
                                    <button class="btn btn-sm btn-outline-danger py-0">Undo</button>
                                </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-center text-muted py-3">Nothing brought forward yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection
