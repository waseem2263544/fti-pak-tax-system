<?php

namespace App\Mcp\Toolsets;

use App\Mcp\Toolset;
use App\Models\Client;
use App\Models\ClientService;
use App\Models\ItReturnTracker;
use App\Models\Proceeding;
use App\Models\Process;
use App\Models\Service;
use App\Models\StReturnTracker;
use App\Models\Task;
use App\Models\User;
use App\Models\WhtCompany;
use App\Support\Activity;
use Illuminate\Support\Facades\DB;

/**
 * Clients, the service catalogue, which services each client takes, the team
 * and their workload.
 *
 * Portal credentials (FBR/IRIS, KPRA, PRA, SECP, bank) are never read, returned
 * or written here — not even when merging two clients. They stay in the app.
 */
class ClientToolset extends Toolset
{
    private const TYPES = ['Individual', 'AOP', 'Company'];
    private const FREQUENCIES = ['monthly', 'quarterly', 'annual', 'one_off'];
    private const SERVICE_STATUSES = ['active', 'paused', 'ended'];

    /** Editable profile fields => max length (null = number/date handled separately). */
    private const PROFILE = [
        'email' => 255, 'contact_no' => 50, 'whatsapp' => 30, 'contact_person' => 150,
        'ntn' => 20, 'strn' => 20, 'cnic' => 30, 'address' => 1000, 'city' => 100, 'rto' => 150,
        'notes' => 20000, 'folder_link' => 255,
    ];

    /** Never copied, moved into view or returned. */
    private const CREDENTIALS = [
        'fbr_username', 'fbr_password', 'it_pin_code', 'kpra_username', 'kpra_password',
        'kpra_pin', 'secp_password', 'secp_pin',
    ];

