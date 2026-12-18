<?php

namespace App\Mcp\Toolsets;

use App\Http\Controllers\WealthStatementController;
use App\Mcp\Toolset;
use App\Models\Client;
use App\Models\ClientService;
use App\Models\FbrNotice;
use App\Models\IncomeWorking;
use App\Models\ItReturnTracker;
use App\Models\Proceeding;
use App\Models\SalaryWorking;
use App\Models\Service;
use App\Models\StReturnTracker;
use App\Models\Task;
use App\Models\WealthLine;
use App\Models\WealthReconciliation;
use App\Support\Activity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * FBR notices, the income tax and sales tax return trackers, and the
 * workings behind a return.
 *
 * Nothing here files or submits anything to FBR or any other portal; these
 * tools only record what the team has done there.
 */
class ComplianceToolset extends Toolset
{
    private const NOTICE_STATUSES = ['new', 'reviewed', 'resolved', 'escalated'];

    public function tools(): array
    {
        $client = ['type' => 'string', 'description' => 'Client id or exact name.'];
        $user = ['type' => 'string', 'description' => 'Team member id, email or exact name; empty string clears.'];
        $date = ['type' => 'string', 'description' => 'YYYY-MM-DD or d/m/Y; empty string clears.'];
        $period = ['type' => 'string', 'description' => 'Tax period YYYY-MM.'];

        $incomeFields = array_merge(array_keys(IncomeWorking::HEADS), [
            'exempt_income', 'ftr_income', 'deductible_allowances', 'tax_chargeable',
            'tax_reductions_credits', 'tax_deducted', 'tax_paid',
        ]);
        $reconFields = array_merge(array_keys(WealthReconciliation::OUTFLOWS), array_keys(WealthReconciliation::SOURCES), ['opening_wealth']);

        $itFields = [
            'status'         => ['type' => 'string', 'enum' => array_keys(ItReturnTracker::STATUSES)],
            'tax_year'       => ['type' => 'integer'],
            'assigned_to'    => $user,
            'filing_date'    => $date,
            'ack_no'         => ['type' => 'string', 'description' => 'IRIS acknowledgement / computerised number.'],
            'tax_payable'    => ['type' => 'number'],
            'refund'         => ['type' => 'number'],
            'fee_billed'     => ['type' => 'number'],
            'remarks'        => ['type' => 'string', 'description' => 'Replaces the remarks.'],
            'contact_number' => ['type' => 'string'],
            'folder_link'    => ['type' => 'string'],
            'skipped'        => ['type' => 'boolean'],
        ];

        $stFields = [
            'status'      => ['type' => 'string', 'enum' => array_keys(StReturnTracker::STATUSES)],
            'due_date'    => $date,
            'filing_date' => $date,
            'tax_payable' => ['type' => 'number'],
            'psid_no'     => ['type' => 'string'],
            'cpr_no'      => ['type' => 'string'],
            'assigned_to' => $user,
            'remarks'     => ['type' => 'string', 'description' => 'Replaces the remarks.'],
        ];

        $noticeFields = [
            'section'         => ['type' => 'string', 'description' => 'e.g. 122(9), 114(4), 11(2) STA.'],
            'tax_year'        => ['type' => 'string'],
            'notice_date'     => $date,
            'compliance_date' => $date + ['description' => 'Date by which FBR wants a response.'],
            'officer'         => ['type' => 'string'],
            'rto'             => ['type' => 'string'],
            'subject'         => ['type' => 'string'],
            'text'            => ['type' => 'string', 'description' => 'The notice text, if available.'],
        ];

        return [
            // ── FBR notices ──
            'list_fbr_notices' => [
                'description' => 'FBR notices (from email or entered by hand): section, tax year, dates, status, client. Pending (new + reviewed) by default. Paged.',
                'properties'  => [
                    'filter'     => ['type' => 'string', 'enum' => ['pending', 'actioned', 'all'], 'description' => 'Default pending.'],
                    'client'     => $client,
                    'tax_year'   => ['type' => 'string'],
                    'section'    => ['type' => 'string'],
                    'unlinked'   => ['type' => 'boolean', 'description' => 'Only notices not yet matched to a client.'],
                    'due_before' => ['type' => 'string', 'description' => 'Compliance date on or before.'],
                ] + $this->paging(),
                'handler'     => fn($a) => $this->listNotices($a),
            ],
            'get_fbr_notice' => [
                'description' => 'One FBR notice with its full text, reply status, linked tasks, proceedings and attached documents.',
                'properties'  => ['id' => ['type' => 'integer']],
                'required'    => ['id'],
                'handler'     => fn($a) => $this->noticeState($this->notice($a), true),
            ],
            'create_fbr_notice' => [
                'description' => 'Record a notice that did not arrive by email (hand-delivered, from IRIS, WhatsApp). Attach the PDF afterwards with upload_client_document, link_type fbr_notice.',
                'properties'  => ['client' => $client] + $noticeFields,
                'required'    => ['client', 'section'],
                'handler'     => fn($a) => $this->createNotice($a),
            ],
            'update_fbr_notice' => [
                'description' => 'Change a notice: status, client, dates, officer, RTO; mark it replied (replied_on + reply_note, which also resolves it); link it to a proceeding.',
                'properties'  => ['id' => ['type' => 'integer'], 'status' => ['type' => 'string', 'enum' => self::NOTICE_STATUSES], 'client' => $client]
                    + $noticeFields + [
                        'replied_on'    => $date,
                        'reply_note'    => ['type' => 'string', 'description' => 'What was replied / filed. Attach the reply with upload_client_document, link_type fbr_notice.'],
                        'proceeding_id' => ['type' => 'integer', 'description' => 'Link this notice to an existing proceeding.'],
                    ],
                'required'    => ['id'],
                'handler'     => fn($a) => $this->updateNotice($a),
            ],

            // ── income tax returns ──
            'it_return_tracker' => [
                'description' => 'Income tax return tracker: each client\'s status, tax year, assignee, filing date, acknowledgement, payable/refund, fee, remarks. Filter by status, assignee, client, tax year; counts included. Paged.',
                'properties'  => [
                    'status'   => ['type' => 'string', 'enum' => array_keys(ItReturnTracker::STATUSES)],
                    'assignee' => $user,
                    'client'   => $client,
                    'tax_year' => ['type' => 'integer'],
                ] + $this->paging(200),
                'handler'     => fn($a) => $this->tracker($a),
            ],
            'create_it_return' => [
                'description' => 'Start a client\'s income tax return for a tax year in the tracker. The tracker keeps one current row per client: if the client already has a row for another year it is refused — update_it_return with the new tax_year rolls it over.',
                'properties'  => ['client' => $client] + $itFields,
                'required'    => ['client', 'tax_year'],
                'handler'     => fn($a) => $this->createItReturn($a),
            ],
            'update_it_return' => [
                'description' => 'Update any column of a client\'s return tracker row. Only the fields given change; the row is created if missing.',
                'properties'  => ['client' => $client] + $itFields,
                'required'    => ['client'],
                'handler'     => fn($a) => $this->updateItReturn($a),
            ],
            'get_tax_workings' => [
                'description' => 'A client\'s return workings for one tax year: wealth statement lines (this year and last), income working, wealth reconciliation and salary workings.',
                'properties'  => ['client' => $client, 'tax_year' => ['type' => 'integer', 'description' => 'Default: current tax year.']],
                'required'    => ['client'],
                'handler'     => fn($a) => $this->workings($a),
            ],
            'update_tax_workings' => [
                'description' => 'Write the income working and/or wealth reconciliation figures for a client and tax year — the same fields as the screen. Only the figures given change. The wealth statement\'s balancing (cash) line is re-solved afterwards, as the screen does. Individual wealth statement lines are edited in the app.',
                'properties'  => [
                    'client'         => $client,
                    'tax_year'       => ['type' => 'integer'],
                    'income'         => ['type' => 'object', 'description' => 'Any of: ' . implode(', ', $incomeFields) . ', notes.'],
                    'reconciliation' => ['type' => 'object', 'description' => 'Any of: ' . implode(', ', $reconFields) . ', notes.'],
                ],
                'required'    => ['client', 'tax_year'],
                'handler'     => fn($a) => $this->updateWorkings($a, $incomeFields, $reconFields),
            ],

            // ── sales tax returns ──
            'st_return_tracker' => [
                'description' => 'Sales tax return tracker: per client per monthly period — status (pending, data received, draft, filed, paid), due date, filing date, tax payable, PSID/CPR, assignee, remarks. Filter by period, status, client, assignee, or outstanding only. Counts per status included. Paged.',
                'properties'  => [
                    'period'      => $period,
                    'status'      => ['type' => 'string', 'enum' => array_keys(StReturnTracker::STATUSES)],
                    'outstanding' => ['type' => 'boolean', 'description' => 'Only not yet filed or paid.'],
                    'client'      => $client,
                    'assignee'    => $user,
                ] + $this->paging(200),
                'handler'     => fn($a) => $this->stTracker($a),
            ],
            'update_st_return' => [
                'description' => 'Update one client\'s sales tax return for a period (created if missing; due date defaults to the 18th of the following month). Only the fields given change.',
                'properties'  => ['client' => $client, 'period' => $period] + $stFields,
                'required'    => ['client', 'period'],
                'handler'     => fn($a) => $this->updateStReturn($a),
            ],
            'preview_create_st_periods' => [
                'description' => 'Plan opening a sales tax period for every active client with an active sales tax service. Shows who gets a new row and who already has one. Nothing is written; returns a token for confirm_create_st_periods.',
                'properties'  => [
                    'period'   => $period,
                    'service'  => ['type' => 'string', 'description' => 'The sales tax service (id or exact name). Default: the service whose name contains "sales tax".'],
                    'due_date' => ['type' => 'string', 'description' => 'Default the 18th of the following month.'],
                ],
                'required'    => ['period'],
                'handler'     => fn($a) => $this->previewStPeriods($a),
            ],
            'confirm_create_st_periods' => [
                'description' => 'Create the sales tax period rows shown by preview_create_st_periods. Needs its token; only after the user agreed.',
                'properties'  => ['token' => ['type' => 'string']],
                'required'    => ['token'],
                'handler'     => fn($a) => $this->confirmStPeriods($a),
            ],
        ];
    }

