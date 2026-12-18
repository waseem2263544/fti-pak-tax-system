<?php

namespace App\Mcp\Toolsets;

use App\Mcp\Toolset;
use App\Models\WhtCompany;
use App\Models\WhtParty;
use App\Models\WhtPurchase;
use App\Models\WhtSalary;
use App\Services\Wht\WhtPsidBatcher;
use App\Services\Wht\WhtTransactionImporter;
use App\Support\Activity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Withholding tax: agents, parties, payments, salaries, PSID and CPR.
 *
 * Two constraints carried over from the first version of the connector:
 *
 *  - Claude sends ROWS, never tax figures. Every rate and amount is recomputed
 *    by WhtCalculator, exactly as the import screen does. A tax figure in the
 *    client's sheet is carried only so the discrepancy is reported.
 *
 *  - Anything that writes many entries or removes them is two steps: a preview
 *    that returns a token, then a commit that needs the token back.
 */
class WhtToolset extends Toolset
{
    private const IMPORT_MINUTES = 30;
    private const KINDS = ['purchases', 'salaries'];

    public function __construct(
        private WhtTransactionImporter $importer,
        private WhtPsidBatcher $batcher,
    ) {
    }

    public function tools(): array
    {
        $agent = ['type' => 'string', 'description' => 'Withholding agent id or exact name (list_agents shows both).'];
        $kind = ['type' => 'string', 'enum' => self::KINDS, 'description' => 'purchases (vendor payments) or salaries.'];
        $ids = ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Entry ids, from list_entries.'];

        $row = [
            'type' => 'object',
            'properties' => [
                'payee_name'     => ['type' => 'string', 'description' => 'Vendor, supplier or contractor name as written in the client sheet. Do not tidy it.'],
                'payee_cnic_ntn' => ['type' => 'string', 'description' => 'CNIC or NTN, digits only. Blank if absent — never invent one.'],
                'payment_date'   => ['type' => 'string', 'description' => 'Date the payment was made, as d/m/Y or Y-m-d.'],
                'period_month'   => ['type' => 'string', 'description' => 'Tax period as YYYY-MM. Omit unless the sheet states a period different from the payment month.'],
                'section'        => ['type' => 'string', 'description' => 'Section such as 153(1)(a)/9, or an FBR payment code such as 64060009. Omit if the sheet does not say — never guess; the payee default is used.'],
                'amount'         => ['type' => 'number', 'description' => 'Payment amount, plain number with no separators.'],
                'amount_basis'   => ['type' => 'string', 'enum' => ['gross', 'net'], 'description' => 'Whether amount is before or after tax. Omit if unclear — the party default is used.'],
                'tax_withheld'   => ['type' => 'number', 'description' => 'Tax the client states they deducted, if the sheet says. Used only as a cross-check — the server recomputes and reports any difference. Never supply your own calculation.'],
                'remarks'        => ['type' => 'string', 'description' => 'Invoice number, cost centre or other context worth keeping.'],
            ],
            'required' => ['payment_date', 'amount'],
        ];

        return [
            'list_agents' => [
                'description' => 'List the withholding agents (client companies) in the WHT module, with their ids and NTNs. Call this first when the user names an agent, to confirm which one they mean.',
                'handler'     => fn() => $this->listAgents(),
            ],
            'create_agent' => [
                'description' => 'Add a withholding agent (a company whose WHT the firm handles). Link it to the client record when there is one.',
                'properties'  => [
                    'name'             => ['type' => 'string'],
                    'ntn_cnic'         => ['type' => 'string'],
                    'client'           => ['type' => 'string', 'description' => 'Client id or exact name to link.'],
                    'office_reference' => ['type' => 'string'],
                    'address'          => ['type' => 'string'],
                ],
                'required'    => ['name'],
                'handler'     => fn($a) => $this->saveAgent($a, null),
            ],
            'update_agent' => [
                'description' => 'Change a withholding agent: name, NTN/CNIC, linked client, office reference, address, active.',
                'properties'  => [
                    'agent'            => $agent,
                    'name'             => ['type' => 'string'],
                    'ntn_cnic'         => ['type' => 'string'],
                    'client'           => ['type' => 'string', 'description' => 'Client id or exact name; empty string unlinks.'],
                    'office_reference' => ['type' => 'string'],
                    'address'          => ['type' => 'string'],
                    'is_active'        => ['type' => 'boolean'],
                ],
                'required'    => ['agent'],
                'handler'     => fn($a) => $this->saveAgent($a, $this->agent($a['agent'] ?? '')),
            ],
            'add_entry' => [
                'description' => 'Add ONE vendor payment or salary entry. The server computes the section, rate and tax exactly as preview_import does; a row that would be blocked is refused with the reason. For several rows use preview_import.',
                'properties'  => ['agent' => $agent, 'kind' => $kind] + $row['properties'] + ['accept_warnings' => ['type' => 'boolean', 'description' => 'Save even though the server raised warnings (e.g. no rate rule, so 0%). Only after the user has seen the warnings and agreed.']],
                'required'    => ['agent', 'kind', 'payment_date', 'amount'],
                'handler'     => fn($a) => $this->addEntry($a),
            ],
            'update_entry' => [
                'description' => 'Change one entry (payee, date, period, section, amount, net/gross basis, remarks). The tax is recomputed by the server. Entries with a CPR (paid) are refused. Returns the entry before and after.',
                'properties'  => ['agent' => $agent, 'kind' => $kind, 'id' => ['type' => 'integer']] + array_diff_key($row['properties'], ['tax_withheld' => 1]) + ['accept_warnings' => ['type' => 'boolean', 'description' => 'Save even though the server raised warnings (e.g. no rate rule, so 0%). Only after the user has seen the warnings and agreed.']],
                'required'    => ['agent', 'kind', 'id'],
                'handler'     => fn($a) => $this->updateEntry($a),
            ],
            'get_challan' => [
                'description' => 'One PSID in full: every entry on it (vendor and salary), totals by section, periods covered, and CPR.',
                'properties'  => ['agent' => $agent, 'psid_no' => ['type' => 'string']],
                'required'    => ['agent', 'psid_no'],
                'handler'     => fn($a) => $this->getChallan($a),
            ],
            'deposit_status' => [
                'description' => 'For one tax period, show every agent\'s vendor and salary batches: how many entries, total tax, and whether a PSID has been raised or a CPR recorded. Use for questions like "which agents have not deposited June?".',
                'properties'  => ['month' => ['type' => 'string', 'description' => 'Tax period as YYYY-MM. Defaults to last month.']],
                'handler'     => fn($a) => $this->depositStatus($a),
            ],
            'list_entries' => [
                'description' => 'List an agent\'s WHT entries with their ids, payee, amounts, tax, PSID and CPR. Filter by month, PSID, payee, or only those not yet on a PSID. Use it to find the ids that assign_psid, record_cpr and delete tools need.',
                'properties'  => [
                    'agent'      => $agent,
                    'kind'       => $kind,
                    'month'      => ['type' => 'string', 'description' => 'Tax period as YYYY-MM.'],
                    'psid_no'    => ['type' => 'string', 'description' => 'Only entries on this PSID.'],
                    'unassigned' => ['type' => 'boolean', 'description' => 'Only entries with no PSID yet.'],
                    'search'     => ['type' => 'string', 'description' => 'Part of a payee name or CNIC/NTN.'],
                ] + $this->paging(200),
                'required'    => ['agent', 'kind'],
                'handler'     => fn($a) => $this->listEntries($a),
            ],
            'list_challans' => [
                'description' => 'Every PSID raised for an agent, with its CPR (if paid), entry count, total tax and the periods it covers.',
                'properties'  => ['agent' => $agent],
                'required'    => ['agent'],
                'handler'     => fn($a) => $this->listChallans($a),
            ],
            'assign_psid' => [
                'description' => 'Record a PSID returned by IRIS against chosen entries. Entries already on a DIFFERENT PSID are refused unless reassign is true — confirm with the user before reassigning.',
                'properties'  => [
                    'agent'    => $agent,
                    'kind'     => $kind,
                    'ids'      => $ids,
                    'psid_no'  => ['type' => 'string'],
                    'reassign' => ['type' => 'boolean', 'description' => 'Allow moving entries off another PSID. Default false.'],
                ],
                'required'    => ['agent', 'kind', 'ids', 'psid_no'],
                'handler'     => fn($a) => $this->assignPsid($a),
            ],
            'record_cpr' => [
                'description' => 'Record the CPR (payment receipt) for a paid PSID. By default it goes on every entry — vendor and salary — that carries psid_no; pass ids to limit it. Entries that already have a different CPR are refused unless overwrite is true.',
                'properties'  => [
                    'agent'     => $agent,
                    'psid_no'   => ['type' => 'string', 'description' => 'The PSID that was paid.'],
                    'cpr_no'    => ['type' => 'string'],
                    'cpr_date'  => ['type' => 'string', 'description' => 'Payment date, YYYY-MM-DD or d/m/Y. Ask the user if unknown; do not guess it from the CPR number.'],
                    'ids'       => $ids,
                    'kind'      => $kind,
                    'overwrite' => ['type' => 'boolean', 'description' => 'Replace a different CPR already recorded. Default false.'],
                ],
                'required'    => ['agent', 'psid_no', 'cpr_no'],
                'handler'     => fn($a) => $this->recordCpr($a),
            ],
            'clear_psid_cpr' => [
                'description' => 'Remove the CPR, or the PSID and CPR, from chosen entries — e.g. a PSID that expired unpaid. Confirm with the user first.',
                'properties'  => [
                    'agent' => $agent,
                    'kind'  => $kind,
                    'ids'   => $ids,
                    'what'  => ['type' => 'string', 'enum' => ['cpr', 'psid'], 'description' => 'cpr clears only the CPR; psid clears both.'],
                ],
                'required'    => ['agent', 'kind', 'ids', 'what'],
                'handler'     => fn($a) => $this->clearPsidCpr($a),
            ],
            'find_parties' => [
                'description' => 'Search an agent\'s vendors and employees by name or CNIC/NTN. Use before creating a party, to check whether a differently-spelled one already exists.',
                'properties'  => [
                    'agent'  => $agent,
                    'search' => ['type' => 'string', 'description' => 'Part of a name, or a CNIC/NTN.'],
                ],
                'required'    => ['agent'],
                'handler'     => fn($a) => $this->findParties($a),
            ],
            'create_party' => [
                'description' => implode(' ', [
                    'Add a vendor or employee to an agent, so their payments can be imported.',
                    'category and atl_status are REQUIRED and have no default because both change the tax rate:',
                    'getting them wrong produces wrong tax.',
                    'Do not infer them from a name. Take them from the client sheet if stated, otherwise ASK THE USER.',
                    'Check find_parties first — the payee may already exist under a different spelling.',
                ]),
                'properties'  => [
                    'agent'           => $agent,
                    'name'            => ['type' => 'string', 'description' => 'Party name as it should appear.'],
                    'cnic_ntn'        => ['type' => 'string', 'description' => 'CNIC or NTN, digits only. Strongly recommended — it is how payments are matched.'],
                    'type'            => ['type' => 'string', 'enum' => ['vendor', 'employee', 'both'], 'description' => 'Defaults to vendor.'],
                    'category'        => ['type' => 'string', 'enum' => ['company', 'individual', 'aop'], 'description' => 'REQUIRED. Ask the user if the sheet does not say.'],
                    'atl_status'      => ['type' => 'string', 'enum' => ['filer', 'non-filer'], 'description' => 'REQUIRED. Whether they are on the Active Taxpayers List. Ask the user if the sheet does not say.'],
                    'default_section' => ['type' => 'string', 'description' => 'Optional section to assume for this party when a sheet does not state one.'],
                    'default_calc_mode' => ['type' => 'string', 'enum' => ['gross', 'net'], 'description' => 'net if this party is paid take-home amounts that must be grossed up. Default gross.'],
                    'address'         => ['type' => 'string'],
                    'city'            => ['type' => 'string'],
                ],
                'required'    => ['agent', 'name', 'category', 'atl_status'],
                'handler'     => fn($a) => $this->createParty($a),
            ],
            'update_party' => [
                'description' => 'Change a vendor or employee: CNIC/NTN, category, ATL status, default section, net/gross basis, address, active. Only the fields given change. Changes apply to future entries; existing entries keep the tax they were computed with.',
                'properties'  => [
                    'agent'             => $agent,
                    'party'             => ['type' => 'string', 'description' => 'Party id, or a name or CNIC/NTN that matches exactly one party.'],
                    'name'              => ['type' => 'string'],
                    'cnic_ntn'          => ['type' => 'string'],
                    'type'              => ['type' => 'string', 'enum' => ['vendor', 'employee', 'both']],
                    'category'          => ['type' => 'string', 'enum' => ['company', 'individual', 'aop']],
                    'atl_status'        => ['type' => 'string', 'enum' => ['filer', 'non-filer']],
                    'default_section'   => ['type' => 'string'],
                    'default_calc_mode' => ['type' => 'string', 'enum' => ['gross', 'net']],
                    'address'           => ['type' => 'string'],
                    'city'              => ['type' => 'string'],
                    'is_active'         => ['type' => 'boolean'],
                ],
                'required'    => ['agent', 'party'],
                'handler'     => fn($a) => $this->updateParty($a),
            ],
            'preview_import' => [
                'description' => implode(' ', [
                    'Analyse payment rows parsed from a client spreadsheet WITHOUT writing anything.',
                    'The server matches each payee, resolves the section, looks up the rate for the tax period and computes the tax.',
                    'Returns a per-row verdict (ok / warning / blocked) and a token.',
                    'Show the summary to the user — especially blocked rows and unknown payees — and only then call commit_import.',
                ]),
                'properties'  => [
                    'agent' => $agent,
                    'kind'  => ['type' => 'string', 'enum' => self::KINDS, 'description' => "purchases for vendor, supplier and contractor payments (tax from the section rate matrix). salaries for employee pay (tax from the year's salary slabs). Defaults to purchases."],
                    'rows'  => ['type' => 'array', 'items' => $row, 'description' => 'One entry per payment. For salaries, put the salary month in period_month and the total salary (or take-home, with amount_basis net) in amount.'],
                ],
                'required'    => ['agent', 'rows'],
                'handler'     => fn($a) => $this->previewImport($a),
            ],
            'commit_import' => [
                'description' => 'Write the previewed payments into the system. Requires the token from preview_import, which is single-use and expires after 30 minutes. Call this only after the user has seen the preview and agreed.',
                'properties'  => [
                    'token'            => ['type' => 'string', 'description' => 'Token returned by preview_import.'],
                    'include_warnings' => ['type' => 'boolean', 'description' => 'Import rows flagged with a warning as well as clean ones. Default true.'],
                ],
                'required'    => ['token'],
                'handler'     => fn($a) => $this->commitImport($a),
            ],
            'preview_delete_entries' => [
                'description' => 'Show exactly which WHT entries would be deleted and return a token. Nothing is deleted yet. Entries with a CPR (already paid) are never deleted. Show the list to the user, then call confirm_delete_entries.',
                'properties'  => ['agent' => $agent, 'kind' => $kind, 'ids' => $ids],
                'required'    => ['agent', 'kind', 'ids'],
                'handler'     => fn($a) => $this->previewDelete($a),
            ],
            'confirm_delete_entries' => [
                'description' => 'Delete the entries shown by preview_delete_entries. Needs its token; only after the user agreed.',
                'properties'  => ['token' => ['type' => 'string']],
                'required'    => ['token'],
                'handler'     => fn($a) => $this->confirmDelete($a),
            ],
        ];
    }

