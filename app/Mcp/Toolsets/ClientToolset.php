<?php

namespace App\Mcp\Toolsets;

use App\Mcp\Toolset;
use App\Models\Client;
use App\Models\ClientService;
use App\Models\FbrNotice;
use App\Models\FileNumber;
use App\Models\ItReturnTracker;
use App\Models\Proceeding;
use App\Models\Process;
use App\Models\Task;
use App\Models\User;
use App\Models\WhtCompany;

/**
 * Clients, the team, and deadlines.
 *
 * Portal credentials (FBR, KPRA, SECP passwords and PINs) are deliberately not
 * readable or writable here. They stay in the app and the Chrome extension.
 */
class ClientToolset extends Toolset
{
    private const STATUSES = ['Individual', 'AOP', 'Company'];

    public function tools(): array
    {
        $client = ['type' => 'string', 'description' => 'Client id or name.'];

        return [
            'find_clients' => [
                'description' => 'Search clients by name, email or phone. Returns ids, type (Individual/AOP/Company) and contact details — never portal passwords.',
                'properties'  => [
                    'search' => ['type' => 'string'],
                    'status' => ['type' => 'string', 'enum' => self::STATUSES],
                    'limit'  => ['type' => 'integer', 'description' => 'Default 50.'],
                ],
                'handler'     => fn($a) => $this->findClients($a),
            ],
            'get_client' => [
                'description' => 'Everything open for one client in one call: details, services, IT return status, open tasks, processes, proceedings, recent FBR notices, file numbers and linked WHT agents.',
                'properties'  => ['client' => $client],
                'required'    => ['client'],
                'handler'     => fn($a) => $this->getClient($a),
            ],
            'create_client' => [
                'description' => 'Add a client. status is the taxpayer type and is required. Check find_clients first so a client is not added twice. Portal credentials cannot be set here — the user adds those in the app.',
                'properties'  => [
                    'name'        => ['type' => 'string'],
                    'status'      => ['type' => 'string', 'enum' => self::STATUSES, 'description' => 'Taxpayer type. Ask if unknown.'],
                    'email'       => ['type' => 'string'],
                    'contact_no'  => ['type' => 'string'],
                    'notes'       => ['type' => 'string'],
                    'folder_link' => ['type' => 'string', 'description' => 'SharePoint/OneDrive folder URL.'],
                ],
                'required'    => ['name', 'status'],
                'handler'     => fn($a) => $this->createClient($a),
            ],
            'update_client' => [
                'description' => 'Change a client\'s name, type, email, phone, notes or folder link. Only the fields given change.',
                'properties'  => [
                    'client'      => $client,
                    'name'        => ['type' => 'string'],
                    'status'      => ['type' => 'string', 'enum' => self::STATUSES],
                    'email'       => ['type' => 'string'],
                    'contact_no'  => ['type' => 'string'],
                    'notes'       => ['type' => 'string', 'description' => 'Replaces the notes. To add, read get_client first and send the combined text.'],
                    'folder_link' => ['type' => 'string'],
                ],
                'required'    => ['client'],
                'handler'     => fn($a) => $this->updateClient($a),
            ],
            'list_users' => [
                'description' => 'The team: ids, names, emails and roles. Use to assign tasks, processes and proceedings.',
                'handler'     => fn() => $this->listUsers(),
            ],
            'whats_due' => [
                'description' => 'Everything with a date coming up in the next N days, plus anything overdue: open tasks by due date, open processes by due date, and proceedings by hearing date. Optionally for one client or one team member.',
                'properties'  => [
                    'days'     => ['type' => 'integer', 'description' => 'Look-ahead in days. Default 14.'],
                    'client'   => $client,
                    'assignee' => ['type' => 'string', 'description' => 'Team member id, email or name.'],
                ],
                'handler'     => fn($a) => $this->whatsDue($a),
            ],
        ];
    }