    public function tools(): array
    {
        $client = ['type' => 'string', 'description' => 'Client id or exact name.'];
        $user = ['type' => 'string', 'description' => 'Team member id, email or exact name.'];
        $profile = [
            'name'           => ['type' => 'string'],
            'type'           => ['type' => 'string', 'enum' => self::TYPES, 'description' => 'Taxpayer type.'],
            'email'          => ['type' => 'string'],
            'contact_no'     => ['type' => 'string'],
            'whatsapp'       => ['type' => 'string'],
            'contact_person' => ['type' => 'string'],
            'ntn'            => ['type' => 'string'],
            'strn'           => ['type' => 'string', 'description' => 'Sales tax registration number.'],
            'cnic'           => ['type' => 'string', 'description' => 'CNIC, or registration number for a company/AOP.'],
            'address'        => ['type' => 'string'],
            'city'           => ['type' => 'string'],
            'rto'            => ['type' => 'string', 'description' => 'RTO / LTO / jurisdiction.'],
            'fee'            => ['type' => 'number', 'description' => 'Overall agreed fee. Per-service fees go in set_client_services.'],
            'client_since'   => ['type' => 'string', 'description' => 'YYYY-MM-DD.'],
            'assigned_to'    => $user + ['description' => 'Staff member responsible. Empty string clears.'],
            'notes'          => ['type' => 'string', 'description' => 'Replaces the notes.'],
            'folder_link'    => ['type' => 'string', 'description' => 'SharePoint folder URL. Documents are filed here.'],
        ];
        $serviceItem = [
            'type' => 'object',
            'properties' => [
                'service'    => ['type' => 'string', 'description' => 'Service id or exact name.'],
                'action'     => ['type' => 'string', 'enum' => ['add', 'update', 'remove'], 'description' => 'remove ends the service (kept as history). Default add, or update if already linked.'],
                'start_date' => ['type' => 'string'],
                'frequency'  => ['type' => 'string', 'enum' => self::FREQUENCIES],
                'fee'        => ['type' => 'number'],
                'status'     => ['type' => 'string', 'enum' => self::SERVICE_STATUSES],
                'ended_on'   => ['type' => 'string'],
                'notes'      => ['type' => 'string'],
            ],
            'required' => ['service'],
        ];

        return [
            // ── clients ──
            'find_clients' => [
                'description' => 'Search and filter clients: by name/email/phone/NTN/CNIC text, type, service, assigned staff, active or archived, RTO, city. Paged. Never returns portal credentials.',
                'properties'  => [
                    'search'   => ['type' => 'string', 'description' => 'Part of name, email, phone, NTN, STRN or CNIC.'],
                    'type'     => ['type' => 'string', 'enum' => self::TYPES],
                    'service'  => ['type' => 'string', 'description' => 'Only clients with this service active.'],
                    'assigned' => $user,
                    'active'   => ['type' => 'string', 'enum' => ['active', 'archived', 'all'], 'description' => 'Default active.'],
                    'rto'      => ['type' => 'string', 'description' => 'Part of the RTO / jurisdiction.'],
                    'city'     => ['type' => 'string'],
                ] + $this->paging(),
                'handler'     => fn($a) => $this->findClients($a),
            ],
            'get_client' => [
                'description' => 'Everything about one client: profile, services and fees, IT and sales tax return status, open tasks, processes, proceedings, FBR notices, recent documents, file numbers and WHT agents.',
                'properties'  => ['client' => $client],
                'required'    => ['client'],
                'handler'     => fn($a) => $this->getClient($a),
            ],
            'create_client' => [
                'description' => 'Add a client. name and type are required. Exact-name and NTN/CNIC duplicates are refused — check find_clients first. Portal credentials cannot be set here.',
                'properties'  => $profile,
                'required'    => ['name', 'type'],
                'handler'     => fn($a) => $this->createClient($a),
            ],
            'update_client' => [
                'description' => 'Change any profile field of a client. Only the fields given change. Returns the full record.',
                'properties'  => ['client' => $client] + $profile,
                'required'    => ['client'],
                'handler'     => fn($a) => $this->updateClient($a),
            ],
            'archive_client' => [
                'description' => 'Mark a client inactive (archived). Nothing is deleted; their history stays and they drop out of default searches and scheduled tasks.',
                'properties'  => ['client' => $client, 'reason' => ['type' => 'string', 'description' => 'Added to the notes.']],
                'required'    => ['client'],
                'handler'     => fn($a) => $this->setActive($a, false),
            ],
            'reactivate_client' => [
                'description' => 'Make an archived client active again.',
                'properties'  => ['client' => $client],
                'required'    => ['client'],
                'handler'     => fn($a) => $this->setActive($a, true),
            ],
            'preview_delete_client' => [
                'description' => 'Check whether a client can be deleted outright. Only a client with no linked records at all can be; otherwise this lists what is linked and suggests archive_client or merge. Returns a token for confirm_delete_client.',
                'properties'  => ['client' => $client],
                'required'    => ['client'],
                'handler'     => fn($a) => $this->previewDeleteClient($a),
            ],
            'confirm_delete_client' => [
                'description' => 'Delete the client previewed by preview_delete_client. Needs its token; only after the user agreed.',
                'properties'  => ['token' => ['type' => 'string']],
                'required'    => ['token'],
                'handler'     => fn($a) => $this->confirmDeleteClient($a),
            ],
            'preview_merge_clients' => [
                'description' => 'Plan merging a duplicate client into the one to keep: what records move, which blank profile fields get filled, and any clashes (e.g. both have a return tracker row). Nothing changes yet. Returns a token for confirm_merge_clients.',
                'properties'  => [
                    'keep'      => $client + ['description' => 'The client to keep (id or exact name).'],
                    'duplicate' => $client + ['description' => 'The duplicate to fold in and archive.'],
                ],
                'required'    => ['keep', 'duplicate'],
                'handler'     => fn($a) => $this->previewMerge($a),
            ],
            'confirm_merge_clients' => [
                'description' => 'Carry out the merge shown by preview_merge_clients. The duplicate is archived and marked merged, not deleted. Portal credentials are not copied. Needs the token; only after the user agreed.',
                'properties'  => ['token' => ['type' => 'string']],
                'required'    => ['token'],
                'handler'     => fn($a) => $this->confirmMerge($a),
            ],

            // ── services ──
            'list_services' => [
                'description' => 'The service catalogue (Sales Tax Return, Income Tax Return, WHT, etc.) with ids and how many clients have each active.',
                'properties'  => ['include_inactive' => ['type' => 'boolean']],
                'handler'     => fn($a) => $this->listServices($a),
            ],
            'create_service' => [
                'description' => 'Add a service to the catalogue.',
                'properties'  => [
                    'display_name'          => ['type' => 'string', 'description' => 'e.g. "Sales Tax Return".'],
                    'description'           => ['type' => 'string'],
                    'default_frequency'     => ['type' => 'string', 'enum' => self::FREQUENCIES],
                    'default_deadline_days' => ['type' => 'integer', 'description' => 'Days to complete a scheduled task for this service.'],
                ],
                'required'    => ['display_name'],
                'handler'     => fn($a) => $this->createService($a),
            ],
            'update_service' => [
                'description' => 'Rename or change a catalogue service, or deactivate it (is_active false) so it is no longer offered.',
                'properties'  => [
                    'service'               => ['type' => 'string', 'description' => 'Service id or exact name.'],
                    'display_name'          => ['type' => 'string'],
                    'description'           => ['type' => 'string'],
                    'default_frequency'     => ['type' => 'string', 'enum' => self::FREQUENCIES],
                    'default_deadline_days' => ['type' => 'integer'],
                    'is_active'             => ['type' => 'boolean'],
                ],
                'required'    => ['service'],
                'handler'     => fn($a) => $this->updateService($a),
            ],
            'set_client_services' => [
                'description' => 'Add, change or end services on one client, with start date, frequency, fee and status. Several in one call. Ending keeps the history.',
                'properties'  => ['client' => $client, 'services' => ['type' => 'array', 'items' => $serviceItem]],
                'required'    => ['client', 'services'],
                'handler'     => fn($a) => $this->setClientServices($a),
            ],
            'list_client_services' => [
                'description' => 'The services one client takes (active, paused and ended), with terms and fees, and the total active fee.',
                'properties'  => ['client' => $client],
                'required'    => ['client'],
                'handler'     => fn($a) => ['client' => $this->clientSummary($c = $this->client($a['client'] ?? '')), 'services' => $this->servicesOf($c), 'active_fee_total' => $this->activeFee($c)],
            ],

            // ── team ──
            'list_users' => [
                'description' => 'The team: ids, names, emails and roles. Use to assign work.',
                'handler'     => fn() => $this->listUsers(),
            ],
            'workload' => [
                'description' => 'Per team member: open tasks, overdue tasks, due in the next 7 days, open processes, hearings in the next 14 days, IT returns and sales tax returns still in progress. For one person or everyone.',
                'properties'  => ['user' => $user],
                'handler'     => fn($a) => $this->workload($a),
            ],
            'whats_due' => [
                'description' => 'Everything with a date in the next N days plus anything overdue: open tasks, open processes, hearings, sales tax returns not yet filed. For the office, one client or one team member.',
                'properties'  => [
                    'days'     => ['type' => 'integer', 'description' => 'Look-ahead in days. Default 14.'],
                    'client'   => $client,
                    'assignee' => $user,
                ],
                'handler'     => fn($a) => $this->whatsDue($a),
            ],
        ];
    }