    // ── read ─────────────────────────────────────────────────────────────────

    private function listAgents(): array
    {
        return [
            'agents' => WhtCompany::orderBy('name')
                ->get(['id', 'name', 'ntn_cnic', 'is_active'])
                ->toArray(),
        ];
    }

    private function depositStatus(array $args): array
    {
        $month = $this->month($args['month'] ?? null);
        $out = [];

        foreach (WhtCompany::where('is_active', true)->orderBy('name')->get() as $agent) {
            foreach (WhtPsidBatcher::KINDS as $kind) {
                $b = $this->batcher->batch($agent, $month, $kind);

                if ($b['count'] === 0) {
                    continue;
                }

                $out[] = [
                    'agent'   => $agent->name,
                    'kind'    => $kind,
                    'entries' => $b['count'],
                    'tax'     => round($b['tax'], 2),
                    'status'  => $b['status'],
                    'psid_no' => $b['psid_no'],
                    'cpr_no'  => $b['cpr_no'],
                ];
            }
        }

        return ['period' => $month->format('Y-m'), 'batches' => $out];
    }

    private function listEntries(array $args): array
    {
        $agent = $this->agent($args['agent'] ?? '');
        $kind = $this->kind($args['kind'] ?? null);
        $isSalary = $kind === 'salaries';

        $q = $this->query($agent, $kind)->with($isSalary ? 'employee' : 'party');

        if ($m = $this->str($args, 'month')) {
            $q->whereDate($isSalary ? 'salary_month' : 'period_month', $this->month($m));
        }

        if ($psid = $this->str($args, 'psid_no')) {
            $q->where('psid_no', $psid);
        } elseif (!empty($args['unassigned'])) {
            $q->where(fn($w) => $w->whereNull('psid_no')->orWhere('psid_no', ''));
        }

        if ($search = $this->str($args, 'search')) {
            $digits = preg_replace('/[^0-9]/', '', $search);
            $q->whereHas($isSalary ? 'employee' : 'party', function ($w) use ($search, $digits) {
                $w->where('name', 'like', "%{$search}%");
                if ($digits !== '') {
                    $w->orWhere('cnic_ntn', 'like', "%{$digits}%");
                }
            });
        }

        $q->orderBy($isSalary ? 'salary_month' : 'period_month')->orderBy('payment_date')->orderBy('id');

        $taxCol = $isSalary ? 'tax_deducted' : 'tax_withheld';
        $taxAll = (float) (clone $q)->reorder()->sum($taxCol);

        $page = $this->page($q, $args, fn($t) => $t, 200, 1000);
        $page['items'] = $this->batcher->mapRows($page['items'], $kind)->map(fn($r) => $this->entryRow($r))->values();

        return ['agent' => $agent->name, 'kind' => $kind, 'tax_all_matching' => round($taxAll, 2)] + $page;
    }

