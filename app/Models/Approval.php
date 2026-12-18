<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A draft that waits for a person before it reaches a client. Claude's
 * triage creates them; only a click in the app approves or sends one.
 */
class Approval extends Model
{
    public const KINDS = ['whatsapp_message', 'email', 'letter', 'invoice', 'other'];

    public const STATUSES = ['pending', 'approved', 'edited_approved', 'rejected', 'sent', 'failed'];

    /** Approved, in either form: what the sender acts on. */
    public const APPROVED = ['approved', 'edited_approved'];

    /** Kinds the app can deliver itself; the rest are approved and handled by hand. */
    public const SENDABLE = ['whatsapp_message', 'email'];

    public const KIND_LABELS = [
        'whatsapp_message' => 'WhatsApp',
        'email'            => 'Email',
        'letter'           => 'Letter',
        'invoice'          => 'Invoice',
        'other'            => 'Other',
    ];

    protected $fillable = [
        'kind', 'status', 'task_id', 'client_id', 'channel_ref', 'title', 'context',
        'draft_body', 'final_body', 'attachments', 'created_by', 'decided_by',
        'decided_at', 'sent_at', 'error',
    ];

    protected $casts = [
        'channel_ref' => 'array',
        'attachments' => 'array',
        'decided_at'  => 'datetime',
        'sent_at'     => 'datetime',
    ];

    public function task()
    {
        return $this->belongsTo(Task::class);
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function scopePending($q)
    {
        return $q->where('status', 'pending');
    }

    /** The text that is (or was) sent: the edited version if there is one. */
    public function body(): string
    {
        return $this->final_body ?? $this->draft_body;
    }

    public function sendable(): bool
    {
        return in_array($this->kind, self::SENDABLE, true);
    }

    /** Approved and meant to go out, but not delivered yet. */
    public function awaitingSend(): bool
    {
        return in_array($this->status, self::APPROVED, true) && $this->sendable() && !$this->sent_at;
    }

    /** Where it goes, in words: "WhatsApp +92300…" or "Email to a@b.c". */
    public function destination(): string
    {
        $ref = $this->channel_ref ?? [];

        return match ($this->kind) {
            'whatsapp_message' => 'WhatsApp ' . ($ref['phone'] ?? (isset($ref['chat_id']) ? 'chat #' . $ref['chat_id'] : '?')),
            'email'            => 'Email' . (!empty($ref['to']) ? ' to ' . (is_array($ref['to']) ? implode(', ', $ref['to']) : $ref['to']) : ''),
            default            => self::KIND_LABELS[$this->kind] ?? $this->kind,
        };
    }

    public function documents()
    {
        $ids = array_filter(array_map('intval', $this->attachments ?? []));

        return $ids ? ClientFile::whereIn('id', $ids)->get() : collect();
    }
}