    // ── FBR notices ──────────────────────────────────────────────────────────

    private function listNotices(array $args): array
    {
        $q = FbrNotice::with('client:id,name');

        match ($this->str($args, 'filter') ?: 'pending') {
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
        if ($d = $this->date($this->str($args, 'due_before'))) {
            $q->whereNotNull('compliance_date')->whereDate('compliance_date', '<=', $d);
        }

        return $this->page(
            $q->orderByRaw('compliance_date IS NULL')->orderBy('compliance_date')->orderByDesc('email_received_at'),
            $args,
            fn($n) => $this->noticeState($n)
        );
    }

    private function createNotice(array $args): array
    {
        $client = $this->client($args['client'] ?? '');
        $section = $this->str($args, 'section') ?: $this->fail('section is required.');

        $n = FbrNotice::create([
            'client_id'         => $client->id,
            // NOT NULL and unique-ish for emailed notices; mark hand-entered ones.
            'email_message_id'  => 'manual-' . Str::uuid(),
            'source'            => 'manual',
            'subject'           => $this->str($args, 'subject') ?: "Notice u/s {$section}",
            'body'              => $this->str($args, 'text') ?? '',
            'raw_content'       => '',
            'sender_email'      => '',
            'notice_section'    => $section,
            'tax_year'          => $this->str($args, 'tax_year'),
            'notice_date'       => $this->date($this->str($args, 'notice_date'), 'notice date'),
            'compliance_date'   => $this->date($this->str($args, 'compliance_date'), 'compliance date'),
            'email_received_at' => now()->toDateString(),
            'officer'           => $this->str($args, 'officer'),
            'rto'               => $this->str($args, 'rto') ?: $client->rto,
            'status'            => 'new',
            'is_escalated'      => false,
        ]);

        return ['created' => true, 'notice' => $this->noticeState($n->fresh('client'), true)];
    }

    private function updateNotice(array $args): array
    {
        $n = $this->notice($args);
        $changes = [];

        if ($s = $this->oneOf($this->str($args, 'status'), self::NOTICE_STATUSES, 'status')) {
            $changes['status'] = $s;
        }
        if (array_key_exists('client', $args)) {
            $changes['client_id'] = $this->client($args['client'])->id;
        }
        $map = ['section' => 'notice_section', 'tax_year' => 'tax_year', 'officer' => 'officer', 'rto' => 'rto', 'subject' => 'subject', 'reply_note' => 'reply_note'];
        foreach ($map as $arg => $col) {
            if (($v = $this->str($args, $arg)) !== null) {
                $changes[$col] = $v === '' ? null : $v;
            }
        }
        if (($v = $this->str($args, 'text')) !== null) {
            $changes['body'] = $v;
        }
        foreach (['notice_date', 'compliance_date', 'replied_on'] as $f) {
            if (array_key_exists($f, $args)) {
                $changes[$f] = $this->date($this->str($args, $f), str_replace('_', ' ', $f));
            }
        }

        // Replying is what resolves a notice, unless a status was given.
        if (!empty($changes['replied_on']) && !isset($changes['status'])) {
            $changes['status'] = 'resolved';
        }

        $proceeding = null;
        if (!empty($args['proceeding_id'])) {
            $proceeding = Proceeding::find((int) $args['proceeding_id']) ?? $this->fail('No proceeding with that id.');
        }

        if ($changes === [] && !$proceeding) {
            $this->fail('Nothing to change was given.');
        }

        DB::transaction(function () use ($n, $changes, $proceeding) {
            if ($changes) {
                $n->update($changes);
            }
            $proceeding?->update(['fbr_notice_id' => $n->id]);
        });

        return ['updated' => array_keys($changes), 'notice' => $this->noticeState($n->fresh('client'), true)];
    }

    private function notice(array $args): FbrNotice
    {
        return FbrNotice::with('client:id,name')->find((int) ($args['id'] ?? 0)) ?? $this->fail('No FBR notice with that id.');
    }

    private function noticeState(FbrNotice $n, bool $full = false): array
    {
        $out = [
            'id'              => $n->id,
            'client'          => $this->clientSummary($n->client),
            'section'         => $n->notice_section,
            'tax_year'        => $n->tax_year,
            'notice_date'     => $n->notice_date?->toDateString(),
            'compliance_date' => $n->compliance_date?->toDateString(),
            'received'        => $n->email_received_at?->toDateString(),
            'status'          => $n->status,
            'replied_on'      => $n->replied_on?->toDateString(),
            'source'          => $n->source ?? 'email',
            'subject'         => $n->subject,
        ];

        if (!$full) {
            return $out;
        }

        $text = trim(strip_tags((string) ($n->body ?: $n->raw_content)));

        return $out + [
            'officer'      => $n->officer,
            'rto'          => $n->rto,
            'sender'       => $n->sender_email ?: null,
            'escalated_to' => $n->escalated_to ? \App\Models\User::whereKey($n->escalated_to)->value('name') : null,
            'reply_note'   => $n->reply_note,
            'text'         => mb_substr(preg_replace("/\n{3,}/", "\n\n", $text), 0, 30000),
            'proceedings'  => Proceeding::where('fbr_notice_id', $n->id)->get(['id', 'title', 'stage', 'status', 'hearing_date']),
            'tasks'        => Task::where('link_type', 'fbr_notice')->where('link_id', $n->id)->get(['id', 'title', 'status', 'due_date']),
            'documents'    => \App\Models\ClientFile::where('link_type', 'fbr_notice')->where('link_id', $n->id)->get(['id', 'original_name', 'category', 'created_at']),
        ];
    }

    // ── income tax returns ───────────────────────────────────────────────────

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
        if (!empty($args['tax_year'])) {
            $q->where('tax_year', (int) $args['tax_year']);
        }

        $counts = ItReturnTracker::selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');

        return [
            'counts' => collect(ItReturnTracker::STATUSES)->map(fn($label, $key) => (int) ($counts[$key] ?? 0)),
            'note'   => 'Clients with no tracker row yet count as not yet contacted and are not listed.',
        ] + $this->page($q->orderBy('status')->orderBy('client_id'), $args, fn($t) => self::itState($t), 200, 1000);
    }