    private function entryRow(array $r): array
    {
        return [
            'id'           => $r['id'],
            'period'       => $r['period'],
            'payee'        => $r['payee_name'],
            'cnic_ntn'     => $r['payee_cnic_ntn'],
            'section'      => $r['section'],
            'payment_date' => $r['payment_date'],
            'gross'        => $r['gross_amount'],
            'tax_rate'     => $r['tax_rate'],
            'tax'          => $r['tax_withheld'],
            'psid_no'      => $r['psid_no'],
            'cpr_no'       => $r['cpr_no'],
            'cpr_date'     => $r['cpr_date'],
        ];
    }

    private function listChallans(array $args): array
    {
        $agent = $this->agent($args['agent'] ?? '');

        return [
            'agent'    => $agent->name,
            'challans' => $this->batcher->challanSummary($agent)->map(fn($c) => [
                'psid_no'     => $c->psid_no,
                'cpr_no'      => $c->cpr_no,
                'entries'     => (int) $c->entries,
                'total_tax'   => round((float) $c->total_tax, 2),
                'period_from' => substr((string) $c->period_from, 0, 7),
                'period_to'   => substr((string) $c->period_to, 0, 7),
            ])->values(),
        ];
    }

    // ── PSID and CPR ─────────────────────────────────────────────────────────

