<?php

namespace App\Mcp\Toolsets;

use App\Mcp\Toolset;
use App\Models\ClientFile;
use App\Models\Comment;
use App\Models\FbrNotice;
use App\Models\Notification;
use App\Models\Proceeding;
use App\Models\ProceedingHearing;
use App\Models\Process;
use App\Models\Service;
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
    private const RECURRENCE = ['monthly', 'quarterly', 'annual'];
    private const LINKS = ['client_service', 'st_return', 'it_return', 'fbr_notice', 'proceeding', 'process'];

    /** Process document templates, as on the New Process screen. */
    public const TEMPLATES = [
        'it-commissioner-appeal'     => 'Income Tax Appeal - Commissioner Appeals',
        'it-tribunal-appeal'         => 'Income Tax Appeal - ATIR',
        'it-tribunal-stay'           => 'Income Tax Stay Application - ATIR',
        'it-commissioner-stay'       => 'Income Tax Stay Application - CIR(A)',
        'st-commissioner-appeal'     => 'Sales Tax/FED Appeal - Commissioner Appeals',
        'st-tribunal-appeal'         => 'Sales Tax/FED Appeal - ATIR',
        'st-tribunal-stay'           => 'Sales Tax/FED Stay Application - ATIR',
        'st-tribunal-stay-extension' => 'Sales Tax/FED Extension of Stay - ATIR',
        'st-commissioner-stay'       => 'Sales Tax/FED Stay Application - CIR(A)',
    ];

    /** Form fields a process carries for its documents (as ProcessController). */
    private const PROCESS_FORM = [
        'bench', 'appellant_name', 'ntn_cnic', 'appellant_address', 'appellant_phone', 'appellant_email', 'tax_year',
        'section', 'assessment_order_no', 'assessment_order_date', 'order_date',
        'cira_order_no', 'cira_order_date', 'cira_appeal_no',
        'respondent_1', 'respondent_2', 'respondent_name', 'respondent_address',
        'recovery_notice_no', 'recovery_notice_date', 'reference_no',
        'demand_amount', 'amount_paid', 'balance_demand',
        'grounds', 'prayer', 'stay_reasons', 'stay_application_body', 'type_of_appeal',
        'ir_office_assessment', 'ir_office_location', 'communication_date', 'filing_date',
        'verifier_name', 'verifier_designation', 'bank_accounts_attached', 'commissioner_appeals',
    ];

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
                    'due_from'   => ['type' => 'string', 'description' => 'Due on or after this date.'],
                    'due_before' => ['type' => 'string', 'description' => 'Due on or before this date.'],
                    'overdue'    => ['type' => 'boolean', 'description' => 'Only open tasks past their due date.'],
                    'recurring'  => ['type' => 'boolean', 'description' => 'Only recurring tasks.'],
                    'link_type'  => ['type' => 'string', 'enum' => self::LINKS],
                    'link_id'    => ['type' => 'integer'],
                    'search'     => ['type' => 'string', 'description' => 'Part of the title.'],
                ] + $this->paging(),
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
                    'assignees'   => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Team members (id, email or exact name).'],
                    'recurrence'       => ['type' => 'string', 'enum' => array_merge(self::RECURRENCE, ['none']), 'description' => 'When completed, the next one is created automatically.'],
                    'recurrence_until' => $date,
                    'link_type'        => ['type' => 'string', 'enum' => self::LINKS, 'description' => 'What this task is about.'],
                    'link_id'          => ['type' => 'integer', 'description' => 'Id of that record (client service id, return row id, notice id…).'],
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
                    'assignees'   => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Replaces the assignees (reassign).'],
                    'recurrence'       => ['type' => 'string', 'enum' => array_merge(self::RECURRENCE, ['none']), 'description' => 'When completed, the next one is created automatically.'],
                    'recurrence_until' => $date,
                    'link_type'        => ['type' => 'string', 'enum' => self::LINKS, 'description' => 'What this task is about.'],
                    'link_id'          => ['type' => 'integer', 'description' => 'Id of that record (client service id, return row id, notice id…).'],
                ],
                'required'    => ['id'],
                'handler'     => fn($a) => $this->updateTask($a),
            ],
            'preview_delete_task' => [
                'description' => 'Show the task that would be deleted (with its comments count) and return a token. Nothing is deleted yet.',
                'properties'  => ['id' => ['type' => 'integer']],
                'required'    => ['id'],
                'handler'     => fn($a) => $this->previewDelete($a, 'task'),
            ],
            'confirm_delete_task' => [
                'description' => 'Delete the task shown by preview_delete_task. Needs its token; only after the user agreed.',
                'properties'  => ['token' => ['type' => 'string']],
                'required'    => ['token'],
                'handler'     => fn($a) => $this->confirmDelete($a, 'task'),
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
                ] + $this->paging(),
                'handler'     => fn($a) => $this->listProcesses($a),
            ],
            'get_process' => [
                'description' => 'One process with its form data (order numbers, dates, demand, grounds…) and comments.',
                'properties'  => ['id' => ['type' => 'integer']],
                'required'    => ['id'],
                'handler'     => fn($a) => $this->getProcess($a),
            ],
            'list_process_templates' => [
                'description' => 'The document templates a process can be built from (appeals and stay applications), with their keys.',
                'handler'     => fn() => ['templates' => collect(self::TEMPLATES)->map(fn($name, $key) => ['key' => $key, 'name' => $name])->values()],
            ],
            'create_process' => [
                'description' => 'Open a process (case file) for a client, optionally from a document template, with the form fields its documents use. Uploaded orders for stay packages are attached in the app. Assigning gives the person a task and a notification.',
                'properties'  => [
                    'client'      => $client,
                    'title'       => ['type' => 'string', 'description' => 'Default: the template name.'],
                    'template'    => ['type' => 'string', 'enum' => array_keys(self::TEMPLATES)],
                    'service'     => ['type' => 'string', 'description' => 'Service id or exact name.'],
                    'assigned_to' => $user,
                    'stage'       => ['type' => 'string', 'enum' => self::PROCESS_STAGES, 'description' => 'Default intake.'],
                    'start_date'  => $date,
                    'due_date'    => $date,
                    'description' => ['type' => 'string'],
                    'notes'       => ['type' => 'string'],
                    'form'        => ['type' => 'object', 'description' => 'Document fields: ' . implode(', ', self::PROCESS_FORM) . '.'],
                ],
                'required'    => ['client'],
                'handler'     => fn($a) => $this->createProcess($a),
            ],
            'preview_delete_process' => [
                'description' => 'Show the process that would be deleted and return a token. Nothing is deleted yet.',
                'properties'  => ['id' => ['type' => 'integer']],
                'required'    => ['id'],
                'handler'     => fn($a) => $this->previewDelete($a, 'process'),
            ],
            'confirm_delete_process' => [
                'description' => 'Delete the process shown by preview_delete_process. Needs its token; only after the user agreed.',
                'properties'  => ['token' => ['type' => 'string']],
                'required'    => ['token'],
                'handler'     => fn($a) => $this->confirmDelete($a, 'process'),
            ],
            'update_process' => [
                'description' => 'Change a process\'s stage, dates, notes, description, assignee or document form fields. Reassigning gives the new person a task and a notification.',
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
                    'form'           => ['type' => 'object', 'description' => 'Document fields to set (merged into the existing ones): ' . implode(', ', self::PROCESS_FORM) . '.'],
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
                ] + $this->paging(),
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
            'add_hearing' => [
                'description' => 'Record what happened at a hearing: adjourned (give next_date), heard, reserved, decided (give the order), or not held. Updates the proceeding\'s next hearing date and status to match.',
                'properties'  => [
                    'proceeding_id' => ['type' => 'integer'],
                    'hearing_date'  => ['type' => 'string', 'description' => 'Date of the hearing. Default: the proceeding\'s current hearing date.'],
                    'outcome'       => ['type' => 'string', 'enum' => ProceedingHearing::OUTCOMES],
                    'next_date'     => ['type' => 'string', 'description' => 'Next hearing date, if adjourned.'],
                    'notes'         => ['type' => 'string'],
                    'order'         => ['type' => 'string', 'description' => 'If decided: the outcome/order summary.'],
                    'order_date'    => ['type' => 'string'],
                ],
                'required'    => ['proceeding_id', 'outcome'],
                'handler'     => fn($a) => $this->addHearing($a),
            ],
            'preview_delete_proceeding' => [
                'description' => 'Show the proceeding that would be deleted (with its hearings) and return a token. Nothing is deleted yet.',
                'properties'  => ['id' => ['type' => 'integer']],
                'required'    => ['id'],
                'handler'     => fn($a) => $this->previewDelete($a, 'proceeding'),
            ],
            'confirm_delete_proceeding' => [
                'description' => 'Delete the proceeding shown by preview_delete_proceeding. Needs its token; only after the user agreed.',
                'properties'  => ['token' => ['type' => 'string']],
                'required'    => ['token'],
                'handler'     => fn($a) => $this->confirmDelete($a, 'proceeding'),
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

        if ($status === 'open' || !empty($args['overdue'])) {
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
        if ($d = $this->date($this->str($args, 'due_from'))) {
            $q->whereDate('due_date', '>=', $d);
        }
        if ($d = $this->date($this->str($args, 'due_before'))) {
            $q->whereNotNull('due_date')->whereDate('due_date', '<=', $d);
        }
        if (!empty($args['overdue'])) {
            $q->whereNotNull('due_date')->whereDate('due_date', '<', now()->toDateString());
        }
        if (!empty($args['recurring'])) {
            $q->whereNotNull('recurrence');
        }
        if ($lt = $this->oneOf($this->str($args, 'link_type'), self::LINKS, 'link_type')) {
            $q->where('link_type', $lt);
            if (!empty($args['link_id'])) {
                $q->where('link_id', (int) $args['link_id']);
            }
        }
        if ($s = $this->str($args, 'search')) {
            $q->where('title', 'like', "%{$s}%");
        }

        return $this->page(
            $q->orderByRaw('due_date IS NULL')->orderBy('due_date')->orderByDesc('priority'),
            $args,
            fn($t) => $this->taskRow($t)
        );
    }

    private function getTask(array $args): array
    {
        $t = Task::with(['client:id,name', 'assignedUsers:id,name', 'createdBy:id,name', 'comments.user:id,name'])
            ->find((int) ($args['id'] ?? 0)) ?? $this->fail('No task with that id.');

        return $this->taskState($t);
    }

    private function createTask(array $args): array
    {
        $title = $this->str($args, 'title') ?: $this->fail('title is required.');
        $assignees = $this->users($args['assignees'] ?? []);
        $extra = $this->taskExtras($args);

        $task = DB::transaction(function () use ($args, $title, $assignees, $extra) {
            $task = Task::create([
                'title'       => mb_substr($title, 0, 255),
                'description' => $this->str($args, 'description'),
                'client_id'   => $this->optionalClient($args['client'] ?? null)?->id ?? $extra['_client_id'] ?? null,
                'status'      => 'pending',
                'due_date'    => $this->date($this->str($args, 'due_date'), 'due date'),
                'priority'    => $this->priority($this->str($args, 'priority')) ?? 1,
                'created_by'  => $this->actor()->id,
            ] + array_diff_key($extra, ['_client_id' => 1]));

            if ($assignees) {
                $task->assignedUsers()->attach($assignees);
            }

            return $task;
        });

        if ($task->recurrence && !$task->due_date) {
            $note = 'Recurring tasks roll forward from their due date; with none set, the next one is dated from the day this one is completed.';
        }

        return ['created' => true, 'task' => $this->taskState($task->fresh()), 'note' => $note ?? null];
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

        $changes += array_diff_key($this->taskExtras($args), ['_client_id' => 1]);

        $assignees = array_key_exists('assignees', $args) ? $this->users($args['assignees'] ?? []) : null;

        if ($changes === [] && $assignees === null) {
            $this->fail('Nothing to change was given.');
        }

        DB::transaction(function () use ($t, $changes, $assignees) {
            // Assignees first, so a recurring task completed in this same call
            // passes the new people on to its next occurrence.
            if ($assignees !== null) {
                $t->assignedUsers()->sync($assignees);
            }
            if ($changes) {
                $t->update($changes);
            }
        });

        $next = Task::where('recurred_from', $t->id)->first();

        return [
            'updated'         => array_merge(array_keys($changes), $assignees !== null ? ['assignees'] : []),
            'task'            => $this->taskState($t->fresh()),
            'next_occurrence' => $next ? $this->taskRow($next) : null,
        ];
    }

    /** Recurrence and link fields of a create/update call, validated. */
    private function taskExtras(array $args): array
    {
        $out = [];

        if (($r = $this->str($args, 'recurrence')) !== null) {
            $out['recurrence'] = $r === 'none' || $r === '' ? null : $this->oneOf($r, self::RECURRENCE, 'recurrence');
        }
        if (array_key_exists('recurrence_until', $args)) {
            $out['recurrence_until'] = $this->date($this->str($args, 'recurrence_until'), 'recurrence end date');
        }

        $type = $this->str($args, 'link_type');
        if ($type !== null) {
            if ($type === '') {
                return $out + ['link_type' => null, 'link_id' => null];
            }

            $type = $this->oneOf($type, self::LINKS, 'link_type');
            $id = (int) ($args['link_id'] ?? 0) ?: $this->fail('link_id is required with link_type.');

            $model = match ($type) {
                'client_service' => \App\Models\ClientService::class,
                'st_return'      => \App\Models\StReturnTracker::class,
                'it_return'      => \App\Models\ItReturnTracker::class,
                'fbr_notice'     => \App\Models\FbrNotice::class,
                'proceeding'     => Proceeding::class,
                'process'        => Process::class,
            };
            $linked = $model::find($id) ?? $this->fail("No {$type} with id {$id}.");

            $out += ['link_type' => $type, 'link_id' => $id, '_client_id' => $linked->client_id ?? null];
        }

        return $out;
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

        return $this->page($q->latest(), $args, fn($p) => $this->processRow($p));
    }

    private function getProcess(array $args): array
    {
        $p = Process::with(['client:id,name', 'assignedTo:id,name', 'service:id,display_name', 'comments.user:id,name'])
            ->find((int) ($args['id'] ?? 0)) ?? $this->fail('No process with that id.');

        return $this->processState($p);
    }

    private function processState(Process $p): array
    {
        $p->loadMissing(['client:id,name', 'assignedTo:id,name', 'service:id,display_name', 'comments.user:id,name']);

        return $this->processRow($p) + [
            'description'    => $p->description,
            'notes'          => $p->notes,
            'start_date'     => $p->start_date?->toDateString(),
            'completed_date' => $p->completed_date?->toDateString(),
            'form'           => $p->metadata ?? [],
            'comments'       => $this->comments($p->comments),
            'documents'      => $this->documents('process', $p->id),
            'url'            => route('processes.show', $p),
        ];
    }

    private function createProcess(array $args): array
    {
        $client = $this->client($args['client'] ?? '');
        $template = $this->oneOf($this->str($args, 'template'), array_keys(self::TEMPLATES), 'template');
        $title = $this->str($args, 'title') ?: ($template ? self::TEMPLATES[$template] : $this->fail('Give a title or a template.'));

        $service = ($key = $this->str($args, 'service'))
            ? (ctype_digit($key) ? Service::find($key) : Service::whereRaw('LOWER(display_name) = ?', [mb_strtolower($key)])->first())
                ?? $this->fail("No service matches '{$key}'. Use list_services.")
            : Service::orderBy('id')->first();

        $form = $this->processForm($args['form'] ?? null);
        // The documents default to the client's own particulars.
        $form += array_filter(['appellant_name' => $client->name, 'ntn_cnic' => $client->ntn ?: $client->cnic, 'appellant_address' => $client->address]);

        $p = DB::transaction(function () use ($args, $client, $template, $title, $service, $form) {
            $p = Process::create([
                'client_id'   => $client->id,
                'service_id'  => $service?->id,
                'assigned_to' => $this->optionalUser($args['assigned_to'] ?? null)?->id,
                'title'       => mb_substr($title, 0, 255),
                'description' => $this->str($args, 'description'),
                'stage'       => $this->oneOf($this->str($args, 'stage'), self::PROCESS_STAGES, 'stage') ?? 'intake',
                'start_date'  => $this->date($this->str($args, 'start_date'), 'start date') ?? now()->toDateString(),
                'due_date'    => $this->date($this->str($args, 'due_date'), 'due date'),
                'notes'       => $this->str($args, 'notes'),
                'template'    => $template,
                'metadata'    => $form ?: null,
            ]);

            if ($p->assigned_to) {
                $this->processAssigned($p);
            }

            return $p;
        });

        return ['created' => true, 'process' => $this->processState($p->fresh()), 'task_created_for_assignee' => (bool) $p->assigned_to];
    }

    private function processForm(mixed $form): array
    {
        if ($form === null) {
            return [];
        }
        if (!is_array($form)) {
            $this->fail('form must be an object of field: value.');
        }

        $out = [];
        foreach ($form as $k => $v) {
            if (!in_array($k, self::PROCESS_FORM, true)) {
                $this->fail("form has no field '{$k}'. Allowed: " . implode(', ', self::PROCESS_FORM) . '.');
            }
            $out[$k] = is_scalar($v) || $v === null ? $v : json_encode($v);
        }

        return $out;
    }

    private function processAssigned(Process $p): void
    {
        $p->loadMissing('client', 'service');
        $service = $p->service?->display_name ?? 'Process';
        $this->assignmentTask(
            $p->assigned_to, $p->client_id, "[Process] {$p->title}",
            "Process assigned to you.\nService: {$service}\nClient: {$p->client?->name}\nStage: " . ucfirst(str_replace('_', ' ', (string) $p->stage)),
            $p->due_date?->toDateString(), 'New Process Assigned', "{$p->title} - {$service}", 'medium'
        );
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
        if ($form = $this->processForm($args['form'] ?? null)) {
            $changes['metadata'] = array_merge($p->metadata ?? [], $form);
        }
        if ($changes === []) {
            $this->fail('Nothing to change was given.');
        }

        $old = $p->assigned_to;
        $p->update($changes);

        $handedOver = $p->assigned_to && $p->assigned_to != $old;
        if ($handedOver) {
            $this->processAssigned($p);
        }

        return ['updated' => array_keys($changes), 'process' => $this->processState($p->fresh()), 'task_created_for_assignee' => $handedOver];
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

        return $this->page($q->orderByRaw('hearing_date IS NULL')->orderBy('hearing_date'), $args, fn($p) => $this->proceedingRow($p));
    }

    private function getProceeding(array $args): array
    {
        $p = Proceeding::find((int) ($args['id'] ?? 0)) ?? $this->fail('No proceeding with that id.');

        return $this->proceedingState($p);
    }

    private function proceedingState(Proceeding $p): array
    {
        $p->loadMissing(['client:id,name', 'assignedTo:id,name', 'comments.user:id,name', 'hearings']);

        return $this->proceedingRow($p) + [
            'description'   => $p->description,
            'notes'         => $p->notes,
            'outcome'       => $p->outcome,
            'order_date'    => $p->order_date?->toDateString(),
            'fbr_notice_id' => $p->fbr_notice_id,
            'hearings'      => $p->hearings->map(fn($h) => [
                'id' => $h->id, 'date' => $h->hearing_date?->toDateString(), 'outcome' => $h->outcome,
                'next_date' => $h->next_date?->toDateString(), 'notes' => $h->notes,
            ])->values(),
            'documents'     => $this->documents('proceeding', $p->id),
            'comments'      => $this->comments($p->comments),
        ];
    }

    private function addHearing(array $args): array
    {
        $p = Proceeding::find((int) ($args['proceeding_id'] ?? 0)) ?? $this->fail('No proceeding with that id.');
        $outcome = $this->oneOf($this->str($args, 'outcome'), ProceedingHearing::OUTCOMES, 'outcome') ?? $this->fail('outcome is required.');
        $date = $this->date($this->str($args, 'hearing_date'), 'hearing date') ?? $p->hearing_date?->toDateString()
            ?? $this->fail('hearing_date is required — this proceeding has no hearing date on record.');
        $next = $this->date($this->str($args, 'next_date'), 'next date');

        if (in_array($outcome, ['adjourned', 'not_held'], true) && !$next) {
            $this->fail('Give next_date for an adjourned or not-held hearing (ask the user if it is not known yet).');
        }

        DB::transaction(function () use ($p, $args, $outcome, $date, $next) {
            ProceedingHearing::create([
                'proceeding_id' => $p->id,
                'hearing_date'  => $date,
                'outcome'       => $outcome,
                'next_date'     => $next,
                'notes'         => $this->str($args, 'notes'),
                'created_by'    => $this->actor()->id,
            ]);

            $changes = match ($outcome) {
                'adjourned', 'not_held' => ['status' => 'adjourned', 'hearing_date' => $next],
                'decided'               => ['status' => 'decided', 'hearing_date' => $next ?? $p->hearing_date],
                default                 => ['hearing_date' => $next ?? $p->hearing_date],
            };
            if ($outcome === 'decided') {
                if ($o = $this->str($args, 'order')) {
                    $changes['outcome'] = $o;
                }
                $changes['order_date'] = $this->date($this->str($args, 'order_date'), 'order date') ?? $date;
            }

            $p->update($changes);
        });

        return ['recorded' => true, 'proceeding' => $this->proceedingState($p->fresh())];
    }

    // ── deleting ─────────────────────────────────────────────────────────────

    private function previewDelete(array $args, string $kind): array
    {
        $id = (int) ($args['id'] ?? 0);

        [$record, $shown, $attached] = match ($kind) {
            'task' => [$t = Task::find($id) ?? $this->fail('No task with that id.'), $this->taskRow($t), ['comments' => $t->comments()->count()]],
            'process' => [$p = Process::find($id) ?? $this->fail('No process with that id.'), $this->processRow($p),
                ['comments' => $p->comments()->count(), 'documents' => ClientFile::where('link_type', 'process')->where('link_id', $id)->count()]],
            'proceeding' => [$p = Proceeding::find($id) ?? $this->fail('No proceeding with that id.'), $this->proceedingRow($p),
                ['hearings' => $p->hearings()->count(), 'comments' => $p->comments()->count(), 'documents' => ClientFile::where('link_type', 'proceeding')->where('link_id', $id)->count()]],
        };

        return [
            'will_delete' => $shown,
            'also_removed' => array_filter(array_diff_key($attached, ['documents' => 1])),
            'kept'        => array_filter(['documents' => $attached['documents'] ?? 0]) ? 'Linked documents stay filed under the client.' : null,
            'token'       => $this->stage("{$kind}_delete", ['id' => $record->id]),
            'next_step'   => "Confirm with the user, then call confirm_delete_{$kind} with this token.",
        ];
    }

    private function confirmDelete(array $args, string $kind): array
    {
        $staged = $this->unstage($args['token'] ?? null, "{$kind}_delete");

        $model = ['task' => Task::class, 'process' => Process::class, 'proceeding' => Proceeding::class][$kind];
        $record = $model::find($staged['id']) ?? $this->fail("That {$kind} no longer exists.");

        $label = $record->title;

        DB::transaction(function () use ($record, $kind) {
            if (method_exists($record, 'comments')) {
                $record->comments()->delete();
            }
            if ($kind === 'task') {
                $record->assignedUsers()->detach();
                \App\Models\Notification::where('related_task_id', $record->id)->update(['related_task_id' => null]);
            }
            if ($kind === 'proceeding') {
                $record->hearings()->delete();
            }
            ClientFile::where('link_type', $kind)->where('link_id', $record->id)->update(['link_type' => null, 'link_id' => null]);
            Task::where('link_type', $kind)->where('link_id', $record->id)->update(['link_type' => null, 'link_id' => null]);
            $record->delete();
        });

        return ['deleted' => true, $kind => ['id' => $staged['id'], 'title' => $label]];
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
                'fbr_notice_id' => $notice?->id,
            ]);

            $this->proceedingAssigned($p);
            $notice?->update(['status' => 'resolved']);

            return $p;
        });

        return [
            'created'             => true,
            'proceeding'          => $this->proceedingState($p->fresh()),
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

        return ['updated' => array_keys($changes), 'proceeding' => $this->proceedingState($p->fresh()), 'task_created_for_assignee' => $handedOver];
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
            'recurring' => $t->recurrence,
        ];
    }

    private function taskState(Task $t): array
    {
        $t->loadMissing(['client:id,name', 'assignedUsers:id,name', 'createdBy:id,name', 'comments.user:id,name']);

        return $this->taskRow($t) + [
            'description'      => $t->description,
            'recurrence'       => $t->recurrence,
            'recurrence_until' => $t->recurrence_until?->toDateString(),
            'recurred_from'    => $t->recurred_from,
            'link'             => $t->link_type ? ['type' => $t->link_type, 'id' => $t->link_id] : null,
            'created_by'       => $t->createdBy?->name,
            'created_at'       => $t->created_at?->toDateTimeString(),
            'comments'         => $this->comments($t->comments),
        ];
    }

    private function documents(string $linkType, int $id): array
    {
        return ClientFile::where('link_type', $linkType)->where('link_id', $id)->latest()->get()
            ->map(fn($f) => ['id' => $f->id, 'name' => $f->original_name, 'type' => $f->category, 'added' => $f->created_at?->toDateString()])
            ->all();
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
