<?php

namespace App\Mcp\Toolsets;

use App\Http\Controllers\WealthStatementController;
use App\Mcp\Toolset;
use App\Models\FbrNotice;
use App\Models\IncomeWorking;
use App\Models\ItReturnTracker;
use App\Models\SalaryWorking;
use App\Models\WealthLine;
use App\Models\WealthReconciliation;

/**
 * FBR notices, the income tax return tracker, and the wealth/income/salary
 * workings behind a return.
 *
 * The workings are read-only here: the wealth statement keeps a balancing line
 * solved on every save, and that logic lives in its screen.
 */
class ComplianceToolset extends Toolset
{
    private const NOTICE_STATUSES = ['new', 'reviewed', 'resolved', 'escalated'];

    public function tools(): array
    {
        $client = ['type' => 'string', 'description' => 'Client id or name.'];

        return [
            'list_fbr_notices' => [
                'description' => 'FBR notices received by email (section, tax year, date, status, client). Pending (new + reviewed) by default.',
                'properties'  => [
                    'filter'   => ['type' => 'string', 'enum' => ['pending', 'actioned', 'all'], 'description' => 'Default pending.'],
                    'client'   => $client,
                    'tax_year' => ['type' => 'string'],
                    'section'  => ['type' => 'string'],
                    'unlinked' => ['type' => 'boolean', 'description' => 'Only notices not yet matched to a client.'],
                    'limit'    => ['type' => 'integer'],
                ],
                'handler'     => fn($a) => $this->listNotices($a),
            ],
            'get_fbr_notice' => [
                'description' => 'One FBR notice with its full text — use it to draft a reply.',
                'properties'  => ['id' => ['type' => 'integer']],
                'required'    => ['id'],
                'handler'     => fn($a) => $this->getNotice($a),
            ],
            'update_fbr_notice' => [
                'description' => 'Set a notice\'s status (new, reviewed, resolved, escalated) and/or link it to a client.',
                'properties'  => [
                    'id'     => ['type' => 'integer'],
                    'status' => ['type' => 'string', 'enum' => self::NOTICE_STATUSES],
                    'client' => $client,
                ],
                'required'    => ['id'],
                'handler'     => fn($a) => $this->updateNotice($a),
            ],
            'it_return_tracker' => [
                'description' => 'Income tax return filing tracker: each client\'s status (not yet contacted → documents requested → working → sent for review → filed), assignee and remarks. Filter by status, assignee or client; summary counts included.',
                'properties'  => [
                    'status'   => ['type' => 'string', 'enum' => array_keys(ItReturnTracker::STATUSES)],
                    'assignee' => ['type' => 'string', 'description' => 'Team member id, email or name.'],
                    'client'   => $client,
                    'limit'    => ['type' => 'integer', 'description' => 'Default 200.'],
                ],
                'handler'     => fn($a) => $this->tracker($a),
            ],
            'update_it_return' => [
                'description' => 'Update a client\'s return tracker row: status, assignee, remarks, contact number, folder link, or mark it skipped.',
                'properties'  => [
                    'client'         => $client,
                    'status'         => ['type' => 'string', 'enum' => array_keys(ItReturnTracker::STATUSES)],
                    'assigned_to'    => ['type' => 'string', 'description' => 'Team member; empty string unassigns.'],
                    'remarks'        => ['type' => 'string', 'description' => 'Replaces the remarks.'],
                    'contact_number' => ['type' => 'string'],
                    'folder_link'    => ['type' => 'string'],
                    'skipped'        => ['type' => 'boolean'],
                ],
                'required'    => ['client'],
                'handler'     => fn($a) => $this->updateTracker($a),
            ],
            'get_tax_workings' => [
                'description' => 'A client\'s return workings for one tax year, read-only: wealth statement lines (this year and last), income working, wealth reconciliation and salary workings.',
                'properties'  => [
                    'client'   => $client,
                    'tax_year' => ['type' => 'integer', 'description' => 'e.g. 2026. Defaults to the current tax year.'],
                ],
                'required'    => ['client'],
                'handler'     => fn($a) => $this->workings($a),
            ],
        ];
    }

    // ── FBR notices ──────────────────────────────────────────────────────────