    private function assignPsid(array $args): array
    {
        $agent = $this->agent($args['agent'] ?? '');
        $kind = $this->kind($args['kind'] ?? null);
        $ids = $this->ids($args);
        $psid = $this->str($args, 'psid_no') ?: $this->fail('psid_no is required.');

        $q = $this->query($agent, $kind)->whereIn('id', $ids);
        $found = (clone $q)->count();

        if ($found !== count($ids)) {
            $this->fail(($found ? "Only {$found} of " . count($ids) : 'None') . " of those ids belong to {$agent->name}'s {$kind}. Check them with list_entries.");
        }

        $conflicting = (clone $q)->whereNotNull('psid_no')->where('psid_no', '!=', '')->where('psid_no', '!=', $psid)
            ->pluck('psid_no', 'id');

        if ($conflicting->isNotEmpty() && empty($args['reassign'])) {
            $this->fail(sprintf(
                '%d of these entries are already on another PSID (%s). Ask the user, then call again with reassign true if they want them moved.',
                $conflicting->count(),
                $conflicting->unique()->implode(', ')
            ));
        }

        $affected = $q->update(['psid_no' => $psid, 'updated_at' => now()]);
        Activity::record('psid_assigned', $kind === 'salaries' ? 'WhtSalary' : 'WhtPurchase', null, $agent->client_id, "PSID {$psid} assigned to {$affected} {$kind} entries of {$agent->name}", ['ids' => $ids]);

        return [
            'updated'    => $affected,
            'psid_no'    => $psid,
            'reassigned' => $conflicting->count(),
            'tax_total'  => round($this->taxOf($agent, $kind, $ids), 2),
        ];
    }

    private function recordCpr(array $args): array
    {
        $agent = $this->agent($args['agent'] ?? '');
        $psid = $this->str($args, 'psid_no') ?: $this->fail('psid_no is required.');
        $cpr = $this->str($args, 'cpr_no') ?: $this->fail('cpr_no is required.');
        $date = $this->date($this->str($args, 'cpr_date'), 'CPR date');
        $ids = !empty($args['ids']) ? $this->ids($args) : null;
        $kinds = !empty($args['kind']) ? [$this->kind($args['kind'])] : self::KINDS;

        $queries = [];
        foreach ($kinds as $kind) {
            $q = $this->query($agent, $kind)->where('psid_no', $psid);
            if ($ids) {
                $q->whereIn('id', $ids);
            }
            $queries[$kind] = $q;
        }

        $matched = array_sum(array_map(fn($q) => (clone $q)->count(), $queries));

        if ($matched === 0) {
            $this->fail("No entries of {$agent->name} carry PSID {$psid}" . ($ids ? ' among those ids' : '') . '. Check list_challans.');
        }

        $clashes = collect($queries)->flatMap(fn($q) => (clone $q)
            ->whereNotNull('cpr_no')->where('cpr_no', '!=', '')->where('cpr_no', '!=', $cpr)
            ->pluck('cpr_no'))->unique();

        if ($clashes->isNotEmpty() && empty($args['overwrite'])) {
            $this->fail("Some of these entries already carry a different CPR ({$clashes->implode(', ')}). Ask the user, then call again with overwrite true to replace it.");
        }

        $result = [];
        DB::transaction(function () use ($queries, $cpr, $date, &$result) {
            foreach ($queries as $kind => $q) {
                $result[$kind] = $q->update(['cpr_no' => $cpr, 'cpr_date' => $date, 'updated_at' => now()]);
            }
        });

        Activity::record('cpr_recorded', 'WhtChallan', null, $agent->client_id, "CPR {$cpr} recorded on PSID {$psid} of {$agent->name} (" . array_sum($result) . ' entries)', ['psid_no' => $psid, 'cpr_date' => $date] + $result);

        $tax = DB::table('wht_purchases')->where('wht_company_id', $agent->id)->where('psid_no', $psid)->sum('tax_withheld')
             + DB::table('wht_salaries')->where('wht_company_id', $agent->id)->where('psid_no', $psid)->sum('tax_deducted');

        return [
            'agent'       => $agent->name,
            'psid_no'     => $psid,
            'cpr_no'      => $cpr,
            'cpr_date'    => $date,
            'updated'     => $result,
            'psid_tax'    => round((float) $tax, 2),
            'replaced'    => $clashes->values(),
            'message'     => 'CPR ' . $cpr . ' recorded against ' . array_sum($result) . " entries on PSID {$psid}." . ($date ? '' : ' No CPR date was given.'),
        ];
    }

    private function clearPsidCpr(array $args): array
    {
        $agent = $this->agent($args['agent'] ?? '');
        $kind = $this->kind($args['kind'] ?? null);
        $ids = $this->ids($args);
        $what = $this->oneOf($this->str($args, 'what'), ['cpr', 'psid'], 'what') ?? $this->fail('what is required.');

        $fields = $what === 'psid'
            ? ['psid_no' => null, 'cpr_no' => null, 'cpr_date' => null]
            : ['cpr_no' => null, 'cpr_date' => null];

        $affected = $this->query($agent, $kind)->whereIn('id', $ids)->update($fields + ['updated_at' => now()]);
        Activity::record('psid_cleared', $kind === 'salaries' ? 'WhtSalary' : 'WhtPurchase', null, $agent->client_id, "Cleared {$what} on {$affected} {$kind} entries of {$agent->name}", ['ids' => $ids]);

        return ['cleared' => $what === 'psid' ? 'PSID and CPR' : 'CPR', 'entries' => $affected];
    }

    // ── parties ──────────────────────────────────────────────────────────────

