<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupTransaction;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;

/**
 * Group interest earned in the old system from 1 January to 31/07/2026 ("Month End Interest" / "Interest Auto Comp"
 * lines on the old Group Detailed Report). The transfer brought each member's balance across WITHOUT that interest
 * and left it in 2016 Group Interest Payable; this puts it on the members' group statements:
 * one 'groups' journal per group DR 2016 / CR group liability, dated 31/07/2026, and one interest row per member
 * "Interest brought forward to 31/07/2026" (reversing the journal removes the rows and takes it off the balances).
 */
class GroupInterestBroughtForwardService
{
    public const DATE       = '2026-07-31';
    public const YEAR_START = '2026-01-01';
    public const NOTE       = 'Interest brought forward to 31/07/2026';

    public function __construct(protected AccountingService $accounting, protected GroupService $groups) {}

    /**
     * Reads the old "Group Detailed Report" PDF: a member header row (code, name) followed by transactions,
     * each a date row (date, payment details, vno) and an amounts row (group id, amount, 0, running balance, id).
     * Returns per member: code, name, interest (interest lines 1 Jan – 31 Jul 2026), lines, old balance at 31/07/2026.
     */
    public function parsePdf(string $pdf): array
    {
        $members = [];
        $cur = null;
        $pending = null;
        foreach (\App\Support\PdfTextRows::rows($pdf) as $cells) {
            $cells = array_values(array_filter(array_map(fn ($c) => trim(preg_replace('/\s+/', ' ', $c)), $cells), fn ($c) => $c !== ''));
            if (!$cells) {
                continue;
            }
            if (count($cells) === 2 && preg_match('/^[A-Z]{2}\d{5}$/', $cells[0]) && !preg_match('/\d/', $cells[1])) {
                $cur = $cells[0];
                $members[$cur] ??= ['code' => $cur, 'name' => $cells[1], 'interest' => 0.0, 'lines' => 0, 'old_balance' => 0.0, 'rows' => 0];
                $pending = null;
                continue;
            }
            if ($cur === null) {
                continue;
            }
            if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $cells[0], $d)) {
                $pending = ['date' => "{$d[3]}-{$d[2]}-{$d[1]}", 'details' => $cells[1] ?? ''];
                continue;
            }
            if ($pending && count($cells) >= 4 && preg_match('/^\d{1,4}$/', $cells[0]) && is_numeric($amt = str_replace(',', '', $cells[1]))) {
                $amount = (float) $amt;
                $m = &$members[$cur];
                $m['rows']++;
                if ($pending['date'] <= self::DATE) {
                    $m['old_balance'] = round($m['old_balance'] + $amount, 2);
                    if ($pending['date'] >= self::YEAR_START && stripos($pending['details'], 'interest') !== false) {
                        $m['interest'] = round($m['interest'] + $amount, 2);
                        $m['lines']++;
                    }
                }
                unset($m);
                $pending = null;
            }
        }
        return array_values(array_filter($members, fn ($m) => $m['rows'] > 0));
    }

    /** CSV: name, interest — optional code and old_balance columns (header row required). */
    public function parseCsv(string $path): array
    {
        $fh = fopen($path, 'r');
        $head = array_map(fn ($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), fgetcsv($fh) ?: []);
        $col = fn ($names) => collect($names)->map(fn ($n) => array_search($n, $head, true))->first(fn ($i) => $i !== false);
        $iName = $col(['name', 'member', 'member_name']);
        $iCode = $col(['code', 'member_code', 'client_number']);
        $iInt  = $col(['interest', 'save_int', 'amount']);
        $iBal  = $col(['old_balance', 'balance']);
        if ($iInt === null || ($iName === null && $iCode === null)) {
            throw new \InvalidArgumentException('The CSV needs a header row with name (or code) and interest columns.');
        }
        $out = [];
        while (($r = fgetcsv($fh)) !== false) {
            $num = fn ($i) => $i === null ? null : (float) str_replace([',', ' '], '', (string) ($r[$i] ?? ''));
            $name = $iName !== null ? trim((string) ($r[$iName] ?? '')) : '';
            $code = $iCode !== null ? trim((string) ($r[$iCode] ?? '')) : '';
            if ($name === '' && $code === '') {
                continue;
            }
            $out[] = ['code' => $code, 'name' => $name, 'interest' => round((float) $num($iInt), 2), 'lines' => null,
                'old_balance' => $iBal !== null ? round((float) $num($iBal), 2) : null, 'rows' => 1];
        }
        fclose($fh);
        return $out;
    }

    /** "Wejuli  Quentine" and "Quentine Wejuli" both match. */
    public static function nameKey(string $name): string
    {
        $words = preg_split('/\s+/', trim(preg_replace('/[^a-z ]/', ' ', strtolower($name))), -1, PREG_SPLIT_NO_EMPTY);
        sort($words);
        return implode(' ', $words);
    }

    /** Member codes from the transfer file (code → name), used when a name on the report doesn't match. */
    protected function transferCodes(): array
    {
        $path = database_path('data/statement_migration_2026_07_31.json');
        if (!is_file($path)) {
            return [];
        }
        $map = [];
        foreach (json_decode((string) file_get_contents($path), true)['groups'] ?? [] as $g) {
            foreach ($g['members'] ?? [] as $m) {
                $map[$m['code']] = ['group_number' => $g['group_number'], 'name' => $m['name']];
            }
        }
        return $map;
    }

    /** The group most of the report's members belong to. */
    public function guessGroup(array $parsed): ?Group
    {
        $codes = $this->transferCodes();
        $best = null;
        $bestHits = 0;
        foreach (Group::orderBy('name')->get() as $g) {
            $keys = $g->members()->pluck('name')->map(fn ($n) => self::nameKey($n))->all();
            $hits = collect($parsed)->filter(fn ($p) => in_array(self::nameKey($p['name']), $keys, true)
                || (($codes[$p['code']]['group_number'] ?? null) === $g->group_number))->count();
            if ($hits > $bestHits) {
                [$best, $bestHits] = [$g, $hits];
            }
        }
        return $best;
    }

    /**
     * Preview for one group. mode 'balance' = the amount that brings each member to the old 31/07/2026 balance;
     * 'lines' = the interest lines on the report. Rows: member, interest lines, our balance at 31/07, old balance,
     * amount to post, flags.
     */
    public function preview(Group $group, array $parsed, string $mode = 'balance'): array
    {
        $codes   = $this->transferCodes();
        $members = $group->members()->get();
        $byKey   = $members->keyBy(fn ($m) => self::nameKey($m->name));
        $after   = GroupTransaction::where('group_id', $group->id)->whereDate('transaction_date', '>', self::DATE)->get();
        $sign    = fn ($t) => in_array($t->type, ['deposit', 'interest'], true) ? (float) $t->amount : -(float) $t->amount;
        $done    = GroupTransaction::where('group_id', $group->id)->where('type', 'interest')->where('notes', 'like', self::NOTE . '%')
            ->pluck('member_id')->map(fn ($id) => (int) $id)->all();

        $rows = [];
        $used = [];
        foreach ($parsed as $p) {
            $member = $byKey->get(self::nameKey($p['name']));
            if (!$member && isset($codes[$p['code']]) && $codes[$p['code']]['group_number'] === $group->group_number) {
                $member = $byKey->get(self::nameKey($codes[$p['code']]['name']));
            }
            $ours = $member ? round((float) $member->balance - $after->where('member_id', $member->id)->sum($sign), 2) : null;
            $toOld = ($member && $p['old_balance'] !== null) ? round($p['old_balance'] - $ours, 2) : null;
            $amount = $mode === 'lines' || $toOld === null ? $p['interest'] : $toOld;
            $status = match (true) {
                !$member                                        => 'no_member',
                in_array((int) $member->id, $used, true)        => 'duplicate',
                in_array((int) $member->id, $done, true)        => 'done',
                $amount <= 0                                    => 'nothing',
                default                                         => 'ok',
            };
            if ($member) {
                $used[] = (int) $member->id;
            }
            $rows[] = $p + [
                'member'     => $member,
                'ours'       => $ours,
                'to_old'     => $toOld,
                'amount'     => round($amount, 2),
                'mismatch'   => $toOld !== null && abs($toOld - $p['interest']) > 1,
                'status'     => $status,
            ];
        }
        $post = collect($rows)->where('status', 'ok');
        return [
            'group'    => $group,
            'mode'     => $mode,
            'rows'     => $rows,
            'total'    => round($post->sum('amount'), 2),
            'count'    => $post->count(),
            'interest' => round(collect($rows)->sum('interest'), 2),
            'missing'  => $members->reject(fn ($m) => in_array((int) $m->id, $used, true))->values(),
        ];
    }

    /** Posts the preview's 'ok' rows: one journal DR 2016 / CR group liability + an interest row per member. */
    public function post(array $preview): float
    {
        $group = $preview['group'];
        $rows  = collect($preview['rows'])->where('status', 'ok');
        $total = round($rows->sum('amount'), 2);
        if ($total <= 0) {
            throw new \InvalidArgumentException('Nothing to post for this group (already brought forward, or no interest).');
        }
        $payable = $this->payableAccountId();

        return DB::transaction(function () use ($group, $rows, $total, $payable) {
            $journal = $this->accounting->post(self::DATE, "Group interest brought forward to 31/07/2026 (old system, 1 Jan – 31 Jul 2026) — {$group->name}", [
                ['account_id' => $payable, 'debit' => $total, 'credit' => 0, 'description' => 'Group interest to 31/07/2026 credited to members'],
                ['account_id' => $this->groups->getGroupLiabilityAccountId($group), 'debit' => 0, 'credit' => $total, 'description' => 'Group member interest brought forward'],
            ], 'groups', $group->id);

            foreach ($rows as $r) {
                $member = GroupMember::lockForUpdate()->find($r['member']->id);
                $before = (float) $member->balance;
                $member->update(['balance' => round($before + $r['amount'], 2)]);
                GroupTransaction::create([
                    'group_id' => $group->id, 'member_id' => $member->id, 'type' => 'interest', 'posting_type' => 'individual',
                    'amount' => $r['amount'], 'balance_before' => $before, 'balance_after' => round($before + $r['amount'], 2),
                    'transaction_date' => self::DATE, 'reference' => $r['code'] ?: null,
                    'notes' => self::NOTE . ' (old system, Jan–Jul 2026)',
                    'journal_transaction_id' => $journal->id, 'created_by' => auth()->id(),
                ]);
            }
            AuditLog::record('group_interest_bf', "Group interest brought forward to 31/07/2026 — {$group->name}: " . number_format($total, 2) . " for {$rows->count()} members (DR 2016 / CR group savings)", 'groups');
            return $total;
        });
    }

    /** Groups with interest brought forward: group, members, total, journal. */
    public function imported(): \Illuminate\Support\Collection
    {
        return GroupTransaction::with('group')->where('type', 'interest')->where('notes', 'like', self::NOTE . '%')->get()
            ->groupBy('group_id')->map(fn ($c) => [
                'group'   => $c->first()->group,
                'members' => $c->count(),
                'total'   => round($c->sum('amount'), 2),
                'journal' => Transaction::find($c->first()->journal_transaction_id),
            ])->values();
    }

    /** Deletes a group's brought-forward interest: rows, member balances, journal (and any reversal). */
    public function undo(Group $group): float
    {
        $txns = GroupTransaction::where('group_id', $group->id)->where('type', 'interest')->where('notes', 'like', self::NOTE . '%')->get();
        if ($txns->isEmpty()) {
            throw new \InvalidArgumentException('No interest brought forward for this group.');
        }
        return DB::transaction(function () use ($group, $txns) {
            foreach ($txns as $t) {
                GroupMember::whereKey($t->member_id)->decrement('balance', $t->amount);
                $t->delete();
            }
            foreach ($txns->pluck('journal_transaction_id')->filter()->unique() as $jid) {
                if ($tx = Transaction::find($jid)) {
                    if ($tx->reversed_by) {
                        Transaction::whereKey($tx->reversed_by)->delete();
                    }
                    $tx->delete();
                }
            }
            $total = round($txns->sum('amount'), 2);
            AuditLog::record('group_interest_bf_undone', "Undid group interest brought forward — {$group->name}: " . number_format($total, 2) . ' (journal and member rows deleted)', 'groups');
            return $total;
        });
    }

    public function payableAccountId(): int
    {
        return Account::where('account_code', '2016')->value('id')
            ?? throw new \InvalidArgumentException('Account 2016 Group Interest Payable not found.');
    }

    /** Current balance of 2016 (credit − debit). */
    public function payableBalance(): float
    {
        $id = Account::where('account_code', '2016')->value('id');
        if (!$id) {
            return 0.0;
        }
        $r = DB::table('transaction_lines')->where('account_id', $id)->selectRaw('COALESCE(SUM(credit),0) - COALESCE(SUM(debit),0) b')->first();
        return round((float) $r->b, 2);
    }
}