    private function createItReturn(array $args): array
    {
        $client = $this->client($args['client'] ?? '');
        $year = (int) ($args['tax_year'] ?? 0) ?: $this->fail('tax_year is required.');
        $existing = ItReturnTracker::where('client_id', $client->id)->first();

        if ($existing && $existing->tax_year && (int) $existing->tax_year !== $year) {
            $this->fail("{$client->name} already has a return row for tax year {$existing->tax_year} (status {$existing->status}). Roll it over with update_it_return tax_year {$year} if that return is finished.");
        }
        if ($existing && (int) $existing->tax_year === $year) {
            return ['created' => false, 'message' => 'Already in the tracker for that year.', 'it_return' => self::itState($existing->load('client:id,name', 'assignee:id,name'))];
        }

        return ['created' => !$existing] + $this->updateItReturn($args);
    }

    private function updateItReturn(array $args): array
    {
        $client = $this->client($args['client'] ?? '');
        $t = ItReturnTracker::firstOrNew(['client_id' => $client->id]);

        if (!$t->exists) {
            $t->status = ItReturnTracker::DEFAULT_STATUS;
        }

        $changed = [];

        if ($s = $this->oneOf($this->str($args, 'status'), array_keys(ItReturnTracker::STATUSES), 'status')) {
            $t->status = $s;
            $changed[] = 'status';
        }
        if (!empty($args['tax_year'])) {
            $t->tax_year = (int) $args['tax_year'];
            $changed[] = 'tax_year';
        }
        if (array_key_exists('assigned_to', $args)) {
            $t->assigned_to = $this->optionalUser($args['assigned_to'])?->id;
            $changed[] = 'assigned_to';
        }
        foreach (['remarks' => 2000, 'contact_number' => 50, 'folder_link' => 500, 'ack_no' => 60] as $f => $max) {
            if (($v = $this->str($args, $f)) !== null) {
                if (mb_strlen($v) > $max) {
                    $this->fail("{$f} may be at most {$max} characters.");
                }
                $t->{$f} = $v === '' ? null : $v;
                $changed[] = $f;
            }
        }
        foreach (['tax_payable', 'refund', 'fee_billed'] as $f) {
            if (array_key_exists($f, $args)) {
                $t->{$f} = $this->money($args[$f], $f);
                $changed[] = $f;
            }
        }
        if (array_key_exists('filing_date', $args)) {
            $t->filing_date = $this->date($this->str($args, 'filing_date'), 'filing date');
            $changed[] = 'filing_date';
        }
        if (array_key_exists('skipped', $args)) {
            $t->skipped = (bool) $args['skipped'];
            $changed[] = 'skipped';
        }

        if ($changed === [] && $t->exists) {
            $this->fail('Nothing to change was given.');
        }

        $t->updated_by = $this->actor()->id;
        $t->save();

        return ['updated' => $changed, 'it_return' => self::itState($t->fresh(['client:id,name', 'assignee:id,name']))];
    }

