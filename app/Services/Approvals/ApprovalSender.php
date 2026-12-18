<?php

namespace App\Services\Approvals;

use App\Models\Approval;
use App\Models\Comment;
use App\Models\Task;
use App\Services\Microsoft\SharePointClient;
use App\Support\Activity;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Delivers an approved item: WhatsApp through Deployed.pk, email by sending
 * the Outlook draft through Microsoft Graph. Only ever called for an item a
 * person has approved in the app.
 *
 * Outcomes:
 *  - sent:   delivered; sent_at set and a comment added to the linked task.
 *  - failed: the channel refused it; error saved, Retry offered.
 *  - left approved with a note in `error`: the app cannot send it itself
 *    (no Microsoft connection or no send permission), so it is sent by hand
 *    from Outlook Drafts and then marked sent.
 */
class ApprovalSender
{
    public function __construct(private SharePointClient $graph)
    {
    }

    public function send(Approval $approval): void
    {
        // A double tap or a retry while a send is running must not deliver twice.
        $lock = Cache::lock('approval-send-' . $approval->id, 120);
        if (!$lock->get()) {
            return;
        }

        try {
            $approval->refresh();
            if (!$approval->awaitingSend()) {
                return;
            }

            match ($approval->kind) {
                'whatsapp_message' => $this->whatsapp($approval),
                'email'            => $this->email($approval),
            };
        } catch (\Throwable $e) {
            report($e);
            $this->failed($approval, 'Unexpected error: ' . Str::limit($e->getMessage(), 300));
        } finally {
            $lock->release();
        }
    }

    private function whatsapp(Approval $a): void
    {
        $url = config('services.deployed.send_url');
        $key = config('services.deployed.api_key');
        $ref = $a->channel_ref ?? [];

        if (!$url || !$key) {
            $this->failed($a, 'WhatsApp sending is not set up: DEPLOYED_SEND_URL and DEPLOYED_API_KEY must be in .env.');
            return;
        }

        $payload = array_filter([
            'number_id' => isset($ref['number_id']) ? (int) $ref['number_id'] : null,
            'chat_id'   => isset($ref['chat_id']) ? (int) $ref['chat_id'] : null,
            'phone'     => empty($ref['chat_id']) && !empty($ref['phone']) ? preg_replace('/\D/', '', (string) $ref['phone']) : null,
            'text'      => $a->body(),
        ], fn($v) => $v !== null && $v !== '');

        if (empty($payload['chat_id']) && empty($payload['phone'])) {
            $this->failed($a, 'No chat_id or phone to send to.');
            return;
        }

        $response = Http::withToken($key)->acceptJson()->timeout(30)->post($url, $payload);

        if ($response->successful() && $response->json('ok', true) !== false) {
            // Keep the chat and sending number Deployed.pk reports, so the
            // record says exactly where it went.
            $chat = $response->json('chat_id') ?? $response->json('data.chat_id');
            $number = $response->json('number_id') ?? $response->json('data.number_id');
            if ($chat || $number) {
                $a->update(['channel_ref' => array_filter([
                    ...$ref,
                    'chat_id'   => $chat ? (int) $chat : ($ref['chat_id'] ?? null),
                    'number_id' => $number ? (int) $number : ($ref['number_id'] ?? null),
                ], fn($v) => $v !== null)]);
            }
            $this->sent($a, 'on WhatsApp');
            return;
        }

        $this->failed($a, 'Deployed.pk answered HTTP ' . $response->status() . ': ' . Str::limit(strip_tags($response->body()), 300));
    }

    private function email(Approval $a): void
    {
        $draftId = $a->channel_ref['outlook_draft_id'] ?? null;
        if (!$draftId) {
            $this->failed($a, 'No Outlook draft id to send.');
            return;
        }

        $token = $this->graph->token();
        if (!$token) {
            $this->manual($a, 'Microsoft is not connected, so send this from Outlook Drafts, then tap "Mark sent".');
            return;
        }

        $base = 'https://graph.microsoft.com/v1.0/me/messages/' . rawurlencode($draftId);
        $http = fn() => Http::withToken($token)->acceptJson()->timeout(30);

        // An edited reply replaces the draft's text before it goes out.
        if ($a->final_body !== null) {
            $patch = $http()->patch($base, ['body' => ['contentType' => 'HTML', 'content' => nl2br(e($a->final_body))]]);
            if ($this->noPermission($patch->status())) {
                $this->manual($a, 'The app may not change or send mail yet. Paste the edited text into the Outlook draft and send it from Outlook, then tap "Mark sent" (or reconnect Microsoft under Email Integration and Retry).');
                return;
            }
            if (!$patch->successful()) {
                $this->failed($a, $this->graphError('updating the draft', $patch));
                return;
            }
        }

        $send = $http()->withBody('', 'application/json')->post($base . '/send');

        if ($send->successful()) {
            $this->sent($a, 'by email');
            return;
        }
        if ($this->noPermission($send->status())) {
            $this->manual($a, 'The app has no permission to send mail yet. Send it from Outlook Drafts and tap "Mark sent", or reconnect Microsoft under Email Integration once and tap Retry.');
            return;
        }

        $this->failed($a, $this->graphError('sending', $send));
    }

    private function noPermission(int $status): bool
    {
        return in_array($status, [401, 403], true);
    }

    private function graphError(string $doing, $response): string
    {
        if ($response->status() === 404) {
            return 'The Outlook draft was not found; it may already have been sent or deleted.';
        }

        return "Microsoft refused {$doing} (HTTP {$response->status()}): " . Str::limit($response->json('error.message') ?? $response->body(), 300);
    }

    public function sent(Approval $a, string $how, bool $byHand = false): void
    {
        $a->update(['status' => 'sent', 'sent_at' => now(), 'error' => null]);

        Activity::record('sent', 'Approval', $a->id, $a->client_id,
            ($byHand ? 'Marked sent by hand: ' : "Sent {$how}: ") . $a->title . ' — ' . $a->destination());

        if ($a->task_id && ($task = Task::find($a->task_id)) && ($userId = $a->decided_by)) {
            Comment::create([
                'user_id'          => $userId,
                'commentable_type' => Task::class,
                'commentable_id'   => $task->id,
                'body'             => ($byHand ? 'Sent by hand' : 'Sent ' . $how) . ' after approval (' . $a->destination() . "):\n\n" . $a->body(),
            ]);
        }
    }

    private function failed(Approval $a, string $error): void
    {
        $a->update(['status' => 'failed', 'error' => $error]);
        Activity::record('send_failed', 'Approval', $a->id, $a->client_id, "Sending failed: {$a->title} — {$error}");
    }

    /** Approved, but it has to be sent outside the app. */
    private function manual(Approval $a, string $note): void
    {
        $a->update(['error' => $note]);
        Activity::record('send_manual', 'Approval', $a->id, $a->client_id, "Approved, to send by hand: {$a->title}");
    }
}
