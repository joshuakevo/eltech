{{-- Waive penalty (permission: correct loans): pop-up + waivers list. Included from loans/show. --}}
@php
    $pwSvc = app(\App\Services\LoanPenaltyWaiverService::class);
    $pwRows = $pwSvc->waivable($loan);
    $pwList = \App\Models\LoanPenaltyWaiver::with('createdBy')->where('loan_id', $loan->id)->orderByDesc('id')->get();
@endphp

@if($pwList->isNotEmpty())
<div class="card mb-3">
    <div class="card-header fw-semibold"><i class="bi bi-eraser me-1"></i>Penalty Waivers</div>
    <div class="table-responsive">
        <table class="table table-sm mb-0 align-middle small">
            <thead><tr><th class="ps-3">Date</th><th>Installments</th><th class="text-end">Waived</th><th>Reason</th><th>By</th><th class="pe-3"></th></tr></thead>
            <tbody>
            @foreach($pwList as $w)
                <tr class="{{ $w->status !== 'applied' ? 'text-muted' : '' }}">
                    <td class="ps-3">{{ $w->waive_date->format('d M Y') }}
                        @if($w->status === 'reversed')<span class="badge bg-secondary ms-1">Undone</span>@elseif($w->status === 'cleared')<span class="badge bg-secondary ms-1">Cleared by reset</span>@endif
                    </td>
                    <td>{{ collect($w->lines)->pluck('installment_no')->map(fn ($n) => '#' . $n)->implode(', ') }}</td>
                    <td class="text-end fw-semibold">{{ number_format($w->amount, $dp) }}</td>
                    <td style="max-width:300px" class="text-truncate" title="{{ $w->reason }}">{{ $w->reason }}</td>
                    <td>{{ $w->createdBy->name ?? '—' }}<div class="text-muted" style="font-size:.7rem">{{ $w->created_at->format('d M Y H:i') }}</div></td>
                    <td class="pe-3 text-end">
                        @can('correct loans')
                        @if($w->status === 'applied')
                            @php $pwBlock = $pwSvc->undoBlockReason($w); @endphp
                            <form method="POST" action="{{ route('loans.penalty-waive.undo', [$loan, $w]) }}" class="d-inline" onsubmit="return confirm('Undo this waiver? The penalty will be owed again.')">
                                @csrf
                                <button class="btn btn-sm btn-outline-secondary py-0" @disabled($pwBlock) title="{{ $pwBlock }}"><i class="bi bi-arrow-counterclockwise me-1"></i>Undo</button>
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

@can('correct loans')
<div class="modal fade" id="penaltyWaiveModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <form method="POST" action="{{ route('loans.penalty-waive', $loan) }}" class="modal-content" onsubmit="return confirm('Waive the ticked penalties?')">
            @csrf
            <div class="modal-header">
                <h6 class="modal-title fw-bold"><i class="bi bi-eraser me-1 text-danger"></i>Waive penalty — {{ $loan->loan_number }}</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body small">
                <p class="text-muted mb-2">Forgives late / missed-installment penalties. <strong>No journal</strong> — a penalty only becomes income when it is paid.
                    A penalty not charged yet is charged and waived together, so it is not charged again. Lower the amount to waive only part of it.</p>
                @if($pwRows)
                <table class="table table-sm align-middle mb-2">
                    <thead class="table-light"><tr><th style="width:32px"></th><th>Installment</th><th>Due</th><th>Status</th><th class="text-end">Penalty owed</th><th class="text-end" style="width:160px">Waive</th></tr></thead>
                    <tbody>
                    @foreach($pwRows as $sid => $r)
                        <tr>
                            <td><input type="checkbox" class="form-check-input" name="waive[]" value="{{ $sid }}" checked></td>
                            <td>#{{ $r['schedule']->installment_no }}</td>
                            <td>{{ $r['schedule']->due_date->format('d M Y') }}</td>
                            <td>{{ $r['charged'] ? 'charged' : 'overdue, not charged yet' }}</td>
                            <td class="text-end">{{ number_format($r['owed'], $dp) }}</td>
                            <td><input type="number" step="0.01" min="0" max="{{ $r['owed'] }}" name="amounts[{{ $sid }}]" value="{{ $r['owed'] + 0 }}" class="form-control form-control-sm text-end"></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
                @else
                    <div class="alert alert-secondary py-2">No installment penalty is owed on this loan right now.</div>
                @endif
                @if($loan->penalty_brought_forward > 0)
                    <div class="text-muted mb-2">Penalty brought forward from the old system ({{ number_format($loan->penalty_brought_forward, $dp) }}) is changed with the <strong>Penalty b/f</strong> button.</div>
                @endif
                <div class="row g-2">
                    <div class="col-md-4">
                        <label class="form-label fw-semibold mb-1">Waiver date</label>
                        <input type="date" name="waive_date" class="form-control form-control-sm" value="{{ today()->toDateString() }}" max="{{ today()->toDateString() }}" required>
                    </div>
                    <div class="col-md-8">
                        <label class="form-label fw-semibold mb-1">Reason <span class="text-danger">*</span></label>
                        <input type="text" name="reason" class="form-control form-control-sm" maxlength="500" required placeholder="e.g. Approved by credit manager - term captured wrongly">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button class="btn btn-danger" @disabled(!$pwRows)><i class="bi bi-eraser me-1"></i>Waive</button>
            </div>
        </form>
    </div>
</div>
@endcan