    public static function itState(ItReturnTracker $t): array
    {
        return [
            'id'          => $t->id,
            'client'      => $t->client ? ['id' => $t->client->id, 'name' => $t->client->name] : ['id' => $t->client_id],
            'tax_year'    => $t->tax_year,
            'status'      => $t->status,
            'label'       => ItReturnTracker::STATUSES[$t->status] ?? $t->status,
            'assignee'    => $t->assignee?->name,
            'filing_date' => $t->filing_date?->toDateString(),
            'ack_no'      => $t->ack_no,
            'tax_payable' => $t->tax_payable !== null ? (float) $t->tax_payable : null,
            'refund'      => $t->refund !== null ? (float) $t->refund : null,
            'fee_billed'  => $t->fee_billed !== null ? (float) $t->fee_billed : null,
            'skipped'     => (bool) $t->skipped,
            'remarks'     => $t->remarks,
            'updated'     => $t->updated_at?->toDateString(),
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
                (string) $year => (float) ($l->values->firstWhere('tax_year', $year)?->amount ?? 0),
                (string) $prev => (float) ($l->values->firstWhere('tax_year', $prev)?->amount ?? 0),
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
        ];
    }

    private function updateWorkings(array $args, array $incomeFields, array $reconFields): array
    {
        $client = $this->client($args['client'] ?? '');
        $year = (int) ($args['tax_year'] ?? 0);
        if ($year < 2000 || $year > 2100) {
            $this->fail('tax_year must be a year such as 2026.');
        }

        $income = $this->figures($args['income'] ?? null, $incomeFields, 'income');
        $recon = $this->figures($args['reconciliation'] ?? null, $reconFields, 'reconciliation');

        if (!$income && !$recon) {
            $this->fail('Give income and/or reconciliation figures to save.');
        }

        DB::transaction(function () use ($client, $year, $income, $recon) {
            if ($income) {
                $w = IncomeWorking::firstOrNew(['client_id' => $client->id, 'tax_year' => $year]);
                $w->fill($income)->save();
            }
            if ($recon) {
                $r = WealthReconciliation::firstOrNew(['client_id' => $client->id, 'tax_year' => $year]);
                $r->fill($recon)->save();
            }
        });

        // The screen re-solves the cash line after every reconciliation save.
        app(WealthStatementController::class)->rebalance($client, $year);

        return ['saved' => array_filter(['income' => array_keys($income), 'reconciliation' => array_keys($recon)])] + $this->workings(['client' => (string) $client->id, 'tax_year' => $year]);
    }

