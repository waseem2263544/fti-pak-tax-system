<?php

namespace App\Mcp\Toolsets;

use App\Mcp\Toolset;
use App\Models\Approval;
use App\Models\ClientFile;
use App\Models\Task;
use App\Support\Activity;

/**
 * Drafts for the Approvals screen. Claude can queue a draft and read where it
 * stands; approving and sending are deliberately absent: they happen only
 * when a person taps a button in the app.
 */
class ApprovalToolset extends Toolset
{
    /** WhatsApp refuses longer text messages. */
    private const WHATSAPP_MAX = 4096;

    public function tools(): array
    {
        return [
            'create_approval' => [
                'description' => 'Queue a draft (WhatsApp reply, email, letter, invoice…) on the Approvals screen for Waseem to approve, edit or reject. Nothing is sent by this tool, and no tool can approve or send: that is a button in the app. '
                    . 'channel_ref for whatsapp_message: {chat_id} or {phone: "923001234567"}, plus number_id to choose which firm number sends it (default: the first connected number); for email: {outlook_draft_id, to, subject} (create the Outlook draft first). '
                    . 'Re-sending the same draft for the same recipient while it is still pending returns the existing item instead of a duplicate.',
                'properties'  => [
                    'kind'        => ['type' => 'string', 'enum' => Approval::KINDS],
                    'title'       => ['type' => 'string', 'description' => 'One line, e.g. "Reply to Ali re: bank statement for TY2026".'],
                    'context'     => ['type' => 'string', 'description' => 'Short summary of what the client asked or why this is needed.'],
                    'draft_body'  => ['type' => 'string', 'description' => 'The exact text to send.'],
                    'channel_ref' => ['type' => 'object', 'description' => 'Where it goes; see above.'],
                    'task_id'     => ['type' => 'integer'],
                    'client_id'   => ['type' => 'integer', 'description' => 'Taken from the task when omitted.'],
                    'attachments' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Client document ids (list_client_documents).'],
                ],
                'required'    => ['kind', 'title', 'draft_body'],
                'handler'     => fn($a) => $this->create($a),
            ],
            'list_approvals' => [
                'description' => 'Approvals newest first, with status (pending, approved, edited_approved, rejected, sent, failed).',
                'properties'  => [
                    'status'    => ['type' => 'string', 'enum' => Approval::STATUSES],
                    'since'     => ['type' => 'string', 'description' => 'Created on or after this date (YYYY-MM-DD).'],
                    'kind'      => ['type' => 'string', 'enum' => Approval::KINDS],
                    'client_id' => ['type' => 'integer'],
                ] + $this->paging(50),
                'handler'     => fn($a) => $this->list($a),
            ],
            'get_approval' => [
                'description' => 'One approval in full: draft, edited text if any, who decided, when it was sent, and the error if sending failed.',
                'properties'  => ['id' => ['type' => 'integer']],
                'required'    => ['id'],
                'handler'     => fn($a) => ['approval' => $this->state($this->find($a['id'] ?? 0))],
            ],
        ];
    }

    private function create(array $args): array
    {
        $kind = $this->oneOf($this->str($args, 'kind'), Approval::KINDS, 'kind') ?? $this->fail('kind is required.');
        $title = $this->str($args, 'title') ?: $this->fail('title is required.');
        $body = trim((string) ($args['draft_body'] ?? '')) ?: $this->fail('draft_body is required.');
        $ref = $this->channelRef($kind, $args['channel_ref'] ?? null);

        if ($kind === 'whatsapp_message' && mb_strlen($body) > self::WHATSAPP_MAX) {
            $this->fail('A WhatsApp message can be at most ' . self::WHATSAPP_MAX . ' characters; this one is ' . mb_strlen($body) . '. Shorten it or split it.');
        }

        $task = null;
        if (!empty($args['task_id'])) {
            $task = Task::find((int) $args['task_id']) ?? $this->fail("No task with id {$args['task_id']}.");
        }

        $clientId = !empty($args['client_id']) ? $this->client((string) (int) $args['client_id'])->id : $task?->client_id;
        if ($task && $task->client_id && $clientId && $task->client_id !== $clientId) {
            $this->fail("Task #{$task->id} belongs to a different client (#{$task->client_id}).");
        }

        $attachments = $this->attachments($args['attachments'] ?? [], $clientId);

        // The nightly triage may run twice over the same message.
        $existing = Approval::pending()->where('kind', $kind)->where('draft_body', $body)
            ->when($clientId, fn($q) => $q->where('client_id', $clientId))
            ->get()->first(fn($a) => ($a->channel_ref ?? []) == ($ref ?? []));
        if ($existing) {
            return ['created' => false, 'duplicate' => true, 'approval' => $this->state($existing)];
        }

        $approval = Approval::create([
            'kind'        => $kind,
            'status'      => 'pending',
            'task_id'     => $task?->id,
            'client_id'   => $clientId,
            'channel_ref' => $ref,
            'title'       => mb_substr($title, 0, 255),
            'context'     => $this->str($args, 'context') ?: null,
            'draft_body'  => $body,
            'attachments' => $attachments ?: null,
            'created_by'  => 'claude-triage',
        ]);

        Activity::record('created', 'Approval', $approval->id, $clientId, "Queued for approval: {$approval->title} ({$approval->destination()})");

        return ['created' => true, 'approval' => $this->state($approval->fresh())];
    }

