<?php

namespace App\Mcp\Toolsets;

use App\Mcp\Toolset;
use App\Models\Comment;
use App\Models\FbrNotice;
use App\Models\Notification;
use App\Models\Proceeding;
use App\Models\Process;
use App\Models\Task;
use Illuminate\Support\Facades\DB;

/**
 * Tasks, processes (appeal/stay case files), proceedings (hearings) and the
 * comments on them.
 *
 * Assigning a process or proceeding to someone also gives them a task and a
 * notification, exactly as the screens do, so work handed out through Claude
 * shows up in the same places.
 *
 * Processes are not created here: a new one starts from a document template
 * with its own form, and that belongs in the app.
 */
class WorkToolset extends Toolset
{
    private const TASK_STATUSES = ['pending', 'in_progress', 'completed', 'overdue'];
    private const PRIORITIES = ['low' => 0, 'medium' => 1, 'high' => 2];
    private const PROCESS_STAGES = ['intake', 'in_progress', 'review', 'completed'];
    private const PROC_STAGES = ['department', 'commissioner_appeals', 'tribunal'];
    private const PROC_STATUSES = ['pending', 'adjourned', 'decided', 'appealed'];

    public function tools(): array
    {
        $client = ['type' => 'string', 'description' => 'Client id or name.'];
        $user = ['type' => 'string', 'description' => 'Team member id, email or name (see list_users).'];
        $date = ['type' => 'string', 'description' => 'YYYY-MM-DD or d/m/Y. Empty string clears it.'];

        return [
            // ── tasks ──
            'list_tasks' => [
                'description' => 'List tasks, filtered by status, client, assignee or due date. Open tasks (not completed) by default.',
                'properties'  => [
                    'status'     => ['type' => 'string', 'enum' => array_merge(self::TASK_STATUSES, ['open', 'all']), 'description' => 'Default open.'],
                    'client'     => $client,
                    'assignee'   => $user,
                    'due_before' => ['type' => 'string', 'description' => 'Only tasks due on or before this date.'],
                    'search'     => ['type' => 'string', 'description' => 'Part of the title.'],
                    'limit'      => ['type' => 'integer'],
                ],
                'handler'     => fn($a) => $this->listTasks($a),
            ],
            'get_task' => [
                'description' => 'One task with its description, assignees and comments.',
                'properties'  => ['id' => ['type' => 'integer']],
                'required'    => ['id'],
                'handler'     => fn($a) => $this->getTask($a),
            ],
            'create_task' => [
                'description' => 'Create a task, optionally for a client and assigned to team members.',
                'properties'  => [
                    'title'       => ['type' => 'string'],
                    'description' => ['type' => 'string'],
                    'client'      => $client,
                    'due_date'    => $date,
                    'priority'    => ['type' => 'string', 'enum' => array_keys(self::PRIORITIES), 'description' => 'Default medium.'],
                    'assignees'   => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Team members (id, email or name).'],
                ],
                'required'    => ['title'],
                'handler'     => fn($a) => $this->createTask($a),
            ],
            'update_task' => [
                'description' => 'Change a task: status, title, description, due date, priority, client or assignees (assignees replaces the list). Only the fields given change.',
                'properties'  => [
                    'id'          => ['type' => 'integer'],
                    'status'      => ['type' => 'string', 'enum' => self::TASK_STATUSES],
                    'title'       => ['type' => 'string'],
                    'description' => ['type' => 'string'],
                    'due_date'    => $date,
                    'priority'    => ['type' => 'string', 'enum' => array_keys(self::PRIORITIES)],
                    'client'      => $client,
                    'assignees'   => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
                'required'    => ['id'],
                'handler'     => fn($a) => $this->updateTask($a),
            ],
            'add_comment' => [
                'description' => 'Add a comment to a task, process or proceeding.',
                'properties'  => [
                    'on'   => ['type' => 'string', 'enum' => ['task', 'process', 'proceeding']],
                    'id'   => ['type' => 'integer'],
                    'body' => ['type' => 'string', 'description' => 'At most 2000 characters.'],
                ],
                'required'    => ['on', 'id', 'body'],
                'handler'     => fn($a) => $this->addComment($a),
            ],

            // ── processes ──
            'list_processes' => [
                'description' => 'List processes (appeal, stay and other case files built from document templates), filtered by client, stage, template or assignee.',
                'properties'  => [
                    'client'   => $client,
                    'stage'    => ['type' => 'string', 'enum' => self::PROCESS_STAGES],
                    'open'     => ['type' => 'boolean', 'description' => 'Only those not completed.'],
                    'template' => ['type' => 'string', 'description' => 'Template key, e.g. st-tribunal-stay.'],
                    'assignee' => $user,
                    'search'   => ['type' => 'string'],
                    'limit'    => ['type' => 'integer'],
                ],
                'handler'     => fn($a) => $this->listProcesses($a),
            ],
            'get_process' => [
                'description' => 'One process with its form data (order numbers, dates, demand, grounds…) and comments.',
                'properties'  => ['id' => ['type' => 'integer']],
                'required'    => ['id'],
                'handler'     => fn($a) => $this->getProcess($a),
            ],
            'update_process' => [
                'description' => 'Change a process\'s stage, dates, notes, description or assignee. Reassigning gives the new person a task and a notification. Document form fields are edited in the app.',
                'properties'  => [
                    'id'             => ['type' => 'integer'],
                    'stage'          => ['type' => 'string', 'enum' => self::PROCESS_STAGES],
                    'title'          => ['type' => 'string'],
                    'description'    => ['type' => 'string'],
                    'notes'          => ['type' => 'string'],
                    'start_date'     => $date,
                    'due_date'       => $date,
                    'completed_date' => $date,
                    'assigned_to'    => $user,
                ],
                'required'    => ['id'],
                'handler'     => fn($a) => $this->updateProcess($a),
            ],

            // ── proceedings ──
            'list_proceedings' => [
                'description' => 'List proceedings (department, Commissioner Appeals, Tribunal) with hearing dates. Filter by client, stage, status or a hearing-date window — e.g. hearings this week.',
                'properties'  => [
                    'client'       => $client,
                    'stage'        => ['type' => 'string', 'enum' => self::PROC_STAGES],
                    'status'       => ['type' => 'string', 'enum' => self::PROC_STATUSES],
                    'hearing_from' => ['type' => 'string'],
                    'hearing_to'   => ['type' => 'string'],
                    'search'       => ['type' => 'string', 'description' => 'Title, case number or section.'],
                    'limit'        => ['type' => 'integer'],
                ],
                'handler'     => fn($a) => $this->listProceedings($a),
            ],
            'get_proceeding' => [
                'description' => 'One proceeding with notes, outcome and comments.',
                'properties'  => ['id' => ['type' => 'integer']],
                'required'    => ['id'],
                'handler'     => fn($a) => $this->getProceeding($a),
            ],
            'create_proceeding' => [
                'description' => 'Record a new proceeding for a client. If assigned, the assignee gets a task due on the hearing date. Pass fbr_notice_id when it arises from a notice; that notice is marked resolved.',
                'properties'  => $this->proceedingFields($client, $user, $date) + [
                    'fbr_notice_id' => ['type' => 'integer'],
                ],
                'required'    => ['client', 'title', 'stage'],
                'handler'     => fn($a) => $this->createProceeding($a),
            ],
            'update_proceeding' => [
                'description' => 'Change a proceeding: next hearing date, status, outcome, order date, notes, stage, assignee. Only the fields given change.',
                'properties'  => ['id' => ['type' => 'integer']] + $this->proceedingFields($client, $user, $date) + [
                    'order_date' => $date,
                    'outcome'    => ['type' => 'string'],
                ],
                'required'    => ['id'],
                'handler'     => fn($a) => $this->updateProceeding($a),
            ],
        ];
    }

    private function proceedingFields(array $client, array $user, array $date): array
    {
        return [
            'client'       => $client,
            'title'        => ['type' => 'string'],
            'stage'        => ['type' => 'string', 'enum' => self::PROC_STAGES],
            'status'       => ['type' => 'string', 'enum' => self::PROC_STATUSES, 'description' => 'Default pending.'],
            'case_number'  => ['type' => 'string'],
            'tax_year'     => ['type' => 'string'],
            'section'      => ['type' => 'string'],
            'hearing_date' => $date,
            'description'  => ['type' => 'string'],
            'notes'        => ['type' => 'string'],
            'assigned_to'  => $user,
        ];
    }

    // ── tasks ────────────────────────────────────────────────────────────────

    private function listTasks(array $args): array
    {
        $q = Task::with(['client:id,name', 'assignedUsers:id,name']);
        $status = $this->str($args, 'status') ?: 'open';

        if ($status === 'open') {
            $q->where('status', '!=', 'completed');
        } elseif ($status !== 'all') {
            $q->where('status', $this->oneOf($status, self::TASK_STATUSES, 'status'));
        }

        if ($c = $this->optionalClient($args['client'] ?? null)) {
            $q->where('client_id', $c->id);
        }

        if ($u = $this->optionalUser($args['assignee'] ?? null)) {
            $q->whereHas('assignedUsers', fn($w) => $w->where('users.id', $u->id));
        }

        if ($d = $this->date($this->str($args, 'due_before'))) {
            $q->whereNotNull('due_date')->whereDate('due_date', '<=', $d);
        }

        if ($s = $this->str($args, 'search')) {
            $q->where('title', 'like', "%{$s}%");
        }

        $total = (clone $q)->count();

        return [
            'matching' => $total,
            'tasks'    => $q->orderByRaw('due_date IS NULL')->orderBy('due_date')->orderByDesc('priority')
                ->limit($this->limit($args))->get()->map(fn($t) => $this->taskRow($t)),
        ];
    }

    private function getTask(array $args): array
    {
        $t = Task::with(['client:id,name', 'assignedUsers:id,name', 'createdBy:id,name', 'comments.user:id,name'])
            ->find((int) ($args['id'] ?? 0)) ?? $this->fail('No task with that id.');

        return $this->taskRow($t) + [
            'description' => $t->description,
            'created_by'  => $t->createdBy?->name,
            'created_at'  => $t->created_at?->toDateTimeString(),
            'comments'    => $this->comments($t->comments),
        ];
    }

    private function createTask(array $args): array
    {
        $title = $this->str($args, 'title') ?: $this->fail('title is required.');
        $assignees = $this->users($args['assignees'] ?? []);

        $task = DB::transaction(function () use ($args, $title, $assignees) {
            $task = Task::create([
                'title'       => mb_substr($title, 0, 255),
                'description' => $this->str($args, 'description'),
                'client_id'   => $this->optionalClient($args['client'] ?? null)?->id,
                'status'      => 'pending',
                'due_date'    => $this->date($this->str($args, 'due_date'), 'due date'),
                'priority'    => $this->priority($this->str($args, 'priority')) ?? 1,
                'created_by'  => $this->actor()->id,
            ]);

            if ($assignees) {
                $task->assignedUsers()->attach($assignees);
            }

            return $task;
        });

        return ['created' => true, 'task' => $this->taskRow($task->load('client:id,name', 'assignedUsers:id,name'))];
    }

    private function updateTask(array $args): array
    {
        $t = Task::find((int) ($args['id'] ?? 0)) ?? $this->fail('No task with that id.');
        $changes = [];

        if ($v = $this->oneOf($this->str($args, 'status'), self::TASK_STATUSES, 'status')) {
            $changes['status'] = $v;
        }
        foreach (['title', 'description'] as $f) {
            if (($v = $this->str($args, $f)) !== null) {
                $changes[$f] = $v;
            }
        }
        if (array_key_exists('due_date', $args)) {
            $changes['due_date'] = $this->date($this->str($args, 'due_date'), 'due date');
        }
        if (($p = $this->priority($this->str($args, 'priority'))) !== null) {
            $changes['priority'] = $p;
        }
        if (array_key_exists('client', $args)) {
            $changes['client_id'] = $this->optionalClient($args['client'])?->id;
        }
        if (($changes['title'] ?? null) === '') {
            $this->fail('title cannot be blank.');
        }

        $assignees = array_key_exists('assignees', $args) ? $this->users($args['assignees'] ?? []) : null;

        if ($changes === [] && $assignees === null) {
            $this->fail('Nothing to change was given.');
        }

        DB::transaction(function () use ($t, $changes, $assignees) {
            if ($changes) {
                $t->update($changes);
            }
            if ($assignees !== null) {
                $t->assignedUsers()->sync($assignees);
            }
        });

        return ['task' => $this->taskRow($t->fresh(['client:id,name', 'assignedUsers:id,name']))];
    }

    private function addComment(array $args): array
    {
        $map = ['task' => Task::class, 'process' => Process::class, 'proceeding' => Proceeding::class];
        $on = $this->oneOf($this->str($args, 'on'), array_keys($map), 'on') ?? $this->fail('on is required.');
        $model = $map[$on]::find((int) ($args['id'] ?? 0)) ?? $this->fail("No {$on} with that id.");
        $body = $this->str($args, 'body') ?: $this->fail('body is required.');

        if (mb_strlen($body) > 2000) {
            $this->fail('A comment may be at most 2000 characters.');
        }

        $c = Comment::create([
            'user_id'          => $this->actor()->id,
            'commentable_type' => $map[$on],
            'commentable_id'   => $model->id,
            'body'             => $body,
        ]);

        return ['created' => true, 'comment_id' => $c->id, 'on' => $on, 'id' => $model->id, 'as' => $this->actor()->name];
    }

    // ── processes ────────────────────────────────────────────────────────────

    private function listProcesses(array $args): array
    {
        $q = Process::with(['client:id,name', 'assignedTo:id,name', 'service:id,display_name']);

        if ($c = $this->optionalClient($args['client'] ?? null)) {
            $q->where('client_id', $c->id);
        }
        if ($s = $this->oneOf($this->str($args, 'stage'), self::PROCESS_STAGES, 'stage')) {
            $q->where('stage', $s);
        } elseif (!empty($args['open'])) {
            $q->where(fn($w) => $w->whereNull('stage')->orWhere('stage', '!=', 'completed'));
        }
        if ($t = $this->str($args, 'template')) {
            $q->where('template', $t);
        }
        if ($u = $this->optionalUser($args['assignee'] ?? null)) {
            $q->where('assigned_to', $u->id);
        }
        if ($s = $this->str($args, 'search')) {
            $q->where('title', 'like', "%{$s}%");
        }

        $total = (clone $q)->count();

        return [
            'matching'  => $total,
            'processes' => $q->latest()->limit($this->limit($args))->get()->map(fn($p) => $this->processRow($p)),
        ];
    }

    private function getProcess(array $args): array
    {
        $p = Process::with(['client:id,name', 'assignedTo:id,name', 'service:id,display_name', 'comments.user:id,name'])
            ->find((int) ($args['id'] ?? 0)) ?? $this->fail('No process with that id.');

        return $this->processRow($p) + [
            'description'    => $p->description,
            'notes'          => $p->notes,
            'start_date'     => $p->start_date?->toDateString(),
            'completed_date' => $p->completed_date?->toDateString(),
            'form'           => $p->metadata ?? [],
            'comments'       => $this->comments($p->comments),
            'url'            => route('processes.show', $p),
        ];
    }

    private function updateProcess(array $args): array
    {
        $p = Process::find((int) ($args['id'] ?? 0)) ?? $this->fail('No process with that id.');
        $changes = [];

        if ($v = $this->oneOf($this->str($args, 'stage'), self::PROCESS_STAGES, 'stage')) {
            $changes['stage'] = $v;
        }
        foreach (['title', 'description', 'notes'] as $f) {
            if (($v = $this->str($args, $f)) !== null) {
                $changes[$f] = $v;
            }
        }
        foreach (['start_date', 'due_date', 'completed_date'] as $f) {
            if (array_key_exists($f, $args)) {
                $changes[$f] = $this->date($this->str($args, $f), str_replace('_', ' ', $f));
            }
        }
        if (array_key_exists('assigned_to', $args)) {
            $changes['assigned_to'] = $this->optionalUser($args['assigned_to'])?->id;
        }
        if (($changes['title'] ?? null) === '') {
            $this->fail('title cannot be blank.');
        }
        if ($changes === []) {
            $this->fail('Nothing to change was given.');
        }

        $old = $p->assigned_to;
        $p->update($changes);

        $handedOver = $p->assigned_to && $p->assigned_to != $old;
        if ($handedOver) {
            $p->load('client', 'service');
            $service = $p->service?->display_name ?? 'Process';
            $this->assignmentTask(
                $p->assigned_to, $p->client_id, "[Process] {$p->title}",
                "Process assigned to you.\nService: {$service}\nClient: {$p->client?->name}\nStage: " . ucfirst(str_replace('_', ' ', (string) $p->stage)),
                $p->due_date?->toDateString(), 'New Process Assigned', "{$p->title} - {$service}", 'medium'
            );
        }

        return ['process' => $this->processRow($p->fresh(['client:id,name', 'assignedTo:id,name', 'service:id,display_name'])), 'task_created_for_assignee' => $handedOver];
    }

    // ── proceedings ──────────────────────────────────────────────────────────

    private function listProceedings(array $args): array
    {
        $q = Proceeding::with(['client:id,name', 'assignedTo:id,name']);

        if ($c = $this->optionalClient($args['client'] ?? null)) {
            $q->where('client_id', $c->id);
        }
        if ($s = $this->oneOf($this->str($args, 'stage'), self::PROC_STAGES, 'stage')) {
            $q->where('stage', $s);
        }
        if ($s = $this->oneOf($this->str($args, 'status'), self::PROC_STATUSES, 'status')) {
            $q->where('status', $s);
        }
        if ($d = $this->date($this->str($args, 'hearing_from'))) {
            $q->whereDate('hearing_date', '>=', $d);
        }
        if ($d = $this->date($this->str($args, 'hearing_to'))) {
            $q->whereDate('hearing_date', '<=', $d);
        }
        if ($s = $this->str($args, 'search')) {
            $q->where(fn($w) => $w->where('title', 'like', "%{$s}%")
                ->orWhere('case_number', 'like', "%{$s}%")
                ->orWhere('section', 'like', "%{$s}%"));
        }

        $total = (clone $q)->count();

        return [
            'matching'    => $total,
            'proceedings' => $q->orderByRaw('hearing_date IS NULL')->orderBy('hearing_date')
                ->limit($this->limit($args))->get()->map(fn($p) => $this->proceedingRow($p)),
        ];
    }

    private function getProceeding(array $args): array
    {
        $p = Proceeding::with(['client:id,name', 'assignedTo:id,name', 'comments.user:id,name'])
            ->find((int) ($args['id'] ?? 0)) ?? $this->fail('No proceeding with that id.');

        return $this->proceedingRow($p) + [
            'description' => $p->description,
            'notes'       => $p->notes,
            'outcome'     => $p->outcome,
            'order_date'  => $p->order_date?->toDateString(),
            'comments'    => $this->comments($p->comments),
        ];
    }

    private function createProceeding(array $args): array
    {
        $client = $this->client($args['client'] ?? '');
        $title = $this->str($args, 'title') ?: $this->fail('title is required.');
        $stage = $this->oneOf($this->str($args, 'stage'), self::PROC_STAGES, 'stage') ?? $this->fail('stage is required.');

        $notice = null;
        if (!empty($args['fbr_notice_id'])) {
            $notice = FbrNotice::find((int) $args['fbr_notice_id']) ?? $this->fail('No FBR notice with that id.');
        }

        $p = DB::transaction(function () use ($args, $client, $title, $stage, $notice) {
            $p = Proceeding::create([
                'client_id'    => $client->id,
                'title'        => mb_substr($title, 0, 255),
                'stage'        => $stage,
                'status'       => $this->oneOf($this->str($args, 'status'), self::PROC_STATUSES, 'status') ?? 'pending',
                'case_number'  => $this->str($args, 'case_number'),
                'tax_year'     => $this->str($args, 'tax_year'),
                'section'      => $this->str($args, 'section'),
                'hearing_date' => $this->date($this->str($args, 'hearing_date'), 'hearing date'),
                'description'  => $this->str($args, 'description'),
                'notes'        => $this->str($args, 'notes'),
                'assigned_to'  => $this->optionalUser($args['assigned_to'] ?? null)?->id,
            ]);

            $this->proceedingAssigned($p);
            $notice?->update(['status' => 'resolved']);

            return $p;
        });

        return [
            'created'             => true,
            'proceeding'          => $this->proceedingRow($p->load('client:id,name', 'assignedTo:id,name')),
            'notice_resolved'     => $notice?->id,
        ];
    }

    private function updateProceeding(array $args): array
    {
        $p = Proceeding::find((int) ($args['id'] ?? 0)) ?? $this->fail('No proceeding with that id.');
        $changes = [];

        if ($v = $this->oneOf($this->str($args, 'stage'), self::PROC_STAGES, 'stage')) {
            $changes['stage'] = $v;
        }
        if ($v = $this->oneOf($this->str($args, 'status'), self::PROC_STATUSES, 'status')) {
            $changes['status'] = $v;
        }
        foreach (['title', 'case_number', 'tax_year', 'section', 'description', 'notes', 'outcome'] as $f) {
            if (($v = $this->str($args, $f)) !== null) {
                $changes[$f] = $v === '' && $f !== 'title' ? null : $v;
            }
        }
        foreach (['hearing_date', 'order_date'] as $f) {
            if (array_key_exists($f, $args)) {
                $changes[$f] = $this->date($this->str($args, $f), str_replace('_', ' ', $f));
            }
        }
        if (array_key_exists('client', $args)) {
            $changes['client_id'] = $this->client($args['client'])->id;
        }
        if (array_key_exists('assigned_to', $args)) {
            $changes['assigned_to'] = $this->optionalUser($args['assigned_to'])?->id;
        }
        if (($changes['title'] ?? null) === '') {
            $this->fail('title cannot be blank.');
        }
        if ($changes === []) {
            $this->fail('Nothing to change was given.');
        }

        $old = $p->assigned_to;
        $p->update($changes);

        $handedOver = $p->assigned_to && $p->assigned_to != $old;
        if ($handedOver) {
            $this->proceedingAssigned($p);
        }

        return ['proceeding' => $this->proceedingRow($p->fresh(['client:id,name', 'assignedTo:id,name'])), 'task_created_for_assignee' => $handedOver];
    }

    private function proceedingAssigned(Proceeding $p): void
    {
        if (!$p->assigned_to) {
            return;
        }

        $p->loadMissing('client');
        $stage = str_replace('_', ' ', ucfirst((string) $p->stage));

        $this->assignmentTask(
            $p->assigned_to, $p->client_id, "[Proceeding] {$p->title}",
            "Proceeding assigned to you.\nStage: {$stage}\nClient: {$p->client?->name}\nSection: {$p->section}\nTax Year: {$p->tax_year}",
            $p->hearing_date?->toDateString(), 'New Proceeding Assigned', "{$p->title} - {$stage} stage", 'high'
        );
    }

    /** The task + notification the screens create when work is handed to someone. */
    private function assignmentTask(int $userId, ?int $clientId, string $title, string $description, ?string $due, string $noteTitle, string $noteMessage, string $notePriority): void
    {
        $task = Task::create([
            'title'       => mb_substr($title, 0, 255),
            'description' => $description,
            'client_id'   => $clientId,
            'created_by'  => $this->actor()->id,
            'status'      => 'pending',
            'due_date'    => $due,
            'priority'    => 1,
        ]);

        $task->assignedUsers()->attach($userId);

        Notification::create([
            'user_id'         => $userId,
            'client_id'       => $clientId,
            'title'           => $noteTitle,
            'message'         => $noteMessage,
            'type'            => 'task',
            'priority'        => $notePriority,
            'related_task_id' => $task->id,
        ]);
    }

    // ── shapes ───────────────────────────────────────────────────────────────

    private function taskRow(Task $t): array
    {
        return [
            'id'       => $t->id,
            'title'    => $t->title,
            'status'   => $t->status,
            'priority' => array_search((int) $t->priority, self::PRIORITIES, true) ?: (string) $t->priority,
            'due_date' => $t->due_date?->toDateString(),
            'client'   => $this->clientSummary($t->client),
            'assigned' => $t->assignedUsers->pluck('name'),
        ];
    }

    private function processRow(Process $p): array
    {
        return [
            'id'          => $p->id,
            'title'       => $p->title,
            'client'      => $this->clientSummary($p->client),
            'service'     => $p->service?->display_name,
            'template'    => $p->template,
            'stage'       => $p->stage,
            'due_date'    => $p->due_date?->toDateString(),
            'assigned_to' => $p->assignedTo?->name,
        ];
    }

    private function proceedingRow(Proceeding $p): array
    {
        return [
            'id'           => $p->id,
            'title'        => $p->title,
            'client'       => $this->clientSummary($p->client),
            'stage'        => $p->stage,
            'status'       => $p->status,
            'case_number'  => $p->case_number,
            'tax_year'     => $p->tax_year,
            'section'      => $p->section,
            'hearing_date' => $p->hearing_date?->toDateString(),
            'assigned_to'  => $p->assignedTo?->name,
        ];
    }

    private function comments($comments): array
    {
        return $comments->map(fn($c) => [
            'by' => $c->user?->name, 'at' => $c->created_at?->toDateTimeString(), 'body' => $c->body,
        ])->values()->all();
    }

    private function priority(?string $v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }

        return self::PRIORITIES[$this->oneOf($v, array_keys(self::PRIORITIES), 'priority')];
    }

    /** @return int[] */
    private function users(mixed $list): array
    {
        return collect((array) $list)->filter(fn($v) => trim((string) $v) !== '')
            ->map(fn($v) => $this->user($v)->id)->unique()->values()->all();
    }
}