    private function listNotices(array $args): array
    {
        $q = FbrNotice::with('client:id,name');
        $filter = $this->str($args, 'filter') ?: 'pending';

        match ($filter) {
            'pending'  => $q->whereIn('status', ['new', 'reviewed']),
            'actioned' => $q->whereIn('status', ['resolved', 'escalated']),
            'all'      => null,
            default    => $this->fail('filter must be pending, actioned or all.'),
        };

        if ($c = $this->optionalClient($args['client'] ?? null)) {
            $q->where('client_id', $c->id);
        }
        if (!empty($args['unlinked'])) {
            $q->whereNull('client_id');
        }
        if ($y = $this->str($args, 'tax_year')) {
            $q->where('tax_year', $y);
        }
        if ($s = $this->str($args, 'section')) {
            $q->where('notice_section', 'like', "%{$s}%");
        }

        $total = (clone $q)->count();

        return [
            'matching' => $total,
            'notices'  => $q->orderByDesc('email_received_at')->limit($this->limit($args))->get()->map(fn($n) => [
                'id'          => $n->id,
                'client'      => $this->clientSummary($n->client),
                'section'     => $n->notice_section,
                'tax_year'    => $n->tax_year,
                'notice_date' => $n->notice_date?->toDateString(),
                'received'    => $n->email_received_at?->toDateString(),
                'status'      => $n->status,
                'subject'     => $n->subject,
            ]),
        ];
    }

    private function getNotice(array $args): array
    {
        $n = FbrNotice::with('client:id,name', 'escalatedTo:id,name')->find((int) ($args['id'] ?? 0))
            ?? $this->fail('No FBR notice with that id.');

        $text = trim(strip_tags((string) ($n->body ?: $n->raw_content)));

        return [
            'id'           => $n->id,
            'client'       => $this->clientSummary($n->client),
            'section'      => $n->notice_section,
            'tax_year'     => $n->tax_year,
            'notice_date'  => $n->notice_date?->toDateString(),
            'received'     => $n->email_received_at?->toDateString(),
            'status'       => $n->status,
            'sender'       => $n->sender_email,
            'escalated_to' => $n->escalatedTo?->name,
            'subject'      => $n->subject,
            'text'         => mb_substr(preg_replace("/\n{3,}/", "\n\n", $text), 0, 30000),
        ];
    }

    private function updateNotice(array $args): array
    {
        $n = FbrNotice::find((int) ($args['id'] ?? 0)) ?? $this->fail('No FBR notice with that id.');
        $changes = [];

        if ($s = $this->oneOf($this->str($args, 'status'), self::NOTICE_STATUSES, 'status')) {
            $changes['status'] = $s;
        }
        if (array_key_exists('client', $args)) {
            $changes['client_id'] = $this->client($args['client'])->id;
        }
        if ($changes === []) {
            $this->fail('Nothing to change was given.');
        }

        $n->update($changes);

        return ['id' => $n->id, 'status' => $n->status, 'client' => $this->clientSummary($n->fresh('client')->client)];
    }

    // ── return tracker ───────────────────────────────────────────────────────

    private function tracker(array $args): array
    {
        $q = ItReturnTracker::with(['client:id,name,status', 'assignee:id,name']);

        if ($s = $this->oneOf($this->str($args, 'status'), array_keys(ItReturnTracker::STATUSES), 'status')) {
            $q->where('status', $s);
        }
        if ($u = $this->optionalUser($args['assignee'] ?? null)) {
            $q->where('assigned_to', $u->id);
        }
        if ($c = $this->optionalClient($args['client'] ?? null)) {
            $q->where('client_id', $c->id);
        }

        $counts = ItReturnTracker::selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');

        return [
            'counts' => collect(ItReturnTracker::STATUSES)->map(fn($label, $key) => (int) ($counts[$key] ?? 0)),
            'note'   => 'Clients with no tracker row yet count as not yet contacted and are not listed.',
            'rows'   => $q->orderBy('status')->limit($this->limit($args, 200, 1000))->get()->map(fn($t) => [
                'client'   => $this->clientSummary($t->client),
                'type'     => $t->client?->status,
                'status'   => $t->status,
                'assignee' => $t->assignee?->name,
                'skipped'  => (bool) $t->skipped,
                'remarks'  => $t->remarks,
                'updated'  => $t->updated_at?->toDateString(),
            ]),
        ];
    }