    private function list(array $args): array
    {
        $status = $this->oneOf($this->str($args, 'status'), Approval::STATUSES, 'status');
        $kind = $this->oneOf($this->str($args, 'kind'), Approval::KINDS, 'kind');
        $since = $this->date($this->str($args, 'since'), 'since');

        $q = Approval::with(['client:id,name', 'task:id,title', 'decider:id,name'])
            ->when($status, fn($q) => $q->where('status', $status))
            ->when($kind, fn($q) => $q->where('kind', $kind))
            ->when($since, fn($q) => $q->where('created_at', '>=', $since))
            ->when(!empty($args['client_id']), fn($q) => $q->where('client_id', (int) $args['client_id']))
            ->latest()->latest('id');

        return $this->page($q, $args, fn($a) => $this->state($a, false), 50, 200);
    }

    private function find(mixed $id): Approval
    {
        return Approval::with(['client:id,name', 'task:id,title', 'decider:id,name'])->find((int) $id)
            ?? $this->fail('No approval with that id.');
    }

    private function channelRef(string $kind, mixed $ref): ?array
    {
        if ($ref !== null && !is_array($ref)) {
            $this->fail('channel_ref must be an object.');
        }
        $ref = $ref ?: null;

        if ($kind === 'whatsapp_message') {
            $ref ?? $this->fail('channel_ref is required for whatsapp_message: {number_id, chat_id} or {number_id, phone}.');
            $out = [];
            foreach (['number_id', 'chat_id'] as $k) {
                if (isset($ref[$k]) && $ref[$k] !== '') {
                    filter_var($ref[$k], FILTER_VALIDATE_INT) !== false ?: $this->fail("channel_ref.{$k} must be a whole number.");
                    $out[$k] = (int) $ref[$k];
                }
            }
            if (!empty($ref['phone'])) {
                // Deployed.pk wants the country code and digits only: 923001234567.
                $phone = preg_replace('/\D/', '', (string) $ref['phone']);
                if (str_starts_with($phone, '03') && strlen($phone) === 11) {
                    $phone = '92' . substr($phone, 1);
                }
                preg_match('/^[1-9]\d{9,14}$/', $phone) ?: $this->fail('channel_ref.phone must be a phone number with country code, e.g. 923001234567.');
                $out['phone'] = $phone;
            }
            if (empty($out['chat_id']) && empty($out['phone'])) {
                $this->fail('channel_ref needs chat_id or phone.');
            }
            return $out;
        }

        if ($kind === 'email') {
            $ref ?? $this->fail('channel_ref is required for email: {outlook_draft_id, to, subject}.');
            $draft = trim((string) ($ref['outlook_draft_id'] ?? '')) ?: $this->fail('channel_ref.outlook_draft_id is required: create the Outlook draft first.');
            return array_filter([
                'outlook_draft_id' => $draft,
                'to'               => $ref['to'] ?? null,
                'subject'          => isset($ref['subject']) ? mb_substr((string) $ref['subject'], 0, 255) : null,
            ], fn($v) => $v !== null && $v !== '');
        }

        return $ref;
    }

    private function attachments(mixed $ids, ?int $clientId): array
    {
        if (!is_array($ids)) {
            $this->fail('attachments must be a list of document ids.');
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) {
            return [];
        }

        $files = ClientFile::whereIn('id', $ids)->get(['id', 'client_id']);
        if ($missing = array_diff($ids, $files->pluck('id')->all())) {
            $this->fail('No document with id ' . implode(', ', $missing) . '.');
        }
        if ($clientId && ($other = $files->where('client_id', '!=', $clientId))->isNotEmpty()) {
            $this->fail('Document ' . $other->pluck('id')->implode(', ') . " belongs to a different client.");
        }

        return $ids;
    }

    private function state(Approval $a, bool $full = true): array
    {
        $out = [
            'id'          => $a->id,
            'kind'        => $a->kind,
            'status'      => $a->status,
            'title'       => $a->title,
            'to'          => $a->destination(),
            'client'      => $a->client ? ['id' => $a->client->id, 'name' => $a->client->name] : null,
            'task'        => $a->task ? ['id' => $a->task->id, 'title' => $a->task->title] : null,
            'created_by'  => $a->created_by,
            'created_at'  => $a->created_at?->toDateTimeString(),
            'decided_by'  => $a->decider?->name,
            'decided_at'  => $a->decided_at?->toDateTimeString(),
            'sent_at'     => $a->sent_at?->toDateTimeString(),
            'error'       => $a->error,
            'edited'      => $a->final_body !== null,
        ];

        if ($full) {
            $out += [
                'context'     => $a->context,
                'channel_ref' => $a->channel_ref,
                'draft_body'  => $a->draft_body,
                'final_body'  => $a->final_body,
                'attachments' => $a->documents()->map(fn($d) => ['id' => $d->id, 'name' => $d->original_name])->values(),
                'review_url'  => route('approvals.index', ['status' => $a->status === 'pending' ? 'pending' : 'all']) . '#approval-' . $a->id,
            ];
        }

        return $out;
    }
}