    // ── clients ──────────────────────────────────────────────────────────────

    private function findClients(array $args): array
    {
        $q = Client::query();

        if ($s = $this->str($args, 'search')) {
            $digits = preg_replace('/[^0-9]/', '', $s);
            $q->where(function ($w) use ($s, $digits) {
                $w->where('name', 'like', "%{$s}%")
                  ->orWhere('email', 'like', "%{$s}%")
                  ->orWhere('contact_no', 'like', "%{$s}%")
                  ->orWhere('whatsapp', 'like', "%{$s}%");
                if (strlen($digits) >= 4) {
                    foreach (['ntn', 'strn', 'cnic'] as $f) {
                        $w->orWhereRaw("REPLACE(REPLACE({$f}, '-', ''), ' ', '') LIKE ?", ["%{$digits}%"]);
                    }
                }
            });
        }

        if ($t = $this->oneOf($this->str($args, 'type'), self::TYPES, 'type')) {
            $q->where('status', $t);
        }

        match ($this->str($args, 'active') ?: 'active') {
            'active'   => $q->where('is_active', true),
            'archived' => $q->where('is_active', false),
            'all'      => null,
            default    => $this->fail('active must be active, archived or all.'),
        };

        if ($svc = $this->str($args, 'service')) {
            $service = $this->service($svc);
            $q->whereHas('activeServices', fn($w) => $w->where('services.id', $service->id)->where('client_services.status', 'active'));
        }
        if ($u = $this->optionalUser($args['assigned'] ?? null)) {
            $q->where('assigned_to', $u->id);
        }
        if ($r = $this->str($args, 'rto')) {
            $q->where('rto', 'like', "%{$r}%");
        }
        if ($c = $this->str($args, 'city')) {
            $q->where('city', 'like', "%{$c}%");
        }

        return $this->page($q->orderBy('name'), $args, fn($c) => $this->clientState($c, false));
    }

    private function getClient(array $args): array
    {
        $c = $this->client($args['client'] ?? '');
        $tracker = ItReturnTracker::with('assignee:id,name')->where('client_id', $c->id)->first();

        return [
            'client'    => $this->clientState($c),
            'services'  => $this->servicesOf($c),
            'it_return' => $tracker ? ComplianceToolset::itState($tracker) : null,
            'st_returns' => StReturnTracker::where('client_id', $c->id)->orderByDesc('period')->limit(6)->get()
                ->map(fn($r) => ComplianceToolset::stState($r)),
            'open_tasks' => Task::where('client_id', $c->id)->where('status', '!=', 'completed')
                ->with('assignedUsers:id,name')->orderBy('due_date')->limit(30)->get()
                ->map(fn($t) => [
                    'id' => $t->id, 'title' => $t->title, 'status' => $t->status,
                    'due_date' => $t->due_date?->toDateString(), 'assigned' => $t->assignedUsers->pluck('name'),
                ]),
            'processes' => Process::where('client_id', $c->id)->with('assignedTo:id,name')->latest()->limit(20)->get()
                ->map(fn($p) => [
                    'id' => $p->id, 'title' => $p->title, 'template' => $p->template, 'stage' => $p->stage,
                    'due_date' => $p->due_date?->toDateString(), 'assigned_to' => $p->assignedTo?->name,
                ]),
            'proceedings' => Proceeding::where('client_id', $c->id)->latest()->limit(20)->get()
                ->map(fn($p) => [
                    'id' => $p->id, 'title' => $p->title, 'stage' => $p->stage, 'status' => $p->status,
                    'section' => $p->section, 'tax_year' => $p->tax_year, 'hearing_date' => $p->hearing_date?->toDateString(),
                ]),
            'fbr_notices' => \App\Models\FbrNotice::where('client_id', $c->id)->latest('notice_date')->limit(15)->get()
                ->map(fn($n) => [
                    'id' => $n->id, 'section' => $n->notice_section, 'tax_year' => $n->tax_year,
                    'notice_date' => $n->notice_date?->toDateString(), 'compliance_date' => $n->compliance_date?->toDateString(),
                    'status' => $n->status, 'subject' => $n->subject,
                ]),
            'recent_documents' => \App\Models\ClientFile::where('client_id', $c->id)->latest()->limit(10)->get()
                ->map(fn($f) => ['id' => $f->id, 'name' => $f->original_name, 'type' => $f->category, 'tax_year' => $f->tax_year, 'period' => $f->period, 'added' => $f->created_at?->toDateString()]),
            'file_numbers' => \App\Models\FileNumber::where('client_id', $c->id)->whereNull('voided_at')->orderBy('file_no')->get(['file_no', 'description']),
            'wht_agents'   => WhtCompany::where('client_id', $c->id)->get(['id', 'name']),
        ];
    }