    private function updateTracker(array $args): array
    {
        $client = $this->client($args['client'] ?? '');
        $t = ItReturnTracker::firstOrNew(['client_id' => $client->id]);

        if (!$t->exists) {
            $t->status = ItReturnTracker::DEFAULT_STATUS;
        }

        $changed = false;

        if ($s = $this->oneOf($this->str($args, 'status'), array_keys(ItReturnTracker::STATUSES), 'status')) {
            $t->status = $s;
            $changed = true;
        }
        if (array_key_exists('assigned_to', $args)) {
            $t->assigned_to = $this->optionalUser($args['assigned_to'])?->id;
            $changed = true;
        }
        foreach (['remarks' => 2000, 'contact_number' => 50, 'folder_link' => 500] as $f => $max) {
            if (($v = $this->str($args, $f)) !== null) {
                if (mb_strlen($v) > $max) {
                    $this->fail("{$f} may be at most {$max} characters.");
                }
                $t->{$f} = $v === '' ? null : $v;
                $changed = true;
            }
        }
        if (array_key_exists('skipped', $args)) {
            $t->skipped = (bool) $args['skipped'];
            $changed = true;
        }

        if (!$changed) {
            $this->fail('Nothing to change was given.');
        }

        $t->updated_by = $this->actor()->id;
        $t->save();

        return [
            'client'   => $this->clientSummary($client),
            'status'   => $t->status,
            'label'    => ItReturnTracker::STATUSES[$t->status] ?? $t->status,
            'assignee' => $t->assignee?->name,
            'remarks'  => $t->remarks,
            'skipped'  => (bool) $t->skipped,
        ];
    }

    // ── workings ─────────────────────────────────────────────────────────────

    private function workings(array $args): array
    {
        $client = $this->client($args['client'] ?? '');
        $year = (int) ($args['tax_year'] ?? 0) ?: WealthStatementController::currentTaxYear();
        $prev = $year - 1;

        $lines = WealthLine::with(['values' => fn($q) => $q->whereIn('tax_year', [$year, $prev])])
            ->where('client_id', $client->id)
            ->where(fn($q) => $q->whereNull('disposed_in')->orWhere('disposed_in', '>=', $year))
            ->orderBy('code')->orderBy('sort_order')->orderBy('id')
            ->get()
            ->map(fn($l) => [
                'kind'        => $l->kind,
                'code'        => $l->code,
                'description' => $l->description,
                'details'     => $l->details,
                'balancing'   => (bool) $l->balancing,
                $year         => (float) ($l->values->firstWhere('tax_year', $year)?->amount ?? 0),
                $prev         => (float) ($l->values->firstWhere('tax_year', $prev)?->amount ?? 0),
            ]);

        $income = IncomeWorking::where('client_id', $client->id)->where('tax_year', $year)->first();
        $recon = WealthReconciliation::where('client_id', $client->id)->where('tax_year', $year)->first();

        $salary = SalaryWorking::where('client_id', $client->id)->where('tax_year', $year)->orderBy('sort_order')->get()
            ->map(fn($w) => [
                'employer'     => $w->employer,
                'basis'        => $w->basis,
                'gross_income' => round($w->grossIncome(), 2),
                'deductions'   => round($w->totalDeductions(), 2),
                'tax_deducted' => round($w->taxDeducted(), 2),
                'net_pay'      => round($w->netPay(), 2),
            ]);

        return [
            'client'          => $this->clientSummary($client),
            'tax_year'        => $year,
            'wealth_lines'    => $lines,
            'income_working'  => $income ? $income->only($income->getFillable()) + [
                'total_income'   => $income->total_income,
                'taxable_income' => $income->taxable_income,
                'tax_payable'    => $income->tax_payable,
            ] : null,
            'reconciliation'  => $recon ? $recon->only($recon->getFillable()) + [
                'total_outflows' => $recon->total_outflows,
                'total_sources'  => $recon->total_sources,
            ] : null,
            'salary_workings' => $salary,
            'note'            => 'Figures as last saved in the app. Open the wealth statement there to re-solve the balancing line.',
        ];
    }
}