    private function findParties(array $args): array
    {
        $agent = $this->agent($args['agent'] ?? '');
        $search = trim((string) ($args['search'] ?? ''));

        $q = $agent->parties();

        if ($search !== '') {
            $digits = preg_replace('/[^0-9]/', '', $search);
            $q->where(function ($w) use ($search, $digits) {
                $w->where('name', 'like', "%{$search}%");
                if ($digits !== '') {
                    $w->orWhere('cnic_ntn', 'like', "%{$digits}%");
                }
            });
        }

        return [
            'agent'   => $agent->name,
            'parties' => $q->orderBy('name')->limit(50)
                ->get(['id', 'name', 'cnic_ntn', 'type', 'category', 'atl_status', 'is_active', 'default_section', 'default_calc_mode'])
                ->toArray(),
        ];
    }

    private function createParty(array $args): array
    {
        $agent = $this->agent($args['agent'] ?? '');

        $name = trim((string) ($args['name'] ?? ''));
        $category = strtolower(trim((string) ($args['category'] ?? '')));
        $atl = strtolower(trim((string) ($args['atl_status'] ?? '')));

        if ($name === '') {
            $this->fail('A party name is required.');
        }

        // No defaults on purpose: both of these change the tax rate.
        if (!in_array($category, ['company', 'individual', 'aop'], true)) {
            $this->fail('category must be company, individual or aop. Ask the user — do not infer it, it changes the tax rate.');
        }

        if (!in_array($atl, ['filer', 'non-filer'], true)) {
            $this->fail('atl_status must be filer or non-filer. Ask the user — do not infer it, it changes the tax rate.');
        }

        $cnic = preg_replace('/[^0-9]/', '', (string) ($args['cnic_ntn'] ?? ''));

        if ($cnic !== '') {
            $existing = $agent->parties()->where('cnic_ntn', $cnic)->first();

            if ($existing) {
                return [
                    'created' => false,
                    'party'   => $existing->only(['id', 'name', 'cnic_ntn', 'type', 'category', 'atl_status']),
                    'message' => "A party with that CNIC/NTN already exists as '{$existing->name}'. Using it rather than creating a duplicate.",
                ];
            }
        }

        $type = strtolower(trim((string) ($args['type'] ?? 'vendor')));
        $type = in_array($type, ['vendor', 'employee', 'both'], true) ? $type : 'vendor';

        $party = WhtParty::create([
            'wht_company_id'    => $agent->id,
            'name'              => $name,
            'cnic_ntn'          => $cnic ?: null,
            'type'              => $type,
            'category'          => $category,
            'atl_status'        => $atl,
            'default_section'   => trim((string) ($args['default_section'] ?? '')) ?: null,
            'default_calc_mode' => ($args['default_calc_mode'] ?? null) === 'net' ? 'net' : 'gross',
            'address'           => trim((string) ($args['address'] ?? '')) ?: null,
            'city'              => trim((string) ($args['city'] ?? '')) ?: null,
        ]);

        return [
            'created' => true,
            'party'   => $party->only(['id', 'name', 'cnic_ntn', 'type', 'category', 'atl_status', 'default_calc_mode']),
            'message' => "Created {$party->name} as a {$category} {$type}, {$atl}. Re-run preview_import to pick up their rows.",
        ];
    }

    private function updateParty(array $args): array
    {
        $agent = $this->agent($args['agent'] ?? '');
        $party = $this->party($agent, $this->str($args, 'party') ?? '');

        $changes = [];

        foreach (['name', 'address', 'city', 'default_section'] as $f) {
            if (($v = $this->str($args, $f)) !== null) {
                $changes[$f] = $v === '' ? ($f === 'name' ? $this->fail('name cannot be blank.') : null) : $v;
            }
        }

        if (($v = $this->str($args, 'cnic_ntn')) !== null) {
            $digits = preg_replace('/[^0-9]/', '', $v);
            if ($digits !== '' && $agent->parties()->where('cnic_ntn', $digits)->where('id', '!=', $party->id)->exists()) {
                $this->fail("Another party of {$agent->name} already has CNIC/NTN {$digits}.");
            }
            $changes['cnic_ntn'] = $digits ?: null;
        }

        $enums = [
            'type'              => ['vendor', 'employee', 'both'],
            'category'          => ['company', 'individual', 'aop'],
            'atl_status'        => ['filer', 'non-filer'],
            'default_calc_mode' => ['gross', 'net'],
        ];

        foreach ($enums as $f => $allowed) {
            if ($v = $this->oneOf($this->str($args, $f), $allowed, $f)) {
                $changes[$f] = $v;
            }
        }

        if (array_key_exists('is_active', $args)) {
            $changes['is_active'] = (bool) $args['is_active'];
        }

        if ($changes === []) {
            $this->fail('Nothing to change was given.');
        }

        $before = $party->only(array_keys($changes));
        $party->update($changes);

        return [
            'party'   => $party->only(['id', 'name', 'cnic_ntn', 'type', 'category', 'atl_status', 'default_section', 'default_calc_mode', 'is_active']),
            'before'  => $before,
            'message' => 'Updated. Entries already saved keep the tax they were computed with; re-import or edit them if they should change.',
        ];
    }

    // ── import ───────────────────────────────────────────────────────────────

    private function previewImport(array $args): array
    {
        $agent = $this->agent($args['agent'] ?? '');
        $kind = ($args['kind'] ?? 'purchases') === 'salaries' ? 'salaries' : 'purchases';
        $rows = $args['rows'] ?? [];

        if (!is_array($rows) || $rows === []) {
            $this->fail('No rows supplied.');
        }

        if (count($rows) > 2000) {
            $this->fail('Too many rows in one call — split into batches of 2000 or fewer.');
        }

        $analysis = $this->importer->analyseRows($agent, $rows, $kind);
        $summary = $analysis['summary'];

        $token = Str::uuid()->toString();

        Cache::put("wht_mcp_import:{$token}", [
            'agent_id' => $agent->id,
            'kind'     => $kind,
            'rows'     => $analysis['rows']->toArray(),
        ], now()->addMinutes(self::IMPORT_MINUTES));

        return [
            'token'   => $token,
            'agent'   => $agent->name,
            'kind'    => $kind,
            'summary' => [
                'total'          => $summary['total'],
                'will_import'    => $summary['ok'] + $summary['warning'],
                'clean'          => $summary['ok'],
                'with_warnings'  => $summary['warning'],
                'blocked'        => $summary['blocked'],
                'gross_total'    => round($summary['gross'], 2),
                'tax_total'      => round($summary['tax'], 2),
                'unknown_payees' => $summary['unknown'],
            ],
            'rows' => $analysis['rows']->map(fn($r) => [
                'row'            => $r['line'],
                'status'         => $r['status'],
                'payee'          => $r['party_name'] ?? $r['raw_payee'],
                'section'        => $r['section'],
                'period_month'   => $r['period_month'],
                'calc_mode'      => $r['calc_mode'] ?? null,
                'gross_amount'   => $r['gross_amount'],
                'tax_rate'       => $r['tax_rate'],
                'tax_year'       => $r['tax_year'] ?? null,
                'taxable_salary' => $r['taxable_salary'] ?? null,
                'exempt_amount'  => $r['exempt_amount'] ?? null,
                'tax_withheld'   => $r['tax_withheld'],
                'problems'       => $r['problems'],
                'warnings'       => $r['warnings'],
            ])->values(),
            'next_step' => 'Show this summary to the user. Call commit_import with the token only once they agree. Blocked rows will be skipped; unknown payees must be added first (create_party).',
        ];
    }