    private function figures(mixed $given, array $allowed, string $what): array
    {
        if ($given === null) {
            return [];
        }
        if (!is_array($given)) {
            $this->fail("{$what} must be an object of field: amount.");
        }

        $out = [];
        foreach ($given as $k => $v) {
            if ($k === 'notes') {
                $out['notes'] = $v === null ? null : (string) $v;
                continue;
            }
            if (!in_array($k, $allowed, true)) {
                $this->fail("{$what} has no field '{$k}'. Allowed: " . implode(', ', $allowed) . ', notes.');
            }
            $out[$k] = $this->money($v, "{$what}.{$k}") ?? 0;
        }

        return $out;
    }

    // ── sales tax returns ────────────────────────────────────────────────────

    private function stTracker(array $args): array
    {
        $q = StReturnTracker::with(['client:id,name', 'assignee:id,name']);

        if ($p = $this->str($args, 'period')) {
            $q->whereDate('period', $this->period($p));
        }
        if ($s = $this->oneOf($this->str($args, 'status'), array_keys(StReturnTracker::STATUSES), 'status')) {
            $q->where('status', $s);
        } elseif (!empty($args['outstanding'])) {
            $q->whereNotIn('status', StReturnTracker::DONE);
        }
        if ($c = $this->optionalClient($args['client'] ?? null)) {
            $q->where('client_id', $c->id);
        }
        if ($u = $this->optionalUser($args['assignee'] ?? null)) {
            $q->where('assigned_to', $u->id);
        }

        $counts = (clone $q)->reorder()->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');

        return [
            'counts' => collect(StReturnTracker::STATUSES)->map(fn($l, $k) => (int) ($counts[$k] ?? 0)),
        ] + $this->page($q->orderByDesc('period')->orderBy('due_date')->orderBy('client_id'), $args, fn($r) => self::stState($r), 200, 1000);
    }