    private function findClients(array $args): array
    {
        $q = Client::query();

        if ($s = $this->str($args, 'search')) {
            $q->where(fn($w) => $w->where('name', 'like', "%{$s}%")
                ->orWhere('email', 'like', "%{$s}%")
                ->orWhere('contact_no', 'like', "%{$s}%"));
        }

        if ($st = $this->oneOf($this->str($args, 'status'), self::STATUSES, 'status')) {
            $q->where('status', $st);
        }

        $total = (clone $q)->count();

        return [
            'matching' => $total,
            'clients'  => $q->orderBy('name')->limit($this->limit($args))->get(self::CLIENT_FIELDS)->toArray(),
        ];
    }

    private function getClient(array $args): array
    {
        $c = $this->client($args['client'] ?? '');

        $tracker = ItReturnTracker::with('assignee:id,name')->where('client_id', $c->id)->first();

        return [
            'client'   => $c->only(self::CLIENT_FIELDS),
            'services' => ClientService::with('service:id,name,display_name')->where('client_id', $c->id)->get()
                ->map(fn($s) => $s->service?->display_name ?? $s->service?->name)->filter()->values(),
            'it_return' => $tracker ? [
                'status'   => $tracker->status,
                'label'    => ItReturnTracker::STATUSES[$tracker->status] ?? $tracker->status,
                'assignee' => $tracker->assignee?->name,
                'remarks'  => $tracker->remarks,
                'skipped'  => (bool) $tracker->skipped,
            ] : null,
            'open_tasks' => Task::where('client_id', $c->id)->where('status', '!=', 'completed')
                ->with('assignedUsers:id,name')->orderBy('due_date')->limit(30)->get()
                ->map(fn($t) => [
                    'id' => $t->id, 'title' => $t->title, 'status' => $t->status,
                    'due_date' => $t->due_date?->toDateString(),
                    'assigned' => $t->assignedUsers->pluck('name'),
                ]),
            'processes' => Process::where('client_id', $c->id)->with('assignedTo:id,name')->latest()->limit(20)->get()
                ->map(fn($p) => [
                    'id' => $p->id, 'title' => $p->title, 'template' => $p->template, 'stage' => $p->stage,
                    'due_date' => $p->due_date?->toDateString(), 'assigned_to' => $p->assignedTo?->name,
                ]),
            'proceedings' => Proceeding::where('client_id', $c->id)->latest()->limit(20)->get()
                ->map(fn($p) => [
                    'id' => $p->id, 'title' => $p->title, 'stage' => $p->stage, 'status' => $p->status,
                    'section' => $p->section, 'tax_year' => $p->tax_year,
                    'hearing_date' => $p->hearing_date?->toDateString(),
                ]),
            'fbr_notices' => FbrNotice::where('client_id', $c->id)->latest('notice_date')->limit(15)->get()
                ->map(fn($n) => [
                    'id' => $n->id, 'section' => $n->notice_section, 'tax_year' => $n->tax_year,
                    'notice_date' => $n->notice_date?->toDateString(), 'status' => $n->status, 'subject' => $n->subject,
                ]),
            'file_numbers' => FileNumber::where('client_id', $c->id)->orderBy('file_no')->get(['file_no', 'description']),
            'wht_agents'   => WhtCompany::where('client_id', $c->id)->get(['id', 'name']),
        ];
    }

    private function createClient(array $args): array
    {
        $name = $this->str($args, 'name') ?: $this->fail('name is required.');
        $status = $this->oneOf($this->str($args, 'status'), self::STATUSES, 'status')
            ?? $this->fail('status (Individual, AOP or Company) is required. Ask the user.');

        if ($dup = Client::where('name', $name)->first()) {
            $this->fail("A client named '{$dup->name}' already exists (id {$dup->id}).");
        }

        $c = Client::create([
            'name'        => $name,
            'status'      => $status,
            // NOT NULL in the database though optional on the form.
            'email'       => $this->str($args, 'email') ?? '',
            'contact_no'  => $this->str($args, 'contact_no') ?? '',
            'notes'       => $this->str($args, 'notes'),
            'folder_link' => $this->str($args, 'folder_link'),
        ]);

        return ['created' => true, 'client' => $c->only(self::CLIENT_FIELDS)];
    }