    private function commitImport(array $args): array
    {
        $token = $args['token'] ?? '';
        $cached = $token ? Cache::get("wht_mcp_import:{$token}") : null;

        if (!$cached) {
            $this->fail('That preview has expired or was already used. Run preview_import again.');
        }

        // Single-use: drop it before writing, so a retry cannot double-import.
        Cache::forget("wht_mcp_import:{$token}");

        $agent = WhtCompany::findOrFail($cached['agent_id']);
        $includeWarnings = $args['include_warnings'] ?? true;

        $importable = collect($cached['rows'])->filter(function ($r) use ($includeWarnings) {
            if ($r['status'] === WhtTransactionImporter::STATUS_BLOCKED) {
                return false;
            }

            return $includeWarnings || $r['status'] === WhtTransactionImporter::STATUS_OK;
        });

        if ($importable->isEmpty()) {
            return ['created' => 0, 'message' => 'Nothing to import with those options.'];
        }

        $kind = $cached['kind'] ?? 'purchases';
        $created = [];
        $actor = $this->actor()->id;

        DB::transaction(function () use ($importable, $agent, $kind, $actor, &$created) {
            foreach ($importable as $r) {
                $created[] = $this->persist($agent, $kind, $r, $actor)->id;
            }
        });

        $where = $kind === 'salaries' ? 'WHT → Salaries' : 'WHT → Payments';

        return [
            'created'   => count($created),
            'ids'       => $created,
            'agent'     => $agent->name,
            'kind'      => $kind,
            'tax_total' => round($importable->sum('tax_withheld'), 2),
            'message'   => 'Imported ' . count($created) . ' ' . ($kind === 'salaries' ? 'salary records' : 'payments')
                           . " into {$agent->name}. Review them in the app under {$where}.",
        ];
    }

    // ── delete ───────────────────────────────────────────────────────────────

    private function previewDelete(array $args): array
    {
        $agent = $this->agent($args['agent'] ?? '');
        $kind = $this->kind($args['kind'] ?? null);
        $ids = $this->ids($args);
        $isSalary = $kind === 'salaries';

        $items = $this->query($agent, $kind)->whereIn('id', $ids)->with($isSalary ? 'employee' : 'party')->get();
        $rows = $this->batcher->mapRows($items, $kind);

        $paid = $rows->filter(fn($r) => filled($r['cpr_no']));
        $deletable = $rows->reject(fn($r) => filled($r['cpr_no']))->values();
        $missing = array_values(array_diff($ids, $rows->pluck('id')->all()));

        $token = $deletable->isNotEmpty()
            ? $this->stage('wht_delete', ['agent_id' => $agent->id, 'kind' => $kind, 'ids' => $deletable->pluck('id')->all()])
            : null;

        return [
            'token'       => $token,
            'agent'       => $agent->name,
            'kind'        => $kind,
            'will_delete' => $deletable->map(fn($r) => [
                'id' => $r['id'], 'period' => $r['period'], 'payee' => $r['payee_name'],
                'gross' => $r['gross_amount'], 'tax' => $r['tax_withheld'], 'psid_no' => $r['psid_no'],
            ]),
            'refused_paid'  => $paid->pluck('id')->values(),
            'not_found'     => $missing,
            'next_step'     => $token
                ? 'Show this list to the user. Call confirm_delete_entries with the token only once they agree.'
                : 'Nothing can be deleted.',
        ];
    }

    private function confirmDelete(array $args): array
    {
        $staged = $this->unstage($args['token'] ?? null, 'wht_delete');
        $agent = WhtCompany::findOrFail($staged['agent_id']);

        // Re-check the CPR: it may have been recorded since the preview.
        $deleted = $this->query($agent, $staged['kind'])
            ->whereIn('id', $staged['ids'])
            ->where(fn($w) => $w->whereNull('cpr_no')->orWhere('cpr_no', ''))
            ->delete();

        Activity::record('deleted', $staged['kind'] === 'salaries' ? 'WhtSalary' : 'WhtPurchase', null, $agent->client_id, "Deleted {$deleted} {$staged['kind']} entries of {$agent->name}", ['ids' => $staged['ids']]);

        return ['deleted' => $deleted, 'agent' => $agent->name, 'kind' => $staged['kind']];
    }

    // ── agents, single entries, challans ─────────────────────────────────────