    private function updateStReturn(array $args): array
    {
        $client = $this->client($args['client'] ?? '');
        $period = $this->period($this->str($args, 'period') ?? '');

        $r = StReturnTracker::firstOrNew(['client_id' => $client->id, 'period' => $period->toDateString()]);
        $new = !$r->exists;

        if ($new) {
            $r->status = 'pending';
            $r->due_date = self::dueFor($period);
            $r->assigned_to = $client->assigned_to;
        }

        $changed = [];
        if ($s = $this->oneOf($this->str($args, 'status'), array_keys(StReturnTracker::STATUSES), 'status')) {
            $r->status = $s;
            $changed[] = 'status';
        }
        foreach (['due_date', 'filing_date'] as $f) {
            if (array_key_exists($f, $args)) {
                $r->{$f} = $this->date($this->str($args, $f), str_replace('_', ' ', $f));
                $changed[] = $f;
            }
        }
        if (array_key_exists('tax_payable', $args)) {
            $r->tax_payable = $this->money($args['tax_payable'], 'tax_payable');
            $changed[] = 'tax_payable';
        }
        foreach (['psid_no' => 50, 'cpr_no' => 50, 'remarks' => 5000] as $f => $max) {
            if (($v = $this->str($args, $f)) !== null) {
                if (mb_strlen($v) > $max) {
                    $this->fail("{$f} may be at most {$max} characters.");
                }
                $r->{$f} = $v === '' ? null : $v;
                $changed[] = $f;
            }
        }
        if (array_key_exists('assigned_to', $args)) {
            $r->assigned_to = $this->optionalUser($args['assigned_to'])?->id;
            $changed[] = 'assigned_to';
        }

        // Filed today unless told otherwise.
        if (in_array($r->status, StReturnTracker::DONE, true) && !$r->filing_date) {
            $r->filing_date = now()->toDateString();
        }

        if ($changed === [] && !$new) {
            $this->fail('Nothing to change was given.');
        }

        $r->updated_by = $this->actor()->id;
        $r->save();

        return ['created' => $new, 'updated' => $changed, 'st_return' => self::stState($r->fresh(['client:id,name', 'assignee:id,name']))];
    }

