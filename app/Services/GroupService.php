<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupTransaction;
use App\Models\SavingsAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class GroupService
{
    public function __construct(protected AccountingService $accounting) {}

    // ── Group CRUD ────────────────────────────────────────────────────────

    public function createGroup(array $data): Group
    {
        return DB::transaction(function () use ($data) {
            return Group::create([
                'group_number'          => Group::generateGroupNumber(),
                'name'                  => $data['name'],
                'group_type'            => $data['group_type'] ?? 'savings',
                'registration_date'     => $data['registration_date'],
                'membership_fee'        => $data['membership_fee'] ?? 0,
                'expected_contribution' => $data['expected_contribution'] ?? null,
                'contribution_cycle'    => $data['contribution_cycle'] ?? null,
                'monthly_interest_rate' => $data['monthly_interest_rate'] ?? 0,
                'gl_account_id'         => $data['gl_account_id'] ?? null,
                'status'                => 'active',
                'notes'                 => $data['notes'] ?? null,
                'created_by'            => auth()->id(),
            ]);
        });
    }

    public function updateGroup(Group $group, array $data): Group
    {
        $group->update([
            'name'                  => $data['name'],
            'registration_date'     => $data['registration_date'],
            'membership_fee'        => $data['membership_fee'] ?? $group->membership_fee,
            'expected_contribution' => $data['expected_contribution'] ?? $group->expected_contribution,
            'contribution_cycle'    => $data['contribution_cycle'] ?? $group->contribution_cycle,
            'monthly_interest_rate' => $data['monthly_interest_rate'] ?? $group->monthly_interest_rate,
            'gl_account_id'         => $data['gl_account_id'] ?? $group->gl_account_id,
            'status'                => $data['status'] ?? $group->status,
            'notes'                 => $data['notes'] ?? null,
        ]);

        // Keep the linked client record in sync with the group
        if ($group->client_id && $group->client) {
            $group->client->update([
                'name'   => $data['name'],
                'status' => $data['status'] ?? $group->status,
            ]);
        }

        return $group->fresh();
    }

    // ── Member Management ─────────────────────────────────────────────────

    public function addMember(Group $group, array $data): GroupMember
    {
        return DB::transaction(function () use ($group, $data) {
            $member = GroupMember::create([
                'group_id'    => $group->id,
                'client_id'   => $data['client_id'] ?? null,
                'name'        => $data['name'],
                'phone'       => $data['phone'] ?? null,
                'email'       => $data['email'] ?? null,
                'national_id' => $data['national_id'] ?? null,
                'balance'     => 0,
                'is_leader'   => !empty($data['is_leader']),
                'status'      => 'active',
                'created_by'  => auth()->id(),
            ]);

            if (!empty($data['portal_email'])) {
                $role = !empty($data['is_leader']) ? 'group_leader' : 'group_member';
                $user = User::firstOrCreate(
                    ['email' => $data['portal_email']],
                    [
                        'name'      => $data['name'],
                        'password'  => Hash::make('Welcome@123'),
                        'is_active' => true,
                    ]
                );
                if (!$user->hasRole($role)) {
                    $user->assignRole($role);
                }
                $member->update(['user_id' => $user->id]);
            }

            return $member;
        });
    }

    // ── Deposit ───────────────────────────────────────────────────────────

    public function depositIndividual(Group $group, GroupMember $member, float $amount, string $date, string $notes = 'Group deposit', ?int $paymentSourceAccountId = null): GroupTransaction
    {
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Deposit amount must be positive.');
        }
        if ((int) $member->group_id !== (int) $group->id) {
            throw new \InvalidArgumentException('Member does not belong to this group.');
        }

        return DB::transaction(function () use ($group, $member, $amount, $date, $notes, $paymentSourceAccountId) {
            $balBefore = (float) $member->balance;
            $balAfter  = round($balBefore + $amount, 2);

            $journal = $this->accounting->post(
                $date,
                "Group deposit — {$group->name} — {$member->name}",
                [
                    ['account_id' => $paymentSourceAccountId ?? $this->getCashAccountId(), 'debit' => $amount, 'credit' => 0,      'description' => $notes],
                    ['account_id' => $this->getGroupLiabilityAccountId($group), 'debit' => 0,   'credit' => $amount, 'description' => "Group member savings — {$member->name}"],
                ],
                'groups',
                $group->id
            );

            $member->update(['balance' => $balAfter]);

            return GroupTransaction::create([
                'group_id'               => $group->id,
                'member_id'              => $member->id,
                'type'                   => 'deposit',
                'posting_type'           => 'individual',
                'amount'                 => $amount,
                'balance_before'         => $balBefore,
                'balance_after'          => $balAfter,
                'transaction_date'       => $date,
                'notes'                  => $notes,
                'journal_transaction_id' => $journal->id,
                'created_by'             => auth()->id(),
            ]);
        });
    }

    public function depositGroupWideEqual(Group $group, float $totalAmount, string $date, string $notes = 'Group-wide deposit', ?int $paymentSourceAccountId = null): array
    {
        if ($totalAmount <= 0) {
            throw new \InvalidArgumentException('Total deposit must be positive.');
        }

        $members = $group->activeMembers()->orderBy('id')->get();
        if ($members->isEmpty()) {
            throw new \InvalidArgumentException('No active members to allocate deposit to.');
        }

        $n         = $members->count();
        $base      = round(floor(($totalAmount / $n) * 100) / 100, 2);
        $allocated = 0.0;
        $amounts   = [];

        foreach ($members as $i => $m) {
            $amounts[$m->id] = ($i === $n - 1) ? round($totalAmount - $allocated, 2) : $base;
            $allocated       += $amounts[$m->id];
        }

        return DB::transaction(function () use ($group, $members, $amounts, $totalAmount, $date, $notes, $paymentSourceAccountId) {
            $journal = $this->accounting->post(
                $date,
                "Group-wide deposit — {$group->name}",
                [
                    ['account_id' => $paymentSourceAccountId ?? $this->getCashAccountId(), 'debit' => $totalAmount, 'credit' => 0,           'description' => $notes],
                    ['account_id' => $this->getGroupLiabilityAccountId($group), 'debit' => 0,           'credit' => $totalAmount, 'description' => 'Group member savings — pooled'],
                ],
                'groups',
                $group->id
            );

            $txns = [];
            foreach ($members as $member) {
                $amt       = $amounts[$member->id];
                $balBefore = (float) $member->balance;
                $balAfter  = round($balBefore + $amt, 2);
                $member->update(['balance' => $balAfter]);

                $txns[] = GroupTransaction::create([
                    'group_id'               => $group->id,
                    'member_id'              => $member->id,
                    'type'                   => 'deposit',
                    'posting_type'           => 'equal_split',
                    'amount'                 => $amt,
                    'balance_before'         => $balBefore,
                    'balance_after'          => $balAfter,
                    'transaction_date'       => $date,
                    'notes'                  => $notes,
                    'journal_transaction_id' => $journal->id,
                    'created_by'             => auth()->id(),
                ]);
                $this->withdrawalFeeRow($group, $member, $fee, $date, $journal->id, 'equal_split');
            }
            return $txns;
        });
    }

    public function depositGroupWideCustom(Group $group, array $amounts, string $date, string $notes = 'Group deposit', ?int $paymentSourceAccountId = null): array
    {
        $totalAmount = round(array_sum($amounts), 2);
        if ($totalAmount <= 0) {
            throw new \InvalidArgumentException('Total deposit amount must be positive.');
        }

        return DB::transaction(function () use ($group, $amounts, $totalAmount, $date, $notes, $paymentSourceAccountId) {
            $journal = $this->accounting->post(
                $date,
                "Group deposit (custom) — {$group->name}",
                [
                    ['account_id' => $paymentSourceAccountId ?? $this->getCashAccountId(), 'debit' => $totalAmount, 'credit' => 0,           'description' => $notes],
                    ['account_id' => $this->getGroupLiabilityAccountId($group), 'debit' => 0,           'credit' => $totalAmount, 'description' => 'Group member savings'],
                ],
                'groups',
                $group->id
            );

            $txns = [];
            foreach ($amounts as $memberId => $amount) {
                if ($amount <= 0) continue;
                $member    = GroupMember::findOrFail($memberId);
                $balBefore = (float) $member->balance;
                $balAfter  = round($balBefore + $amount, 2);
                $member->update(['balance' => $balAfter]);

                $txns[] = GroupTransaction::create([
                    'group_id'               => $group->id,
                    'member_id'              => $member->id,
                    'type'                   => 'deposit',
                    'posting_type'           => 'custom',
                    'amount'                 => $amount,
                    'balance_before'         => $balBefore,
                    'balance_after'          => $balAfter,
                    'transaction_date'       => $date,
                    'notes'                  => $notes,
                    'journal_transaction_id' => $journal->id,
                    'created_by'             => auth()->id(),
                ]);
            }
            return $txns;
        });
    }

    // ── Withdrawal ────────────────────────────────────────────────────────

    public function withdrawIndividual(Group $group, GroupMember $member, float $amount, string $date, string $notes = 'Group withdrawal', ?int $paymentSourceAccountId = null, float $fee = 0): GroupTransaction
    {
        $fee = max(0, round($fee, 2));
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Withdrawal amount must be positive.');
        }
        if ((int) $member->group_id !== (int) $group->id) {
            throw new \InvalidArgumentException('Member does not belong to this group.');
        }
        if ((float) $member->balance < $amount + $fee - 0.001) {
            throw new \InvalidArgumentException('Insufficient member balance' . ($fee > 0 ? ' for the withdrawal and the ' . number_format($fee) . ' fee.' : '.'));
        }

        return DB::transaction(function () use ($group, $member, $amount, $date, $notes, $paymentSourceAccountId, $fee) {
            $balBefore = (float) $member->balance;
            $balAfter  = round($balBefore - $amount, 2);

            $journal = $this->accounting->post(
                $date,
                "Group withdrawal — {$group->name} — {$member->name}",
                [
                    ['account_id' => $this->getGroupLiabilityAccountId($group), 'debit' => $amount, 'credit' => 0,      'description' => "Reduce savings — {$member->name}"],
                    ['account_id' => $paymentSourceAccountId ?? $this->getCashAccountId(), 'debit' => 0,       'credit' => $amount, 'description' => $notes],
                    ...$this->withdrawalFeeLines($group, $fee),
                ],
                'groups',
                $group->id
            );

            $member->update(['balance' => $balAfter]);

            $tx = GroupTransaction::create([
                'group_id'               => $group->id,
                'member_id'              => $member->id,
                'type'                   => 'withdrawal',
                'posting_type'           => 'individual',
                'amount'                 => $amount,
                'balance_before'         => $balBefore,
                'balance_after'          => $balAfter,
                'transaction_date'       => $date,
                'notes'                  => $notes,
                'journal_transaction_id' => $journal->id,
                'created_by'             => auth()->id(),
            ]);
            $this->withdrawalFeeRow($group, $member, $fee, $date, $journal->id, 'individual');
            return $tx;
        });
    }

    public function withdrawGroupWideEqual(Group $group, float $totalAmount, string $date, string $notes = 'Group-wide withdrawal', ?int $paymentSourceAccountId = null, float $fee = 0): array
    {
        $fee = max(0, round($fee, 2));
        if ($totalAmount <= 0) {
            throw new \InvalidArgumentException('Total withdrawal must be positive.');
        }

        $members = $group->activeMembers()->orderBy('id')->get();
        if ($members->isEmpty()) {
            throw new \InvalidArgumentException('No active members in group.');
        }

        $n         = $members->count();
        $base      = round(floor(($totalAmount / $n) * 100) / 100, 2);
        $allocated = 0.0;
        $amounts   = [];

        foreach ($members as $i => $m) {
            $amounts[$m->id] = ($i === $n - 1) ? round($totalAmount - $allocated, 2) : $base;
            $allocated       += $amounts[$m->id];
        }

        foreach ($members as $m) {
            if ((float) $m->balance < $amounts[$m->id] + $fee - 0.001) {
                throw new \InvalidArgumentException("Equal split requires each member to have at least their share" . ($fee > 0 ? ' plus the fee' : '') . ". Insufficient: {$m->name}");
            }
        }

        return DB::transaction(function () use ($group, $members, $amounts, $totalAmount, $date, $notes, $paymentSourceAccountId, $fee) {
            $journal = $this->accounting->post(
                $date,
                "Group-wide withdrawal — {$group->name} (equal)",
                [
                    ['account_id' => $this->getGroupLiabilityAccountId($group), 'debit' => $totalAmount, 'credit' => 0,           'description' => 'Group savings payout'],
                    ['account_id' => $paymentSourceAccountId ?? $this->getCashAccountId(), 'debit' => 0,            'credit' => $totalAmount, 'description' => $notes],
                    ...$this->withdrawalFeeLines($group, $fee * $members->count()),
                ],
                'groups',
                $group->id
            );

            $txns = [];
            foreach ($members as $member) {
                $amt       = $amounts[$member->id];
                $balBefore = (float) $member->balance;
                $balAfter  = round($balBefore - $amt, 2);
                $member->update(['balance' => $balAfter]);

                $txns[] = GroupTransaction::create([
                    'group_id'               => $group->id,
                    'member_id'              => $member->id,
                    'type'                   => 'withdrawal',
                    'posting_type'           => 'equal_split',
                    'amount'                 => $amt,
                    'balance_before'         => $balBefore,
                    'balance_after'          => $balAfter,
                    'transaction_date'       => $date,
                    'notes'                  => $notes,
                    'journal_transaction_id' => $journal->id,
                    'created_by'             => auth()->id(),
                ]);
            }
            return $txns;
        });
    }

    public function withdrawGroupWideCustom(Group $group, array $memberIdToAmount, string $date, string $notes = 'Group-wide withdrawal', ?int $paymentSourceAccountId = null, float $fee = 0): array
    {
        $fee = max(0, round($fee, 2));
        $memberIdToAmount = array_filter($memberIdToAmount, fn ($a) => $a > 0);
        if (empty($memberIdToAmount)) {
            throw new \InvalidArgumentException('No withdrawal amounts provided.');
        }

        $totalAmount = round(array_sum($memberIdToAmount), 2);
        if ($totalAmount <= 0) {
            throw new \InvalidArgumentException('Total withdrawal must be positive.');
        }

        $members = $group->activeMembers()->whereIn('id', array_keys($memberIdToAmount))->get()->keyBy('id');
        foreach ($memberIdToAmount as $mid => $amt) {
            $member = $members->get($mid);
            if (!$member) {
                throw new \InvalidArgumentException('Invalid member id.');
            }
            if ((float) $member->balance < $amt + $fee - 0.001) {
                throw new \InvalidArgumentException("Insufficient balance for {$member->name}" . ($fee > 0 ? ' (withdrawal plus fee)' : '') . '.');
            }
        }

        return DB::transaction(function () use ($group, $memberIdToAmount, $members, $totalAmount, $date, $notes, $paymentSourceAccountId, $fee) {
            $journal = $this->accounting->post(
                $date,
                "Group-wide withdrawal — {$group->name} (custom)",
                [
                    ['account_id' => $this->getGroupLiabilityAccountId($group), 'debit' => $totalAmount, 'credit' => 0,           'description' => 'Group savings payout'],
                    ['account_id' => $paymentSourceAccountId ?? $this->getCashAccountId(), 'debit' => 0,            'credit' => $totalAmount, 'description' => $notes],
                    ...$this->withdrawalFeeLines($group, $fee * count($memberIdToAmount)),
                ],
                'groups',
                $group->id
            );

            $txns = [];
            foreach ($memberIdToAmount as $memberId => $amt) {
                if ($amt <= 0) continue;
                $member    = $members->get($memberId);
                $balBefore = (float) $member->balance;
                $balAfter  = round($balBefore - $amt, 2);
                $member->update(['balance' => $balAfter]);

                $txns[] = GroupTransaction::create([
                    'group_id'               => $group->id,
                    'member_id'              => $member->id,
                    'type'                   => 'withdrawal',
                    'posting_type'           => 'custom',
                    'amount'                 => $amt,
                    'balance_before'         => $balBefore,
                    'balance_after'          => $balAfter,
                    'transaction_date'       => $date,
                    'notes'                  => $notes,
                    'journal_transaction_id' => $journal->id,
                    'created_by'             => auth()->id(),
                ]);
                $this->withdrawalFeeRow($group, $member, $fee, $date, $journal->id, 'custom');
            }
            return $txns;
        });
    }

    // ── Monthly Interest ──────────────────────────────────────────────────

    public function postMonthlyInterest(Group $group, string $date, ?string $notes = null): array
    {
        $rate = (float) $group->monthly_interest_rate;
        if ($rate <= 0) {
            throw new \InvalidArgumentException('Group monthly interest rate is not set.');
        }

        $members = $group->activeMembers()->where('balance', '>', 0)->orderBy('id')->get();
        if ($members->isEmpty()) {
            throw new \InvalidArgumentException('No members with positive balances to receive interest.');
        }

        $rows          = [];
        $totalInterest = 0.0;

        foreach ($members as $m) {
            $interest      = round((float) $m->balance * ($rate / 100), 2);
            if ($interest <= 0) continue;
            $rows[]        = ['member' => $m, 'interest' => $interest];
            $totalInterest += $interest;
        }

        if ($totalInterest <= 0) {
            throw new \InvalidArgumentException('No interest to post — check member balances and rate.');
        }

        $desc = $notes ?? "Monthly group interest — {$group->name} @ {$rate}%";

        return DB::transaction(function () use ($group, $rows, $totalInterest, $date, $desc) {
            $journal = $this->accounting->post(
                $date,
                $desc,
                [
                    ['account_id' => $this->getInterestExpenseAccountId(),      'debit' => $totalInterest, 'credit' => 0,             'description' => 'Interest on group member savings'],
                    ['account_id' => $this->getGroupLiabilityAccountId($group), 'debit' => 0,             'credit' => $totalInterest, 'description' => 'Group member interest credit'],
                ],
                'groups',
                $group->id
            );

            $txns = [];
            foreach ($rows as $row) {
                $member    = $row['member'];
                $interest  = $row['interest'];
                $balBefore = (float) $member->balance;
                $balAfter  = round($balBefore + $interest, 2);
                $member->update(['balance' => $balAfter]);

                $txns[] = GroupTransaction::create([
                    'group_id'               => $group->id,
                    'member_id'              => $member->id,
                    'type'                   => 'interest',
                    'posting_type'           => 'individual',
                    'amount'                 => $interest,
                    'balance_before'         => $balBefore,
                    'balance_after'          => $balAfter,
                    'transaction_date'       => $date,
                    'notes'                  => $desc,
                    'journal_transaction_id' => $journal->id,
                    'created_by'             => auth()->id(),
                ]);
            }
            return $txns;
        });
    }

    // ── Month-end group interest (Accounting → Running Interest → Groups) ─

    public const MONTH_END_NOTE = 'Month-end interest';

    /** Annual rate (%) paid on every savings group member's month-end balance (setting group_interest_rate, default 7). */
    public function monthEndRate(): float
    {
        return (float) \App\Models\SystemSetting::get('group_interest_rate', 7);
    }

    /**
     * Preview for one month end: each savings group's active members with their balance at that date and
     * interest = balance × annual rate ÷ 12 (whole balance, no threshold). Groups already run for that month end
     * are flagged 'done'.
     */
    public function monthEndInterest(string $monthEnd): array
    {
        $rate   = $this->monthEndRate();
        $groups = Group::where(fn ($q) => $q->whereNull('group_type')->orWhere('group_type', '!=', 'pooled'))->orderBy('name')->get();
        $done   = GroupTransaction::where('type', 'interest')->whereDate('transaction_date', $monthEnd)
            ->where('notes', 'like', self::MONTH_END_NOTE . '%')->distinct()->pluck('group_id')->map(fn ($id) => (int) $id)->all();
        $sign   = fn ($t) => in_array($t->type, ['deposit', 'interest'], true) ? (float) $t->amount : -(float) $t->amount;

        $out = [];
        foreach ($groups as $group) {
            $after = GroupTransaction::where('group_id', $group->id)->whereDate('transaction_date', '>', $monthEnd)->get();
            $rows  = [];
            foreach ($group->activeMembers()->orderBy('name')->get() as $m) {
                $bal = round((float) $m->balance - $after->filter(fn ($t) => (int) $t->member_id === (int) $m->id)->sum($sign), 2);
                $interest = $bal > 0 ? round($bal * $rate / 100 / 12, 2) : 0.0;
                if ($interest > 0) {
                    $rows[] = ['member' => $m, 'balance' => $bal, 'interest' => $interest];
                }
            }
            $out[] = [
                'group'    => $group,
                'rows'     => $rows,
                'balance'  => round(array_sum(array_column($rows, 'balance')), 2),
                'interest' => round(array_sum(array_column($rows, 'interest')), 2),
                'done'     => in_array((int) $group->id, $done, true),
            ];
        }
        return $out;
    }

    /** Posts the month-end interest for every group not yet run for that date: one 'groups' journal per group. Returns the total. */
    public function runMonthEndInterest(string $monthEnd): float
    {
        $rate    = $this->monthEndRate();
        $preview = collect($this->monthEndInterest($monthEnd))->filter(fn ($g) => !$g['done'] && $g['interest'] > 0);
        if ($preview->isEmpty()) {
            throw new \InvalidArgumentException('No group interest to post for this month end (already run, or no balances).');
        }
        $label = \Carbon\Carbon::parse($monthEnd)->format('d M Y');
        $desc  = self::MONTH_END_NOTE . " {$label} @ {$rate}% p.a.";

        return DB::transaction(function () use ($preview, $monthEnd, $desc, $label, $rate) {
            $total = 0.0;
            foreach ($preview as $g) {
                $group   = $g['group'];
                $journal = $this->accounting->post($monthEnd, "Group interest — {$group->name} — month end {$label} @ {$rate}% p.a.", [
                    ['account_id' => $this->getInterestExpenseAccountId(),      'debit' => $g['interest'], 'credit' => 0,             'description' => 'Interest on group member savings'],
                    ['account_id' => $this->getGroupLiabilityAccountId($group), 'debit' => 0,             'credit' => $g['interest'], 'description' => 'Group member interest credit'],
                ], 'groups', $group->id);

                foreach ($g['rows'] as $row) {
                    $member    = $row['member']->fresh();
                    $balBefore = (float) $member->balance;
                    $balAfter  = round($balBefore + $row['interest'], 2);
                    $member->update(['balance' => $balAfter]);
                    GroupTransaction::create([
                        'group_id' => $group->id, 'member_id' => $member->id, 'type' => 'interest', 'posting_type' => 'individual',
                        'amount' => $row['interest'], 'balance_before' => $balBefore, 'balance_after' => $balAfter,
                        'transaction_date' => $monthEnd, 'notes' => $desc . ' on ' . number_format($row['balance'], 2),
                        'journal_transaction_id' => $journal->id, 'created_by' => auth()->id(),
                    ]);
                }
                $total += $g['interest'];
            }
            \App\Models\AuditLog::record('group_interest_run', "Ran group month-end interest {$label} @ {$rate}% p.a.: " . number_format($total, 2) . " for {$preview->count()} groups", 'groups');
            return round($total, 2);
        });
    }

    /** Month-end runs posted so far, newest first. */
    public function monthEndRuns(): \Illuminate\Support\Collection
    {
        return GroupTransaction::where('type', 'interest')->where('notes', 'like', self::MONTH_END_NOTE . '%')
            ->orderByDesc('transaction_date')->get()
            ->groupBy(fn ($t) => $t->transaction_date->toDateString())
            ->map(fn ($c, $date) => [
                'date'    => $date,
                'groups'  => $c->pluck('group_id')->unique()->count(),
                'members' => $c->count(),
                'total'   => round($c->sum('amount'), 2),
            ])->values();
    }

    /** Deletes one month end's group interest: journals (and any reversal), interest rows, member balances put back. */
    public function undoMonthEndInterest(string $monthEnd): void
    {
        $txns = GroupTransaction::where('type', 'interest')->whereDate('transaction_date', $monthEnd)
            ->where('notes', 'like', self::MONTH_END_NOTE . '%')->get();
        if ($txns->isEmpty()) {
            throw new \InvalidArgumentException('Nothing to undo for that month end.');
        }
        DB::transaction(function () use ($txns, $monthEnd) {
            foreach ($txns as $t) {
                GroupMember::whereKey($t->member_id)->decrement('balance', $t->amount);
                $t->delete();
            }
            foreach ($txns->pluck('journal_transaction_id')->filter()->unique() as $jid) {
                if ($tx = \App\Models\Transaction::find($jid)) {
                    if ($tx->reversed_by) {
                        \App\Models\Transaction::whereKey($tx->reversed_by)->delete();
                    }
                    $tx->delete();
                }
            }
            \App\Models\AuditLog::record('group_interest_undone', 'Undid group month-end interest ' . \Carbon\Carbon::parse($monthEnd)->format('d M Y') . ': ' . number_format($txns->sum('amount'), 2) . ' — journals and interest rows deleted', 'groups');
        });
    }

    // ── Pooled Group ──────────────────────────────────────────────────────

    public function contributePooled(Group $group, GroupMember $member, float $amount, string $date, string $reference = '', string $notes = ''): GroupTransaction
    {
        if ($amount <= 0) throw new \InvalidArgumentException('Contribution amount must be positive.');
        if ((int) $member->group_id !== (int) $group->id) throw new \InvalidArgumentException('Member does not belong to this group.');

        return DB::transaction(function () use ($group, $member, $amount, $date, $reference, $notes) {
            $desc    = $notes ?: "Pooled contribution — {$group->name} — {$member->name}";
            $journal = $this->accounting->post(
                $date, $desc,
                [
                    ['account_id' => $this->getCashAccountId(),                 'debit' => $amount, 'credit' => 0,      'description' => $desc],
                    ['account_id' => $this->getGroupLiabilityAccountId($group), 'debit' => 0,       'credit' => $amount, 'description' => "Pool contribution — {$member->name}"],
                ],
                'groups', $group->id
            );

            $memberBalBefore = (float) $member->balance;
            $memberBalAfter  = round($memberBalBefore + $amount, 2);
            $member->update(['balance' => $memberBalAfter]);

            $poolBefore = (float) $group->pool_balance;
            $poolAfter  = round($poolBefore + $amount, 2);
            $group->update(['pool_balance' => $poolAfter]);

            return GroupTransaction::create([
                'group_id'               => $group->id,
                'member_id'              => $member->id,
                'type'                   => 'deposit',
                'posting_type'           => 'individual',
                'amount'                 => $amount,
                'balance_before'         => $poolBefore,
                'balance_after'          => $poolAfter,
                'transaction_date'       => $date,
                'reference'              => $reference ?: null,
                'notes'                  => $notes ?: $desc,
                'journal_transaction_id' => $journal->id,
                'created_by'             => auth()->id(),
            ]);
        });
    }

    /**
     * One member's statement like a savings statement: oldest first, an opening balance (brought forward before
     * $from, or the balance the member had before their first recorded transaction), a running balance per row and
     * the closing balance. Anchored on the member's current balance and walked back, so it always agrees with the
     * system — the stored balance_after on each row is not used (it is wrong for back-dated entries).
     * Rows get ->running and ->is_out set.
     */
    public function memberStatement(GroupMember $member, ?string $from = null, ?string $to = null): array
    {
        $sign = fn ($t) => in_array($t->type, ['deposit', 'interest'], true) ? (float) $t->amount : -(float) $t->amount;
        // Month-end interest is worked on the day's closing balance, so it comes last on its date
        $all = GroupTransaction::where('group_id', $member->group_id)->where('member_id', $member->id)
            ->orderBy('transaction_date')->orderByRaw("type = 'interest'")->orderBy('id')->get();
        $after  = $all->filter(fn ($t) => $to && $t->transaction_date->toDateString() > $to);
        $period = $all->filter(fn ($t) => (!$from || $t->transaction_date->toDateString() >= $from)
            && (!$to || $t->transaction_date->toDateString() <= $to))->values();

        $closing = round((float) $member->balance - $after->sum($sign), 2);
        $opening = round($closing - $period->sum($sign), 2);
        $running = $opening;
        foreach ($period as $t) {
            $running = round($running + $sign($t), 2);
            $t->running = $running;
            $t->is_out  = $sign($t) < 0;
        }

        return [
            'from' => $from, 'to' => $to, 'opening' => $opening, 'closing' => $closing, 'rows' => $period,
            'deposits'    => round($period->where('type', 'deposit')->sum('amount'), 2),
            'interest'    => round($period->where('type', 'interest')->sum('amount'), 2),
            'withdrawals' => round($period->filter(fn ($t) => !in_array($t->type, ['deposit', 'interest'], true))->sum('amount'), 2),
        ];
    }

    /**
     * Group statement for a period. Money in: deposit, interest; money out: withdrawal, transfer_out
     * (anything else counts as out). Balances are anchored on today's balances (members' balance,
     * pooled groups' pool_balance) and walked back, so closing figures always agree with the system.
     * Pool payouts (member_id null) only move the pool.
     */
    public function statement(Group $group, string $from, string $to): array
    {
        $sign = fn ($t) => in_array($t->type, ['deposit', 'interest'], true) ? (float) $t->amount : -(float) $t->amount;
        $all = GroupTransaction::where('group_id', $group->id)->orderBy('transaction_date')->orderBy('id')->get();
        $after  = $all->filter(fn ($t) => $t->transaction_date->toDateString() > $to);
        $period = $all->filter(fn ($t) => $t->transaction_date->toDateString() >= $from && $t->transaction_date->toDateString() <= $to);

        $members = $group->members()->orderByDesc('is_leader')->orderBy('name')->get()->map(function ($m) use ($after, $period, $sign) {
            $mine = fn ($c) => $c->filter(fn ($t) => (int) $t->member_id === (int) $m->id);
            $closing = round((float) $m->balance - $mine($after)->sum($sign), 2);
            $p = $mine($period);
            $in = fn ($type) => round($p->where('type', $type)->sum('amount'), 2);
            $out = round($p->filter(fn ($t) => !in_array($t->type, ['deposit', 'interest'], true))->sum('amount'), 2);
            return [
                'name' => $m->name, 'phone' => $m->phone, 'leader' => (bool) $m->is_leader, 'status' => $m->status,
                'opening' => round($closing - $p->sum($sign), 2), 'deposits' => $in('deposit'), 'interest' => $in('interest'),
                'withdrawals' => $out, 'closing' => $closing,
            ];
        })->filter(fn ($m) => $m['status'] === 'active' || abs($m['opening']) > 0.005 || abs($m['closing']) > 0.005 || $m['deposits'] || $m['withdrawals'] || $m['interest'])->values();

        if ($group->isPooled()) {
            $closing = round((float) $group->pool_balance - $after->sum($sign), 2);
            $opening = round($closing - $period->sum($sign), 2);
        } else {
            $closing = round($members->sum('closing'), 2);
            $opening = round($members->sum('opening'), 2);
        }
        $memberNames = $group->members()->pluck('name', 'id');

        return [
            'from' => $from, 'to' => $to, 'opening' => $opening, 'closing' => $closing,
            'deposits' => round($period->where('type', 'deposit')->sum('amount'), 2),
            'interest' => round($period->where('type', 'interest')->sum('amount'), 2),
            'withdrawals' => round($period->filter(fn ($t) => !in_array($t->type, ['deposit', 'interest'], true))->sum('amount'), 2),
            'members' => $members,
            'transactions' => $period->map(fn ($t) => [
                'date' => $t->transaction_date->toDateString(),
                'member' => $t->member_id ? ($memberNames[$t->member_id] ?? '—') : 'Group pool',
                'type' => $t->type, 'reference' => $t->reference, 'notes' => $t->notes,
                'in' => in_array($t->type, ['deposit', 'interest'], true) ? (float) $t->amount : 0.0,
                'out' => in_array($t->type, ['deposit', 'interest'], true) ? 0.0 : (float) $t->amount,
            ])->values(),
        ];
    }

    public function withdrawPooled(Group $group, float $amount, string $date, string $purpose, string $reference = ''): GroupTransaction
    {
        if ($amount <= 0) throw new \InvalidArgumentException('Withdrawal amount must be positive.');
        if ((float) $group->pool_balance < $amount - 0.001) throw new \InvalidArgumentException('Insufficient group pool balance.');

        return DB::transaction(function () use ($group, $amount, $date, $purpose, $reference) {
            $journal = $this->accounting->post(
                $date, "Pool withdrawal — {$group->name} — {$purpose}",
                [
                    ['account_id' => $this->getGroupLiabilityAccountId($group), 'debit' => $amount, 'credit' => 0,      'description' => "Pool payout — {$purpose}"],
                    ['account_id' => $this->getCashAccountId(),                 'debit' => 0,       'credit' => $amount, 'description' => $purpose],
                ],
                'groups', $group->id
            );

            $poolBefore = (float) $group->pool_balance;
            $poolAfter  = round($poolBefore - $amount, 2);
            $group->update(['pool_balance' => $poolAfter]);

            return GroupTransaction::create([
                'group_id'               => $group->id,
                'member_id'              => null,
                'type'                   => 'withdrawal',
                'posting_type'           => 'individual',
                'amount'                 => $amount,
                'balance_before'         => $poolBefore,
                'balance_after'          => $poolAfter,
                'transaction_date'       => $date,
                'reference'              => $reference ?: null,
                'notes'                  => $purpose,
                'journal_transaction_id' => $journal->id,
                'created_by'             => auth()->id(),
            ]);
        });
    }

    // ── Transfer to Savings Account ───────────────────────────────────────

    public function transferToSavings(Group $group, GroupMember $member, SavingsAccount $savingsAccount, float $amount, string $date, string $notes = ''): array
    {
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Transfer amount must be positive.');
        }
        if ((int) $member->group_id !== (int) $group->id) {
            throw new \InvalidArgumentException('Member does not belong to this group.');
        }
        if ((float) $member->balance < $amount - 0.001) {
            throw new \InvalidArgumentException('Insufficient group member balance.');
        }
        if ($savingsAccount->status !== 'active') {
            throw new \InvalidArgumentException('Target savings account is not active.');
        }
        // Note: transfer is allowed to any active savings account — not restricted to member's own client

        $description = $notes ?: "Transfer from group {$group->name} to savings {$savingsAccount->account_number}";

        return DB::transaction(function () use ($group, $member, $savingsAccount, $amount, $date, $description) {
            $savingsProduct = $savingsAccount->product;

            // Journal: DR Group Liability (reduce group balance) / CR Savings Liability (increase savings balance)
            $journal = $this->accounting->post(
                $date,
                "Group→Savings transfer — {$member->name}",
                [
                    ['account_id' => $this->getGroupLiabilityAccountId($group),         'debit' => $amount, 'credit' => 0,      'description' => "Transfer out — {$member->name}"],
                    ['account_id' => $savingsProduct->savings_liability_account_id,      'debit' => 0,       'credit' => $amount, 'description' => "Transfer in — {$savingsAccount->account_number}"],
                ],
                'groups',
                $group->id
            );

            // Reduce group member balance
            $groupBalBefore = (float) $member->balance;
            $groupBalAfter  = round($groupBalBefore - $amount, 2);
            $member->update(['balance' => $groupBalAfter]);

            // Create group transaction record (withdrawal type)
            $groupTxn = GroupTransaction::create([
                'group_id'               => $group->id,
                'member_id'              => $member->id,
                'type'                   => 'transfer_out',
                'posting_type'           => 'individual',
                'amount'                 => $amount,
                'balance_before'         => $groupBalBefore,
                'balance_after'          => $groupBalAfter,
                'transaction_date'       => $date,
                'notes'                  => $description,
                'journal_transaction_id' => $journal->id,
                'created_by'             => auth()->id(),
            ]);

            // Increase savings account balance
            $savBalBefore = (float) $savingsAccount->balance;
            $savBalAfter  = round($savBalBefore + $amount, 2);
            $savingsAccount->update(['balance' => $savBalAfter]);

            $savingsTxn = \App\Models\SavingsTransaction::create([
                'savings_account_id' => $savingsAccount->id,
                'transaction_type'   => 'deposit',
                'amount'             => $amount,
                'balance_before'     => $savBalBefore,
                'balance_after'      => $savBalAfter,
                'transaction_date'   => $date,
                'reference'          => $journal->reference,
                'description'        => "Transfer from group {$group->name} — {$member->name}",
                'transaction_id'     => $journal->id,
                'created_by'         => auth()->id(),
            ]);

            return [$groupTxn, $savingsTxn];
        });
    }

    // ── Withdrawal fee (old system: 5,000 per member withdrawal) ─────────

    public const WITHDRAWAL_FEE_NOTE = 'Withdrawal fee';

    /** Default fee per member withdrawal (setting group_withdrawal_fee, default 5,000 as the old system charged). */
    public function withdrawalFee(): float
    {
        return (float) \App\Models\SystemSetting::get('group_withdrawal_fee', 5000);
    }

    /** Journal lines for a withdrawal fee: DR group savings / CR 4006 Withdrawal Fee Income. */
    protected function withdrawalFeeLines(Group $group, float $total): array
    {
        if ($total <= 0) {
            return [];
        }
        return [
            ['account_id' => $this->getGroupLiabilityAccountId($group), 'debit' => $total, 'credit' => 0, 'description' => 'Withdrawal fee'],
            ['account_id' => $this->getWithdrawalFeeIncomeAccountId(), 'debit' => 0, 'credit' => $total, 'description' => 'Group withdrawal fee income'],
        ];
    }

    /** The member's fee line (type withdrawal, notes "Withdrawal fee"), same journal as the withdrawal. */
    protected function withdrawalFeeRow(Group $group, GroupMember $member, float $fee, string $date, int $journalId, string $postingType, ?string $notes = null): ?GroupTransaction
    {
        if ($fee <= 0) {
            return null;
        }
        $member->refresh();
        $before = (float) $member->balance;
        $after  = round($before - $fee, 2);
        $member->update(['balance' => $after]);
        return GroupTransaction::create([
            'group_id' => $group->id, 'member_id' => $member->id, 'type' => 'withdrawal', 'posting_type' => $postingType,
            'amount' => $fee, 'balance_before' => $before, 'balance_after' => $after, 'transaction_date' => $date,
            'notes' => $notes ?: self::WITHDRAWAL_FEE_NOTE, 'journal_transaction_id' => $journalId, 'created_by' => auth()->id(),
        ]);
    }

    /** A withdrawal fee on its own (e.g. a fee missed on an earlier withdrawal). May take the balance below 0. */
    public function chargeWithdrawalFee(Group $group, GroupMember $member, float $fee, string $date, ?string $notes = null): GroupTransaction
    {
        $fee = round($fee, 2);
        if ($fee <= 0) {
            throw new \InvalidArgumentException('The fee must be more than 0.');
        }
        if ((int) $member->group_id !== (int) $group->id) {
            throw new \InvalidArgumentException('Member does not belong to this group.');
        }
        $notes = trim((string) $notes) !== '' ? self::WITHDRAWAL_FEE_NOTE . ' — ' . trim($notes) : self::WITHDRAWAL_FEE_NOTE;
        return DB::transaction(function () use ($group, $member, $fee, $date, $notes) {
            $journal = $this->accounting->post($date, "Group withdrawal fee — {$group->name} — {$member->name}", $this->withdrawalFeeLines($group, $fee), 'groups', $group->id);
            $row = $this->withdrawalFeeRow($group, $member, $fee, $date, $journal->id, 'individual', $notes);
            \App\Models\AuditLog::record('group_withdrawal_fee', "Withdrawal fee " . number_format($fee) . " charged to {$member->name} ({$group->name}) on {$date}", 'groups');
            return $row;
        });
    }

    protected function getWithdrawalFeeIncomeAccountId(): int
    {
        return Account::where('account_code', '4006')->value('id')
            ?? throw new \RuntimeException('Withdrawal Fee Income account (4006) not found.');
    }

    // ── GL Helpers ────────────────────────────────────────────────────────

    protected function getCashAccountId(): int
    {
        return Account::where('account_code', '1001')->value('id')
            ?? throw new \RuntimeException('Cash account (1001) not found.');
    }

    public function getGroupLiabilityAccountId(Group $group): int
    {
        if ($group->gl_account_id) {
            return $group->gl_account_id;
        }
        return Account::where('account_code', '2005')->value('id')
            ?? throw new \RuntimeException('Group Member Savings account (2005) not found. Run migrations.');
    }

    protected function getInterestExpenseAccountId(): int
    {
        return Account::where('account_code', '5010')->value('id')
            ?? throw new \RuntimeException('Interest Expense — Groups (5010) not found. Run migrations.');
    }
}