    private function updateClient(array $args): array
    {
        $c = $this->client($args['client'] ?? '');
        $changes = [];

        foreach (['name', 'email', 'contact_no', 'notes', 'folder_link'] as $f) {
            if (($v = $this->str($args, $f)) !== null) {
                $changes[$f] = $v;
            }
        }

        if ($st = $this->oneOf($this->str($args, 'status'), self::STATUSES, 'status')) {
            $changes['status'] = $st;
        }

        if (($changes['name'] ?? null) === '') {
            $this->fail('name cannot be blank.');
        }

        if ($changes === []) {
            $this->fail('Nothing to change was given.');
        }

        $before = $c->only(array_keys($changes));
        $c->update($changes);

        return ['client' => $c->only(self::CLIENT_FIELDS), 'before' => $before];
    }

    private function listUsers(): array
    {
        return [
            'users' => User::with('roles:id,name')->orderBy('name')->get()->map(fn($u) => [
                'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'roles' => $u->roles->pluck('name'),
            ]),
        ];
    }

    private function whatsDue(array $args): array
    {
        $days = max(1, min(365, (int) ($args['days'] ?? 14)));
        $until = now()->addDays($days)->toDateString();
        $today = now()->toDateString();
        $client = $this->optionalClient($args['client'] ?? null);
        $user = $this->optionalUser($args['assignee'] ?? null);

        $tasks = Task::with(['client:id,name', 'assignedUsers:id,name'])
            ->where('status', '!=', 'completed')
            ->whereNotNull('due_date')->whereDate('due_date', '<=', $until)
            ->when($client, fn($q) => $q->where('client_id', $client->id))
            ->when($user, fn($q) => $q->whereHas('assignedUsers', fn($w) => $w->where('users.id', $user->id)))
            ->orderBy('due_date')->limit(200)->get()
            ->map(fn($t) => [
                'type' => 'task', 'id' => $t->id, 'date' => $t->due_date->toDateString(),
                'overdue' => $t->due_date->toDateString() < $today, 'title' => $t->title,
                'status' => $t->status, 'client' => $this->clientSummary($t->client),
                'who' => $t->assignedUsers->pluck('name')->implode(', '),
            ]);

        $processes = Process::with(['client:id,name', 'assignedTo:id,name'])
            ->where(fn($w) => $w->whereNull('stage')->orWhere('stage', '!=', 'completed'))
            ->whereNotNull('due_date')->whereDate('due_date', '<=', $until)
            ->when($client, fn($q) => $q->where('client_id', $client->id))
            ->when($user, fn($q) => $q->where('assigned_to', $user->id))
            ->orderBy('due_date')->limit(200)->get()
            ->map(fn($p) => [
                'type' => 'process', 'id' => $p->id, 'date' => $p->due_date->toDateString(),
                'overdue' => $p->due_date->toDateString() < $today, 'title' => $p->title,
                'status' => $p->stage, 'client' => $this->clientSummary($p->client), 'who' => $p->assignedTo?->name,
            ]);

        // Past hearings still marked pending/adjourned usually need a new date entered.
        $hearings = Proceeding::with(['client:id,name', 'assignedTo:id,name'])
            ->whereIn('status', ['pending', 'adjourned'])
            ->whereNotNull('hearing_date')->whereDate('hearing_date', '<=', $until)
            ->when($client, fn($q) => $q->where('client_id', $client->id))
            ->when($user, fn($q) => $q->where('assigned_to', $user->id))
            ->orderBy('hearing_date')->limit(200)->get()
            ->map(fn($p) => [
                'type' => 'hearing', 'id' => $p->id, 'date' => $p->hearing_date->toDateString(),
                'overdue' => $p->hearing_date->toDateString() < $today, 'title' => $p->title,
                'status' => $p->status, 'client' => $this->clientSummary($p->client), 'who' => $p->assignedTo?->name,
            ]);

        return [
            'today' => $today,
            'until' => $until,
            'items' => $tasks->concat($processes)->concat($hearings)->sortBy('date')->values(),
        ];
    }
}