    private function previewStPeriods(array $args): array
    {
        $period = $this->period($this->str($args, 'period') ?? '');
        $service = $this->stService($this->str($args, 'service'));
        $due = $this->date($this->str($args, 'due_date'), 'due date') ?? self::dueFor($period);

        $clientIds = ClientService::where('service_id', $service->id)->where('status', 'active')->pluck('client_id');
        $clients = Client::whereIn('id', $clientIds)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'assigned_to']);
        $have = StReturnTracker::whereDate('period', $period)->whereIn('client_id', $clients->pluck('id'))->pluck('client_id')->all();

        $toCreate = $clients->reject(fn($c) => in_array($c->id, $have, true))->values();

        return [
            'period'           => $period->format('Y-m'),
            'service'          => $service->display_name,
            'due_date'         => $due,
            'will_create'      => $toCreate->map(fn($c) => ['id' => $c->id, 'name' => $c->name]),
            'already_have_row' => count($have),
            'token'            => $toCreate->isNotEmpty() ? $this->stage('st_periods', [
                'period' => $period->toDateString(), 'due' => $due, 'clients' => $toCreate->pluck('id')->all(),
            ]) : null,
            'next_step'        => $toCreate->isNotEmpty() ? 'Show the list to the user; call confirm_create_st_periods with the token once they agree.' : 'Every client already has this period.',
        ];
    }

    private function confirmStPeriods(array $args): array
    {
        $staged = $this->unstage($args['token'] ?? null, 'st_periods');
        $created = 0;

        DB::transaction(function () use ($staged, &$created) {
            $owners = Client::whereIn('id', $staged['clients'])->pluck('assigned_to', 'id');
            foreach ($staged['clients'] as $clientId) {
                $row = StReturnTracker::firstOrCreate(
                    ['client_id' => $clientId, 'period' => $staged['period']],
                    ['status' => 'pending', 'due_date' => $staged['due'], 'assigned_to' => $owners[$clientId] ?? null, 'updated_by' => auth()->id()]
                );
                $created += $row->wasRecentlyCreated ? 1 : 0;
            }
        });

        Activity::record('bulk_created', 'StReturnTracker', null, null, "Opened sales tax period " . substr($staged['period'], 0, 7) . " for {$created} clients");

        return ['period' => substr($staged['period'], 0, 7), 'created' => $created, 'due_date' => $staged['due']];
    }

    public static function stState(StReturnTracker $r): array
    {
        return [
            'id'          => $r->id,
            'client'      => $r->client ? ['id' => $r->client->id, 'name' => $r->client->name] : ['id' => $r->client_id],
            'period'      => $r->period?->format('Y-m'),
            'status'      => $r->status,
            'label'       => StReturnTracker::STATUSES[$r->status] ?? $r->status,
            'due_date'    => $r->due_date?->toDateString(),
            'filing_date' => $r->filing_date?->toDateString(),
            'tax_payable' => $r->tax_payable !== null ? (float) $r->tax_payable : null,
            'psid_no'     => $r->psid_no,
            'cpr_no'      => $r->cpr_no,
            'assignee'    => $r->assignee?->name,
            'remarks'     => $r->remarks,
        ];
    }

    private static function dueFor(Carbon $period): string
    {
        return $period->copy()->addMonthNoOverflow()->day(StReturnTracker::DUE_DAY)->toDateString();
    }

    private function period(string $v): Carbon
    {
        if (!preg_match('/^(\d{4})-(\d{1,2})$/', trim($v), $m) || $m[2] < 1 || $m[2] > 12) {
            $this->fail("Could not read '{$v}' as a tax period. Use YYYY-MM.");
        }

        return Carbon::create((int) $m[1], (int) $m[2], 1)->startOfDay();
    }

    private function stService(?string $key): Service
    {
        if ($key) {
            $found = ctype_digit($key) ? Service::whereKey($key)->get()
                : Service::whereRaw('LOWER(display_name) = ? OR LOWER(name) = ?', [mb_strtolower($key), mb_strtolower($key)])->get();
        } else {
            $found = Service::where(fn($w) => $w->where('display_name', 'like', '%sales tax%')->orWhere('name', 'like', '%sales_tax%'))->get();
        }

        if ($found->count() === 1) {
            return $found->first();
        }

        $this->fail($found->isEmpty()
            ? 'No sales tax service found. Pass service (see list_services).'
            : 'Several services match: ' . $found->map(fn($s) => "{$s->id}: {$s->display_name}")->implode('; ') . '. Pass service.');
    }
}
