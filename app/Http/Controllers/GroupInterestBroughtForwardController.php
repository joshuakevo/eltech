<?php

namespace App\Http\Controllers;

use App\Models\Group;
use App\Services\GroupInterestBroughtForwardService;
use Illuminate\Http\Request;

/** Running Interest → Groups → Interest brought forward: old-system group interest (1 Jan – 31 Jul 2026) onto members' statements. */
class GroupInterestBroughtForwardController extends Controller
{
    private const SESSION = 'group_interest_bf';

    public function __construct(protected GroupInterestBroughtForwardService $bf) {}

    public function form(Request $request)
    {
        $s = session(self::SESSION);
        $preview = null;
        if ($s && ($group = Group::find($s['group_id']))) {
            $preview = $this->bf->preview($group, $s['parsed'], $s['mode']);
        }
        return view('savings-interest.group-bf', [
            'preview'  => $preview,
            'file'     => $s['file'] ?? null,
            'groups'   => Group::orderBy('name')->get(),
            'imported' => $this->bf->imported(),
            'payable'  => $this->bf->payableBalance(),
        ]);
    }

    public function preview(Request $request)
    {
        $data = $request->validate([
            'file'     => 'required|file|max:20480',
            'group_id' => 'nullable|exists:groups,id',
            'mode'     => 'required|in:balance,lines',
        ]);
        $file = $request->file('file');
        try {
            $isPdf  = strtolower($file->getClientOriginalExtension()) === 'pdf' || str_starts_with((string) file_get_contents($file->getRealPath(), false, null, 0, 5), '%PDF');
            $parsed = $isPdf ? $this->bf->parsePdf((string) file_get_contents($file->getRealPath())) : $this->bf->parseCsv($file->getRealPath());
        } catch (\Throwable $e) {
            return back()->with('error', 'Could not read the file: ' . $e->getMessage());
        }
        if (!$parsed) {
            return back()->with('error', 'No members found in the file. Upload the old system\'s Group Detailed Report (PDF as exported) or a CSV with name and interest.');
        }
        $group = !empty($data['group_id']) ? Group::find($data['group_id']) : $this->bf->guessGroup($parsed);
        if (!$group) {
            return back()->with('error', 'None of the members on the report match a group here — pick the group.');
        }
        session([self::SESSION => ['group_id' => $group->id, 'parsed' => $parsed, 'mode' => $data['mode'], 'file' => $file->getClientOriginalName()]]);
        return redirect()->route('group-interest-bf.form');
    }

    /** Switch the amount basis / group without uploading again. */
    public function options(Request $request)
    {
        $data = $request->validate(['group_id' => 'required|exists:groups,id', 'mode' => 'required|in:balance,lines']);
        if ($s = session(self::SESSION)) {
            session([self::SESSION => array_merge($s, ['group_id' => (int) $data['group_id'], 'mode' => $data['mode']])]);
        }
        return redirect()->route('group-interest-bf.form');
    }

    public function confirm(Request $request)
    {
        $s = session(self::SESSION);
        $group = $s ? Group::find($s['group_id']) : null;
        if (!$group) {
            return redirect()->route('group-interest-bf.form')->with('error', 'The preview has expired — upload the report again.');
        }
        $preview = $this->bf->preview($group, $s['parsed'], $s['mode']);
        if (abs($preview['total'] - (float) $request->expected_total) > 0.01) {
            return redirect()->route('group-interest-bf.form')->with('error', 'Balances changed since the preview — check the new figures and post again.');
        }
        try {
            $total = $this->bf->post($preview);
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }
        session()->forget(self::SESSION);
        return redirect()->route('group-interest-bf.form')
            ->with('success', "Interest brought forward to 31/07/2026 posted for {$group->name}: " . number_format($total, 2) . " ({$preview['count']} members).");
    }

    public function cancel()
    {
        session()->forget(self::SESSION);
        return redirect()->route('group-interest-bf.form');
    }

    public function undo(Request $request, Group $group)
    {
        $request->validate(['confirm' => 'required|in:UNDO'], ['confirm.in' => 'Type UNDO to confirm.']);
        try {
            $total = $this->bf->undo($group);
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }
        return redirect()->route('group-interest-bf.form')->with('success', "Interest brought forward for {$group->name} undone (" . number_format($total, 2) . ') — journal and member rows deleted.');
    }
}