    private function saveAgent(array $args, ?WhtCompany $agent): array
    {
        $data = [];

        if (($v = $this->str($args, 'name')) !== null) {
            $data['name'] = $v !== '' ? mb_substr($v, 0, 150) : $this->fail('name cannot be blank.');
            $dup = WhtCompany::whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($v)])->when($agent, fn($q) => $q->where('id', '!=', $agent->id))->first();
            if ($dup) {
                $this->fail("An agent named '{$dup->name}' already exists (id {$dup->id}).");
            }
        }
        if (($v = $this->str($args, 'ntn_cnic')) !== null) {
            $data['ntn_cnic'] = $v === '' ? null : mb_substr($v, 0, 20);
        }
        foreach (['office_reference' => 50, 'address' => 2000] as $f => $max) {
            if (($v = $this->str($args, $f)) !== null) {
                $data[$f] = $v === '' ? null : mb_substr($v, 0, $max);
            }
        }
        if (array_key_exists('client', $args)) {
            $data['client_id'] = $this->optionalClient($args['client'])?->id;
        }
        if (array_key_exists('is_active', $args)) {
            $data['is_active'] = (bool) $args['is_active'];
        }

        if ($agent === null) {
            $data['name'] ?? $this->fail('name is required.');
            $agent = WhtCompany::create($data + ['is_active' => true]);
            $created = true;
        } else {
            $data ?: $this->fail('Nothing to change was given.');
            $agent->update($data);
            $created = false;
        }

        $agent = $agent->fresh();

        return [
            'created' => $created,
            'agent'   => $agent->only(['id', 'name', 'ntn_cnic', 'office_reference', 'address', 'is_active', 'client_id'])
                + ['client' => $agent->client_id ? \App\Models\Client::whereKey($agent->client_id)->value('name') : null,
                   'parties' => $agent->parties()->count()],
        ];
    }

    private function addEntry(array $args): array
    {
        $agent = $this->agent($args['agent'] ?? '');
        $kind = $this->kind($args['kind'] ?? null);

        $r = $this->analyseOne($agent, $kind, array_diff_key($args, ['agent' => 1, 'kind' => 1, 'accept_warnings' => 1]), !empty($args['accept_warnings']));
        $entry = $this->persist($agent, $kind, $r, $this->actor()->id);

        return ['created' => true, 'warnings' => $r['warnings'], 'entry' => $this->entryState($agent, $kind, $entry->id)];
    }

    private function updateEntry(array $args): array
    {
        $agent = $this->agent($args['agent'] ?? '');
        $kind = $this->kind($args['kind'] ?? null);
        $isSalary = $kind === 'salaries';
        $entry = $this->query($agent, $kind)->with($isSalary ? 'employee' : 'party')->find((int) ($args['id'] ?? 0))
            ?? $this->fail("No {$kind} entry with that id under {$agent->name}.");

        if (filled($entry->cpr_no)) {
            $this->fail("This entry is already paid (CPR {$entry->cpr_no}). Clear the CPR first with clear_psid_cpr if it really must change.");
        }

        $party = $isSalary ? $entry->employee : $entry->party;
        $before = $this->entryState($agent, $kind, $entry->id);

        // The entry as it was keyed, with the changes laid over it.
        $row = [
            'payee_name'     => $party?->name,
            'payee_cnic_ntn' => $party?->cnic_ntn,
            'payment_date'   => $entry->payment_date?->toDateString(),
            'period_month'   => ($isSalary ? $entry->salary_month : $entry->period_month)?->format('Y-m'),
            'section'        => $entry->section,
            'amount'         => (float) ($isSalary ? $entry->input_amount : ($entry->calc_mode === 'net' ? $entry->net_payment : $entry->gross_amount)),
            'amount_basis'   => $entry->calc_mode,
            'remarks'        => $isSalary ? null : $entry->remarks,
        ];
        if ($isSalary) {
            $row['exempt_rate'] = $entry->exempt_rate;
        }

        $changed = array_intersect_key($args, array_flip(['payee_name', 'payee_cnic_ntn', 'payment_date', 'period_month', 'section', 'amount', 'amount_basis', 'remarks']));
        if ($changed === []) {
            $this->fail('Nothing to change was given.');
        }
        // A new payee name without a CNIC must not keep matching the old CNIC.
        if (isset($changed['payee_name']) && !isset($changed['payee_cnic_ntn'])) {
            $row['payee_cnic_ntn'] = '';
        }

        $r = $this->analyseOne($agent, $kind, array_merge($row, $changed), !empty($args['accept_warnings']));

        $entry->update($isSalary ? [
            'employee_id'       => $r['party_id'],
            'salary_month'      => $r['period_month'] . '-01',
            'payment_date'      => $r['payment_date'],
            'section'           => $r['section'],
            'calc_mode'         => $r['calc_mode'],
            'input_amount'      => $r['input_amount'],
            'taxable_salary'    => $r['taxable_salary'],
            'exempt_amount'     => $r['exempt_amount'],
            'exempt_rate'       => $r['exempt_rate'],
            'total_salary'      => $r['gross_amount'],
            'tax_deducted'      => $r['tax_withheld'],
            'final_net_payment' => $r['net_payment'],
            'tax_year'          => $r['tax_year'],
        ] : [
            'party_id'     => $r['party_id'],
            'period_month' => $r['period_month'] . '-01',
            'payment_date' => $r['payment_date'],
            'section'      => $r['section'],
            'calc_mode'    => $r['calc_mode'],
            'gross_amount' => $r['gross_amount'],
            'tax_rate'     => $r['tax_rate'],
            'tax_rate_id'  => $r['tax_rate_id'],
            'rate_source'  => $r['rate_source'] ?? 'matrix',
            'tax_withheld' => $r['tax_withheld'],
            'net_payment'  => $r['net_payment'],
            'remarks'      => $r['remarks'],
        ]);

        $after = $this->entryState($agent, $kind, $entry->id);

        return [
            'updated'  => array_keys($changed),
            'warnings' => $r['warnings'],
            'before'   => $before,
            'after'    => $after,
            'note'     => filled($entry->psid_no) ? "This entry is on PSID {$entry->psid_no}; if the tax changed, that PSID no longer matches and may need to be regenerated." : null,
        ];
    }

    private function getChallan(array $args): array
    {
        $agent = $this->agent($args['agent'] ?? '');
        $psid = $this->str($args, 'psid_no') ?: $this->fail('psid_no is required.');

        $entries = [];
        foreach (self::KINDS as $kind) {
            $items = $this->query($agent, $kind)->where('psid_no', $psid)->with($kind === 'salaries' ? 'employee' : 'party')->orderBy('payment_date')->get();
            $entries[$kind] = $this->batcher->mapRows($items, $kind)->map(fn($r) => $this->entryRow($r))->values();
        }

        $all = collect($entries)->flatten(1);
        if ($all->isEmpty()) {
            $this->fail("No entries of {$agent->name} carry PSID {$psid}. See list_challans.");
        }

        return [
            'agent'      => $agent->name,
            'psid_no'    => $psid,
            'cpr_no'     => $all->pluck('cpr_no')->filter()->unique()->values(),
            'cpr_date'   => $all->pluck('cpr_date')->filter()->unique()->values(),
            'paid'       => $all->every(fn($e) => filled($e['cpr_no'])),
            'periods'    => $all->pluck('period')->unique()->sort()->values(),
            'entries'    => $all->count(),
            'total_tax'  => round($all->sum('tax'), 2),
            'by_section' => $all->groupBy('section')->map(fn($g) => ['entries' => $g->count(), 'gross' => round($g->sum('gross'), 2), 'tax' => round($g->sum('tax'), 2)]),
            'vendor_entries' => $entries['purchases'],
            'salary_entries' => $entries['salaries'],
        ];
    }

    /** Run one row through the importer; refuse it if the importer would block it. */
    private function analyseOne(WhtCompany $agent, string $kind, array $row, bool $acceptWarnings): array
    {
        $r = $this->importer->analyseRows($agent, [$row], $kind)['rows']->first();

        if (!$r) {
            $this->fail('The row is empty — give a payee and an amount.');
        }
        if ($r['status'] === WhtTransactionImporter::STATUS_BLOCKED) {
            $this->fail('Not saved: ' . implode(' ', $r['problems']));
        }
        if ($r['warnings'] && !$acceptWarnings) {
            $this->fail('Not saved yet — the server raised warnings: ' . implode(' ', $r['warnings'])
                . " It would compute tax {$r['tax_withheld']} on {$r['gross_amount']}. Show this to the user; if they agree, call again with accept_warnings: true.");
        }

        return $r;
    }

    private function persist(WhtCompany $agent, string $kind, array $r, ?int $actor)
    {
        if ($kind === 'salaries') {
            return WhtSalary::create([
                'wht_company_id'    => $agent->id,
                'employee_id'       => $r['party_id'],
                'salary_month'      => $r['period_month'] . '-01',
                'payment_date'      => $r['payment_date'],
                'section'           => $r['section'],
                'calc_mode'         => $r['calc_mode'],
                'input_amount'      => $r['input_amount'],
                'taxable_salary'    => $r['taxable_salary'],
                'exempt_amount'     => $r['exempt_amount'],
                'exempt_rate'       => $r['exempt_rate'],
                'total_salary'      => $r['gross_amount'],
                'tax_deducted'      => $r['tax_withheld'],
                'final_net_payment' => $r['net_payment'],
                'tax_year'          => $r['tax_year'],
                'created_by'        => $actor,
            ]);
        }

        return WhtPurchase::create([
            'wht_company_id' => $agent->id,
            'party_id'       => $r['party_id'],
            'period_month'   => $r['period_month'] . '-01',
            'payment_date'   => $r['payment_date'],
            'section'        => $r['section'],
            'calc_mode'      => $r['calc_mode'],
            'gross_amount'   => $r['gross_amount'],
            'tax_rate'       => $r['tax_rate'],
            'tax_rate_id'    => $r['tax_rate_id'],
            'rate_source'    => $r['rate_source'] ?? 'matrix',
            'tax_withheld'   => $r['tax_withheld'],
            'net_payment'    => $r['net_payment'],
            'remarks'        => $r['remarks'],
            'created_by'     => $actor,
        ]);
    }

    private function entryState(WhtCompany $agent, string $kind, int $id): array
    {
        $isSalary = $kind === 'salaries';
        $e = $this->query($agent, $kind)->with($isSalary ? 'employee' : 'party')->findOrFail($id);
        $row = $this->entryRow($this->batcher->mapRows(collect([$e]), $kind)->first());

        return $row + ($isSalary ? [
            'basis'          => $e->calc_mode,
            'amount_entered' => (float) $e->input_amount,
            'taxable_salary' => (float) $e->taxable_salary,
            'exempt_amount'  => (float) $e->exempt_amount,
            'tax_year'       => $e->tax_year,
            'net_paid'       => (float) $e->final_net_payment,
        ] : [
            'basis'    => $e->calc_mode,
            'net_paid' => (float) $e->net_payment,
            'remarks'  => $e->remarks,
        ]);
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** An agent by id or exact name; partial names list the candidates instead of guessing. */
    private function agent(string $key): WhtCompany
    {
        $key = trim($key);

        $found = ctype_digit($key)
            ? WhtCompany::whereKey($key)->get()
            : WhtCompany::whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($key)])->get();

        if ($found->count() === 1) {
            return $found->first();
        }

        $close = $key === '' ? collect() : WhtCompany::where('name', 'like', "%{$key}%")->limit(6)->get();
        $this->fail(($found->count() > 1 ? "Several agents are named '{$key}'." : "No withholding agent is named exactly '{$key}'.")
            . ($close->isNotEmpty() ? ' Candidates: ' . $close->map(fn($a) => "{$a->id}: {$a->name}")->implode('; ') . '. Pass the id.' : ' Call list_agents.'));
    }

    /** A party by id, exact name or exact CNIC/NTN. */
    private function party(WhtCompany $agent, string $key): WhtParty
    {
        $key = trim($key);
        $digits = preg_replace('/[^0-9]/', '', $key);

        $found = match (true) {
            ctype_digit($key) && strlen($key) < 7 => $agent->parties()->whereKey($key)->get(),
            strlen($digits) >= 7 && strlen($digits) === strlen(preg_replace('/[\s-]/', '', $key)) => $agent->parties()->where('cnic_ntn', $digits)->get(),
            default => $agent->parties()->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($key)])->get(),
        };

        if ($found->count() === 1) {
            return $found->first();
        }

        $close = $agent->parties()->where('name', 'like', "%{$key}%")->limit(6)->get();
        $this->fail(($found->count() > 1 ? "Several parties match '{$key}'." : "No party of {$agent->name} matches '{$key}' exactly.")
            . ($close->isNotEmpty() ? ' Candidates: ' . $close->map(fn($p) => "{$p->id}: {$p->name}")->implode('; ') . '. Pass the id.' : ''));
    }

    private function query(WhtCompany $agent, string $kind)
    {
        return $kind === 'salaries' ? $agent->salaries() : $agent->purchases();
    }

    private function kind(mixed $v): string
    {
        return in_array($v, self::KINDS, true) ? $v : $this->fail('kind must be purchases or salaries.');
    }

    private function ids(array $args): array
    {
        $ids = array_values(array_unique(array_map('intval', (array) ($args['ids'] ?? []))));

        return $ids ?: $this->fail('ids is required — get them from list_entries.');
    }

    private function taxOf(WhtCompany $agent, string $kind, array $ids): float
    {
        return (float) $this->query($agent, $kind)->whereIn('id', $ids)
            ->sum($kind === 'salaries' ? 'tax_deducted' : 'tax_withheld');
    }

    private function month(?string $v): Carbon
    {
        $v = $v ?: now()->subMonth()->format('Y-m');

        try {
            return Carbon::createFromFormat('Y-m-d', $v . '-01')->startOfMonth();
        } catch (\Throwable) {
            $this->fail("Could not read '{$v}' as a tax period. Use YYYY-MM.");
        }
    }
}
