<?php

namespace App\Http\Controllers;

use App\Jobs\SendApproval;
use App\Models\Approval;
use App\Models\Client;
use App\Services\Approvals\ApprovalSender;
use App\Support\Activity;
use Illuminate\Http\Request;

/**
 * The one place drafts are approved. Every send starts here, from a click;
 * nothing is approved by timer, rule or the MCP connector.
 */
class ApprovalController extends Controller
{
    private const TABS = [
        'pending'  => 'Pending',
        'approved' => 'Approved',
        'failed'   => 'Failed',
        'sent'     => 'Sent',
        'rejected' => 'Rejected',
        'all'      => 'All',
    ];

    public function index(Request $request)
    {
        $tab = array_key_exists($request->query('status'), self::TABS) ? $request->query('status') : 'pending';
        $kind = in_array($request->query('kind'), Approval::KINDS, true) ? $request->query('kind') : null;
        $clientId = $request->integer('client') ?: null;

        $approvals = Approval::with(['client:id,name', 'task:id,title', 'decider:id,name'])
            ->when($tab === 'approved', fn($q) => $q->whereIn('status', Approval::APPROVED))
            ->when(!in_array($tab, ['approved', 'all'], true), fn($q) => $q->where('status', $tab))
            ->when($kind, fn($q) => $q->where('kind', $kind))
            ->when($clientId, fn($q) => $q->where('client_id', $clientId))
            ->latest()->latest('id')
            ->paginate(30)->withQueryString();

        $counts = Approval::selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');
        $clients = Client::whereIn('id', Approval::whereNotNull('client_id')->distinct()->pluck('client_id'))->orderBy('name')->get(['id', 'name']);

        return view('approvals.index', [
            'approvals' => $approvals,
            'tab'       => $tab,
            'tabs'      => self::TABS,
            'kind'      => $kind,
            'clientId'  => $clientId,
            'clients'   => $clients,
            'counts'    => $counts,
        ]);
    }

    public function approve(Approval $approval)
    {
        return $this->decide($approval, null)
            ? back()->with('success', $this->approvedMessage($approval))
            : back()->with('error', 'That item was already decided.');
    }

    /** Save the edited text and approve it in one step. */
    public function update(Request $request, Approval $approval)
    {
        $body = trim((string) $request->validate(['body' => 'required|string|max:20000'])['body']);
        $edited = $body !== trim($approval->draft_body);

        return $this->decide($approval, $edited ? $body : null)
            ? back()->with('success', $this->approvedMessage($approval))
            : back()->with('error', 'That item was already decided.');
    }

    public function reject(Request $request, Approval $approval)
    {
        $reason = trim((string) $request->input('reason', ''));

        $done = Approval::whereKey($approval->id)->where('status', 'pending')->update([
            'status'     => 'rejected',
            'decided_by' => $request->user()->id,
            'decided_at' => now(),
            'updated_at' => now(),
        ]);

        if (!$done) {
            return back()->with('error', 'That item was already decided.');
        }

        Activity::record('rejected', 'Approval', $approval->id, $approval->client_id,
            "Rejected: {$approval->title}" . ($reason !== '' ? " — {$reason}" : ''));

        return back()->with('success', 'Rejected. Nothing was sent.');
    }

    public function bulk(Request $request)
    {
        $ids = array_map('intval', (array) $request->input('ids', []));
        if (!$ids) {
            return back()->with('error', 'Tick at least one item first.');
        }

        $approved = 0;
        foreach (Approval::whereIn('id', $ids)->where('status', 'pending')->get() as $approval) {
            $approved += $this->decide($approval, null) ? 1 : 0;
        }

        return back()->with('success', "Approved {$approved} item" . ($approved === 1 ? '' : 's') . '. Sending starts now.');
    }

    /** Try a failed (or by-hand) item again. */
    public function retry(Approval $approval)
    {
        $from = $approval->status;
        if (!$approval->sendable() || $approval->sent_at || !in_array($from, ['failed', ...Approval::APPROVED], true)) {
            return back()->with('error', 'Only an approved or failed WhatsApp or email item that has not been sent can be retried.');
        }

        $approval->update([
            'status' => $approval->final_body !== null ? 'edited_approved' : 'approved',
            'error'  => null,
        ]);
        Activity::record('retry', 'Approval', $approval->id, $approval->client_id, "Retrying: {$approval->title}");
        SendApproval::dispatchAfterResponse($approval->id);

        return back()->with('success', 'Sending again.');
    }

    /** For items sent outside the app, e.g. from Outlook Drafts. */
    public function markSent(Approval $approval, ApprovalSender $sender)
    {
        if ($approval->sent_at || !in_array($approval->status, ['failed', ...Approval::APPROVED], true)) {
            return back()->with('error', 'Only an approved or failed item can be marked sent.');
        }

        $sender->sent($approval, 'by hand', true);

        return back()->with('success', 'Marked sent.');
    }

    /** Approve one pending item, once, and start sending it if the app can. */
    private function decide(Approval $approval, ?string $finalBody): bool
    {
        $done = Approval::whereKey($approval->id)->where('status', 'pending')->update([
            'status'     => $finalBody !== null ? 'edited_approved' : 'approved',
            'final_body' => $finalBody,
            'decided_by' => auth()->id(),
            'decided_at' => now(),
            'error'      => null,
            'updated_at' => now(),
        ]);

        if (!$done) {
            return false;
        }

        $approval->refresh();

        Activity::record($finalBody !== null ? 'edited_approved' : 'approved', 'Approval', $approval->id, $approval->client_id,
            ($finalBody !== null ? 'Edited and approved: ' : 'Approved: ') . $approval->title,
            $finalBody !== null ? ['draft_body' => $approval->draft_body, 'final_body' => $finalBody] : []);

        if ($approval->sendable()) {
            SendApproval::dispatchAfterResponse($approval->id);
        }

        return true;
    }

    private function approvedMessage(Approval $approval): string
    {
        return $approval->sendable()
            ? 'Approved. Sending to ' . $approval->destination() . ' now. Check the Sent or Failed tab in a moment.'
            : 'Approved. A ' . strtolower(Approval::KIND_LABELS[$approval->kind] ?? 'item') . ' is not sent by the app; deliver it as usual.';
    }
}