    private function createClient(array $args): array
    {
        $name = $this->str($args, 'name') ?: $this->fail('name is required.');
        $type = $this->oneOf($this->str($args, 'type'), self::TYPES, 'type')
            ?? $this->fail('type (Individual, AOP or Company) is required. Ask the user.');

        if ($dup = Client::whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])->first()) {
            $this->fail("A client named '{$dup->name}' already exists (id {$dup->id}).");
        }

        $data = $this->profileChanges($args) + ['name' => mb_substr($name, 0, 255), 'status' => $type, 'is_active' => true];
        $this->assertUniqueIds($data);

        // NOT NULL in the database though optional on the form.
        $data['email'] ??= '';
        $data['contact_no'] ??= '';

        $c = Client::create($data);

        return ['created' => true, 'client' => $this->clientState($c->fresh())];
    }

    private function updateClient(array $args): array
    {
        $c = $this->client($args['client'] ?? '');
        $changes = $this->profileChanges($args);

        if (($name = $this->str($args, 'name')) !== null) {
            if ($name === '') {
                $this->fail('name cannot be blank.');
            }
            if (Client::whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])->where('id', '!=', $c->id)->exists()) {
                $this->fail("Another client is already named '{$name}'.");
            }
            $changes['name'] = mb_substr($name, 0, 255);
        }
        if ($t = $this->oneOf($this->str($args, 'type'), self::TYPES, 'type')) {
            $changes['status'] = $t;
        }
        if ($changes === []) {
            $this->fail('Nothing to change was given.');
        }

        $this->assertUniqueIds($changes, $c->id);
        foreach (['email', 'contact_no'] as $f) {
            if (array_key_exists($f, $changes) && $changes[$f] === null) {
                $changes[$f] = '';
            }
        }

        $c->update($changes);

        return ['updated' => array_keys($changes), 'client' => $this->clientState($c->fresh())];
    }

    private function setActive(array $args, bool $active): array
    {
        $c = $this->client($args['client'] ?? '');

        if ((bool) $c->is_active === $active) {
            return ['changed' => false, 'client' => $this->clientState($c), 'message' => $active ? 'Already active.' : 'Already archived.'];
        }

        $changes = ['is_active' => $active, 'archived_at' => $active ? null : now()];
        if (!$active && ($reason = $this->str($args, 'reason'))) {
            $changes['notes'] = trim(($c->notes ? $c->notes . "\n\n" : '') . 'Archived ' . now()->toDateString() . ': ' . $reason);
        }

        $c->update($changes);

        return ['changed' => true, 'client' => $this->clientState($c->fresh())];
    }

    private function previewDeleteClient(array $args): array
    {
        $c = $this->client($args['client'] ?? '');
        $linked = array_filter($this->linkedCounts($c->id));

        if ($linked) {
            return [
                'client'    => $this->clientSummary($c),
                'deletable' => false,
                'linked'    => $linked,
                'message'   => 'This client has linked records, so it cannot be deleted. Use archive_client to retire it, or preview_merge_clients if it is a duplicate.',
            ];
        }

        return [
            'client'    => $this->clientState($c),
            'deletable' => true,
            'token'     => $this->stage('client_delete', ['client_id' => $c->id]),
            'next_step' => 'Nothing else is linked. Confirm with the user, then call confirm_delete_client with this token.',
        ];
    }

    private function confirmDeleteClient(array $args): array
    {
        $staged = $this->unstage($args['token'] ?? null, 'client_delete');
        $c = Client::find($staged['client_id']) ?? $this->fail('That client no longer exists.');

        // Something may have been linked since the preview.
        if (array_filter($this->linkedCounts($c->id))) {
            $this->fail('Records were linked to this client after the preview, so it was not deleted. Archive it instead.');
        }

        $summary = $this->clientSummary($c);
        $c->delete();

        return ['deleted' => true, 'client' => $summary];
    }

    // ── merge ────────────────────────────────────────────────────────────────

    private function previewMerge(array $args): array
    {
        $keep = $this->client($args['keep'] ?? '');
        $dup = $this->client($args['duplicate'] ?? '');

        if ($keep->id === $dup->id) {
            $this->fail('keep and duplicate are the same client.');
        }

        $fills = [];
        foreach (array_merge(array_keys(self::PROFILE), ['fee', 'client_since', 'assigned_to']) as $f) {
            if (blank($keep->{$f}) && filled($dup->{$f})) {
                $fills[$f] = $dup->{$f} instanceof \DateTimeInterface ? $dup->{$f}->format('Y-m-d') : $dup->{$f};
            }
        }

        $clashes = [];
        if (ItReturnTracker::where('client_id', $keep->id)->exists() && ItReturnTracker::where('client_id', $dup->id)->exists()) {
            $clashes[] = 'Both have an IT return tracker row; the one on the kept client stays, the duplicate\'s stays on the archived duplicate.';
        }
        $stClash = StReturnTracker::where('client_id', $dup->id)
            ->whereIn('period', StReturnTracker::where('client_id', $keep->id)->pluck('period'))->count();
        if ($stClash) {
            $clashes[] = "{$stClash} sales tax period(s) exist on both; the kept client's rows win.";
        }
        if (collect(self::CREDENTIALS)->contains(fn($f) => filled($dup->getRawOriginal($f)))) {
            $clashes[] = 'The duplicate has portal credentials stored. They are NOT copied — re-enter any that are missing in the app.';
        }

        return [
            'keep'       => $this->clientState($keep),
            'duplicate'  => $this->clientState($dup),
            'will_move'  => array_filter($this->linkedCounts($dup->id)),
            'fill_blank_fields_on_keep' => $fills,
            'clashes'    => $clashes,
            'token'      => $this->stage('client_merge', ['keep' => $keep->id, 'dup' => $dup->id, 'fills' => array_keys($fills)]),
            'next_step'  => 'Show this to the user. Call confirm_merge_clients with the token only once they agree.',
        ];
    }

    private function confirmMerge(array $args): array
    {
        $staged = $this->unstage($args['token'] ?? null, 'client_merge');
        $keep = Client::find($staged['keep']) ?? $this->fail('The client to keep no longer exists.');
        $dup = Client::find($staged['dup']) ?? $this->fail('The duplicate no longer exists.');

        $moved = [];
        $left = [];

        DB::transaction(function () use ($keep, $dup, $staged, &$moved, &$left) {
            foreach ($this->clientTables() as $table) {
                $hasId = in_array('id', DB::getSchemaBuilder()->getColumnListing($table), true);
                $n = 0;
                $skipped = 0;

                $ids = $hasId ? DB::table($table)->where('client_id', $dup->id)->pluck('id') : collect([null]);

                foreach ($ids as $id) {
                    try {
                        $q = DB::table($table)->where('client_id', $dup->id);
                        $n += $hasId ? $q->where('id', $id)->update(['client_id' => $keep->id]) : $q->update(['client_id' => $keep->id]);
                    } catch (\Illuminate\Database\QueryException $e) {
                        // A unique key (one tracker row per client, one ST row per
                        // period…) already taken on the kept client: leave it.
                        if (($e->errorInfo[1] ?? null) !== 1062) {
                            throw $e;
                        }
                        $skipped++;
                    }
                }

                if ($n) {
                    $moved[$table] = $n;
                }
                if ($skipped) {
                    $left[$table] = $skipped;
                }
            }

            $fill = [];
            foreach ($staged['fills'] as $f) {
                if (blank($keep->{$f}) && filled($dup->{$f})) {
                    $fill[$f] = $dup->getRawOriginal($f);
                }
            }
            if ($fill) {
                $keep->update($fill);
            }

            $dup->update([
                'is_active'   => false,
                'archived_at' => now(),
                'merged_into' => $keep->id,
                'notes'       => trim(($dup->notes ? $dup->notes . "\n\n" : '') . 'Merged into #' . $keep->id . ' ' . $keep->name . ' on ' . now()->toDateString() . '.'),
            ]);
        });

        Activity::record('merged', 'Client', $keep->id, $keep->id, "Merged client #{$dup->id} {$dup->name} into #{$keep->id} {$keep->name}", ['moved' => $moved, 'left_on_duplicate' => $left]);

        return [
            'merged'            => true,
            'moved'             => $moved,
            'left_on_duplicate' => $left,
            'keep'              => $this->clientState($keep->fresh()),
            'duplicate'         => $this->clientSummary($dup) + ['archived' => true, 'merged_into' => $keep->id],
        ];
    }

    /** Tables with a client_id column, other than clients itself. */
    private function clientTables(): array
    {
        return DB::table('information_schema.columns')
            ->whereRaw('table_schema = DATABASE()')
            ->where('column_name', 'client_id')
            ->whereNotIn('table_name', ['clients', 'activity_logs'])
            ->selectRaw('table_name AS t')
            ->orderBy('t')
            ->pluck('t')->map(fn($t) => (string) $t)->all();
    }

    private function linkedCounts(int $clientId): array
    {
        $out = [];
        foreach ($this->clientTables() as $t) {
            $out[$t] = DB::table($t)->where('client_id', $clientId)->count();
        }

        return $out;
    }

    // ── services ─────────────────────────────────────────────────────────────

    private function listServices(array $args): array
    {
        $counts = ClientService::where('status', 'active')
            ->selectRaw('service_id, COUNT(*) AS n')->groupBy('service_id')->pluck('n', 'service_id');

        return [
            'services' => Service::when(empty($args['include_inactive']), fn($q) => $q->where('is_active', true))
                ->orderBy('display_name')->get()
                ->map(fn($s) => $this->serviceState($s) + ['active_clients' => (int) ($counts[$s->id] ?? 0)]),
        ];
    }

    private function createService(array $args): array
    {
        $display = $this->str($args, 'display_name') ?: $this->fail('display_name is required.');
        $slug = \Illuminate\Support\Str::snake(preg_replace('/[^A-Za-z0-9 ]+/', ' ', $display));

        if (Service::where('name', $slug)->orWhereRaw('LOWER(display_name) = ?', [mb_strtolower($display)])->exists()) {
            $this->fail("A service called '{$display}' already exists. Use list_services.");
        }

        $s = Service::create([
            'name'                  => $slug,
            'display_name'          => mb_substr($display, 0, 255),
            'description'           => $this->str($args, 'description'),
            'default_frequency'     => $this->oneOf($this->str($args, 'default_frequency'), self::FREQUENCIES, 'default_frequency'),
            'default_deadline_days' => isset($args['default_deadline_days']) ? (int) $args['default_deadline_days'] : null,
            'default_reminder_days' => 7,
            'is_active'             => true,
        ]);

        return ['created' => true, 'service' => $this->serviceState($s->fresh())];
    }

    private function updateService(array $args): array
    {
        $s = $this->service($this->str($args, 'service') ?? '');
        $changes = [];

        if (($v = $this->str($args, 'display_name')) !== null) {
            $changes['display_name'] = $v ?: $this->fail('display_name cannot be blank.');
        }
        if (($v = $this->str($args, 'description')) !== null) {
            $changes['description'] = $v ?: null;
        }
        if ($v = $this->oneOf($this->str($args, 'default_frequency'), self::FREQUENCIES, 'default_frequency')) {
            $changes['default_frequency'] = $v;
        }
        if (array_key_exists('default_deadline_days', $args)) {
            $changes['default_deadline_days'] = $args['default_deadline_days'] === null ? null : (int) $args['default_deadline_days'];
        }
        if (array_key_exists('is_active', $args)) {
            $changes['is_active'] = (bool) $args['is_active'];
        }
        if ($changes === []) {
            $this->fail('Nothing to change was given.');
        }

        $s->update($changes);

        return ['service' => $this->serviceState($s->fresh())];
    }

    private function setClientServices(array $args): array
    {
        $c = $this->client($args['client'] ?? '');
        $items = $args['services'] ?? [];

        if (!is_array($items) || $items === []) {
            $this->fail('services is required: a list of {service, action, …}.');
        }

        // Validate everything before writing anything.
        $plan = [];
        foreach ($items as $i => $item) {
            $service = $this->service((string) ($item['service'] ?? ''));
            $existing = ClientService::where('client_id', $c->id)->where('service_id', $service->id)->first();
            $action = $this->oneOf($item['action'] ?? null, ['add', 'update', 'remove'], 'action') ?? ($existing ? 'update' : 'add');

            if ($action === 'add' && $existing && $existing->status !== 'ended') {
                $action = 'update';
            }
            if (in_array($action, ['update', 'remove'], true) && !$existing) {
                $this->fail("{$c->name} does not have {$service->display_name}; use action add.");
            }

            $data = [];
            if (array_key_exists('start_date', $item)) {
                $data['start_date'] = $this->date($item['start_date'] ?? null, 'start date');
            }
            if ($f = $this->oneOf($item['frequency'] ?? null, self::FREQUENCIES, 'frequency')) {
                $data['frequency'] = $f;
            }
            if (array_key_exists('fee', $item)) {
                $data['fee'] = $this->money($item['fee'], 'fee');
            }
            if ($st = $this->oneOf($item['status'] ?? null, self::SERVICE_STATUSES, 'status')) {
                $data['status'] = $st;
            }
            if (array_key_exists('ended_on', $item)) {
                $data['ended_on'] = $this->date($item['ended_on'] ?? null, 'end date');
            }
            if (array_key_exists('notes', $item)) {
                $data['notes'] = trim((string) $item['notes']) ?: null;
            }

            if ($action === 'remove') {
                $data['status'] = 'ended';
                $data['ended_on'] ??= now()->toDateString();
            }
            if ($action === 'add') {
                $data += [
                    'status'     => 'active',
                    'start_date' => now()->toDateString(),
                    'frequency'  => $service->default_frequency,
                    'ended_on'   => null,
                ];
            }

            $plan[] = [$service, $existing, $action, $data];
        }

        $done = [];
        DB::transaction(function () use ($c, $plan, &$done) {
            foreach ($plan as [$service, $existing, $action, $data]) {
                if ($existing) {
                    $existing->update($data);
                } else {
                    ClientService::create(['client_id' => $c->id, 'service_id' => $service->id] + $data);
                }
                $done[] = ['service' => $service->display_name, 'action' => $action];
            }
        });

        return ['client' => $this->clientSummary($c), 'applied' => $done, 'services' => $this->servicesOf($c), 'active_fee_total' => $this->activeFee($c)];
    }

    // ── team ─────────────────────────────────────────────────────────────────

    private function listUsers(): array
    {
        return [
            'users' => User::with('roles:id,name')->orderBy('name')->get()->map(fn($u) => [
                'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'roles' => $u->roles->pluck('name'),
            ]),
        ];
    }

    private function workload(array $args): array
    {
        $users = ($u = $this->optionalUser($args['user'] ?? null)) ? collect([$u]) : User::orderBy('name')->get();
        $today = now()->toDateString();
        $week = now()->addDays(7)->toDateString();
        $fortnight = now()->addDays(14)->toDateString();

        return [
            'today' => $today,
            'team'  => $users->map(function ($u) use ($today, $week, $fortnight) {
                $open = Task::where('status', '!=', 'completed')->whereHas('assignedUsers', fn($w) => $w->where('users.id', $u->id));

                return [
                    'id'                  => $u->id,
                    'name'                => $u->name,
                    'open_tasks'          => (clone $open)->count(),
                    'overdue_tasks'       => (clone $open)->whereNotNull('due_date')->whereDate('due_date', '<', $today)->count(),
                    'tasks_due_7_days'    => (clone $open)->whereBetween('due_date', [$today, $week])->count(),
                    'open_processes'      => Process::where('assigned_to', $u->id)->where(fn($w) => $w->whereNull('stage')->orWhere('stage', '!=', 'completed'))->count(),
                    'hearings_14_days'    => Proceeding::where('assigned_to', $u->id)->whereIn('status', ['pending', 'adjourned'])->whereBetween('hearing_date', [$today, $fortnight])->count(),
                    'it_returns_open'     => ItReturnTracker::where('assigned_to', $u->id)->whereNotIn('status', ['filed', 'not_required'])->where('skipped', false)->count(),
                    'st_returns_open'     => StReturnTracker::where('assigned_to', $u->id)->whereNotIn('status', StReturnTracker::DONE)->count(),
                    'clients_responsible' => Client::where('assigned_to', $u->id)->where('is_active', true)->count(),
                ];
            })->values(),
        ];
    }

    private function whatsDue(array $args): array
    {
        $days = max(1, min(365, (int) ($args['days'] ?? 14)));
        $until = now()->addDays($days)->toDateString();
        $today = now()->toDateString();
        $client = $this->optionalClient($args['client'] ?? null);
        $user = $this->optionalUser($args['assignee'] ?? null);

        $row = fn(string $type, $id, $date, string $title, ?string $status, $c, ?string $who) => [
            'type' => $type, 'id' => $id, 'date' => $date->toDateString(), 'overdue' => $date->toDateString() < $today,
            'title' => $title, 'status' => $status, 'client' => $this->clientSummary($c), 'who' => $who,
        ];

        $tasks = Task::with(['client:id,name', 'assignedUsers:id,name'])
            ->where('status', '!=', 'completed')
            ->whereNotNull('due_date')->whereDate('due_date', '<=', $until)
            ->when($client, fn($q) => $q->where('client_id', $client->id))
            ->when($user, fn($q) => $q->whereHas('assignedUsers', fn($w) => $w->where('users.id', $user->id)))
            ->orderBy('due_date')->limit(300)->get()
            ->map(fn($t) => $row('task', $t->id, $t->due_date, $t->title, $t->status, $t->client, $t->assignedUsers->pluck('name')->implode(', ')));

        $processes = Process::with(['client:id,name', 'assignedTo:id,name'])
            ->where(fn($w) => $w->whereNull('stage')->orWhere('stage', '!=', 'completed'))
            ->whereNotNull('due_date')->whereDate('due_date', '<=', $until)
            ->when($client, fn($q) => $q->where('client_id', $client->id))
            ->when($user, fn($q) => $q->where('assigned_to', $user->id))
            ->orderBy('due_date')->limit(300)->get()
            ->map(fn($p) => $row('process', $p->id, $p->due_date, $p->title, $p->stage, $p->client, $p->assignedTo?->name));

        // Past hearings still pending/adjourned usually need the next date entered.
        $hearings = Proceeding::with(['client:id,name', 'assignedTo:id,name'])
            ->whereIn('status', ['pending', 'adjourned'])
            ->whereNotNull('hearing_date')->whereDate('hearing_date', '<=', $until)
            ->when($client, fn($q) => $q->where('client_id', $client->id))
            ->when($user, fn($q) => $q->where('assigned_to', $user->id))
            ->orderBy('hearing_date')->limit(300)->get()
            ->map(fn($p) => $row('hearing', $p->id, $p->hearing_date, $p->title, $p->status, $p->client, $p->assignedTo?->name));

        $stReturns = StReturnTracker::with(['client:id,name', 'assignee:id,name'])
            ->whereNotIn('status', StReturnTracker::DONE)
            ->whereNotNull('due_date')->whereDate('due_date', '<=', $until)
            ->when($client, fn($q) => $q->where('client_id', $client->id))
            ->when($user, fn($q) => $q->where('assigned_to', $user->id))
            ->orderBy('due_date')->limit(500)->get()
            ->map(fn($r) => $row('st_return', $r->id, $r->due_date, 'Sales tax return ' . $r->period->format('M Y'), $r->status, $r->client, $r->assignee?->name));

        $notices = \App\Models\FbrNotice::with('client:id,name')
            ->whereIn('status', ['new', 'reviewed'])
            ->whereNotNull('compliance_date')->whereDate('compliance_date', '<=', $until)
            ->when($client, fn($q) => $q->where('client_id', $client->id))
            ->orderBy('compliance_date')->limit(300)->get()
            ->map(fn($n) => $row('fbr_notice', $n->id, $n->compliance_date, "Notice {$n->notice_section} compliance", $n->status, $n->client, null));

        return [
            'today' => $today,
            'until' => $until,
            'items' => $tasks->concat($processes)->concat($hearings)->concat($stReturns)->concat($notices)->sortBy('date')->values(),
        ];
    }

    // ── shapes and helpers ───────────────────────────────────────────────────

    /** The client's full record — profile only, never credentials. */
    private function clientState(Client $c, bool $full = true): array
    {
        $out = [
            'id'             => $c->id,
            'name'           => $c->name,
            'type'           => $c->status,
            'active'         => (bool) ($c->is_active ?? true),
            'ntn'            => $c->ntn,
            'strn'           => $c->strn,
            'cnic'           => $c->cnic,
            'email'          => $c->email ?: null,
            'contact_no'     => $c->contact_no ?: null,
            'whatsapp'       => $c->whatsapp,
            'contact_person' => $c->contact_person,
            'city'           => $c->city,
            'rto'            => $c->rto,
            'assigned_to'    => $c->assigned_to ? User::whereKey($c->assigned_to)->value('name') : null,
        ];

        if (!$full) {
            return $out;
        }

        return $out + [
            'address'      => $c->address,
            'fee'          => $c->fee !== null ? (float) $c->fee : null,
            'client_since' => $c->client_since?->toDateString(),
            'archived_at'  => $c->archived_at?->toDateString(),
            'merged_into'  => $c->merged_into,
            'notes'        => $c->notes,
            'folder_link'  => $c->folder_link,
            'created_at'   => $c->created_at?->toDateString(),
        ];
    }

    private function profileChanges(array $args): array
    {
        $changes = [];

        foreach (self::PROFILE as $f => $max) {
            if (($v = $this->str($args, $f)) !== null) {
                if (mb_strlen($v) > $max) {
                    $this->fail("{$f} may be at most {$max} characters.");
                }
                $changes[$f] = $v === '' ? null : $v;
            }
        }
        if (array_key_exists('fee', $args)) {
            $changes['fee'] = $this->money($args['fee'], 'fee');
        }
        if (array_key_exists('client_since', $args)) {
            $changes['client_since'] = $this->date($this->str($args, 'client_since'), 'client since date');
        }
        if (array_key_exists('assigned_to', $args)) {
            $changes['assigned_to'] = $this->optionalUser($args['assigned_to'])?->id;
        }

        return $changes;
    }

    /** NTN and CNIC identify a taxpayer: two clients may not share one. */
    private function assertUniqueIds(array $data, ?int $exceptId = null): void
    {
        foreach (['ntn', 'cnic'] as $f) {
            $digits = preg_replace('/[^0-9A-Za-z]/', '', (string) ($data[$f] ?? ''));
            if (strlen($digits) < 5) {
                continue;
            }
            $other = Client::whereRaw("REPLACE(REPLACE({$f}, '-', ''), ' ', '') = ?", [$digits])
                ->when($exceptId, fn($q) => $q->where('id', '!=', $exceptId))->first();
            if ($other) {
                $this->fail(strtoupper($f) . " {$data[$f]} already belongs to client #{$other->id} {$other->name}. If they are the same, use preview_merge_clients.");
            }
        }
    }

    private function servicesOf(Client $c): array
    {
        return ClientService::with('service')->where('client_id', $c->id)->orderBy('status')->get()
            ->map(fn($cs) => [
                'service_id' => $cs->service_id,
                'service'    => $cs->service?->display_name ?? $cs->service?->name,
                'status'     => $cs->status ?? 'active',
                'frequency'  => $cs->frequency,
                'fee'        => $cs->fee !== null ? (float) $cs->fee : null,
                'start_date' => $cs->start_date?->toDateString(),
                'ended_on'   => $cs->ended_on?->toDateString(),
                'notes'      => $cs->notes,
            ])->values()->all();
    }

    private function activeFee(Client $c): float
    {
        return (float) ClientService::where('client_id', $c->id)->where('status', 'active')->sum('fee');
    }

    private function service(string $key): Service
    {
        $key = trim($key);

        $found = ctype_digit($key)
            ? Service::whereKey($key)->get()
            : Service::whereRaw('LOWER(display_name) = ? OR LOWER(name) = ?', [mb_strtolower($key), mb_strtolower($key)])->get();

        if ($found->count() === 1) {
            return $found->first();
        }

        $close = Service::where('display_name', 'like', "%{$key}%")->limit(6)->get();
        $this->fail("No service is named exactly '{$key}'." . ($close->isNotEmpty()
            ? ' Candidates: ' . $close->map(fn($s) => "{$s->id}: {$s->display_name}")->implode('; ') . '.'
            : ' Use list_services.'));
    }

    private function serviceState(Service $s): array
    {
        return [
            'id'                    => $s->id,
            'name'                  => $s->display_name ?: $s->name,
            'key'                   => $s->name,
            'description'           => $s->description,
            'default_frequency'     => $s->default_frequency,
            'default_deadline_days' => $s->default_deadline_days,
            'active'                => (bool) ($s->is_active ?? true),
        ];
    }
}
