<?php

namespace Tests\Feature;

use App\Models\Approval;
use App\Models\Client;
use App\Models\Comment;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The approvals flow end to end: a draft queued through the MCP connector,
 * shown on the screen, then approved, edited, rejected or retried by a person.
 * Sending is faked at the HTTP layer, so these never reach WhatsApp or Outlook.
 */
class ApprovalsTest extends TestCase
{
    private const SECRET = 'test-mcp-secret-0123456789012345678901234567';
    private const SEND_URL = 'https://deployed.test/api/send';

    protected User $admin;
    protected User $staff;
    protected Client $client;
    protected Task $task;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default'              => 'sqlite',
            'database.connections.sqlite'   => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
            'cache.default'                 => 'array',
            'services.wht_mcp.secret'       => self::SECRET,
            'services.wht_mcp.actor_email'  => null,
            'services.deployed.send_url'    => self::SEND_URL,
            'services.deployed.api_key'     => 'test-key',
        ]);

        $this->buildSchema();

        $this->admin = User::create(['name' => 'Waseem', 'email' => 'admin@test.local', 'password' => 'x']);
        $this->admin->roles()->attach(Role::create(['name' => 'admin', 'display_name' => 'Admin'])->id);
        $this->staff = User::create(['name' => 'Staff', 'email' => 'staff@test.local', 'password' => 'x']);

        $this->client = Client::create(['name' => 'Universal Dairies', 'status' => 'Company', 'email' => '', 'contact_no' => '']);
        $this->task = Task::create(['title' => 'Bank statement request', 'client_id' => $this->client->id, 'created_by' => $this->admin->id, 'status' => 'pending']);

        Http::preventStrayRequests();
    }

    /** Laravel's migrations, run directly, plus the tables made by public/migrate-*.php. */
    private function buildSchema(): void
    {
        foreach (glob(database_path('migrations/*.php')) as $file) {
            (require $file)->up();
        }

        Schema::create('comments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id');
            $t->string('commentable_type');
            $t->unsignedBigInteger('commentable_id');
            $t->text('body');
            $t->timestamps();
        });

        Schema::create('activity_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('via', 20)->default('app');
            $t->string('action', 40);
            $t->string('subject_type', 60)->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->unsignedBigInteger('client_id')->nullable();
            $t->string('summary', 500)->nullable();
            $t->text('changes')->nullable();
            $t->timestamp('created_at')->nullable();
        });

        foreach (['recurrence', 'recurrence_until', 'recurred_from', 'link_type', 'link_id'] as $col) {
            Schema::table('tasks', fn(Blueprint $t) => $t->string($col)->nullable());
        }
    }

    protected function mcp(string $tool, array $args): array
    {
        $response = $this->postJson('/api/mcp/' . self::SECRET, [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params'  => ['name' => $tool, 'arguments' => $args],
        ])->assertOk();

        return [
            'error' => (bool) $response->json('result.isError'),
            'data'  => json_decode($response->json('result.content.0.text'), true),
        ];
    }

    protected function queueWhatsApp(string $body = 'Assalam o Alaikum, please share the bank statement.'): Approval
    {
        $r = $this->mcp('create_approval', [
            'kind'        => 'whatsapp_message',
            'title'       => 'Reply to Universal Dairies re: bank statement',
            'context'     => 'Client asked which statement we need.',
            'draft_body'  => $body,
            'channel_ref' => ['number_id' => 3, 'chat_id' => 991],
            'task_id'     => $this->task->id,
        ]);
        $this->assertFalse($r['error'], json_encode($r['data']));

        return Approval::findOrFail($r['data']['approval']['id']);
    }

    private function activity(): array
    {
        return \DB::table('activity_logs')->where('subject_type', 'Approval')->pluck('action')->all();
    }

    public function test_mcp_draft_appears_in_the_list_with_a_nav_badge(): void
    {
        $approval = $this->queueWhatsApp();

        $this->assertSame('pending', $approval->status);
        $this->assertSame($this->client->id, $approval->client_id, 'client is taken from the task');
        $this->assertSame('claude-triage', $approval->created_by);
        $this->assertContains('created', $this->activity());

        $this->actingAs($this->admin)->get('/approvals')
            ->assertOk()
            ->assertSee('Reply to Universal Dairies re: bank statement')
            ->assertSee('Client asked which statement we need.')
            ->assertSee('Approve &amp; send', false)
            ->assertSee('notification-badge', false);
    }

    public function test_only_administrators_see_or_act_on_approvals(): void
    {
        $approval = $this->queueWhatsApp();

        $this->actingAs($this->staff)->get('/approvals')->assertForbidden();
        $this->actingAs($this->staff)->post("/approvals/{$approval->id}/approve")->assertForbidden();
        $this->assertSame('pending', $approval->fresh()->status);
    }

    public function test_mcp_cannot_approve_or_send(): void
    {
        $names = collect($this->postJson('/api/mcp/' . self::SECRET, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->json('result.tools'))->pluck('name');

        $this->assertTrue($names->contains('create_approval'));
        $this->assertTrue($names->contains('list_approvals'));
        $this->assertTrue($names->contains('get_approval'));
        $this->assertEmpty($names->filter(fn($n) => str_contains($n, 'approv') && !in_array($n, ['create_approval', 'list_approvals', 'get_approval'], true)));
    }

    public function test_approve_sends_on_whatsapp_and_comments_on_the_task(): void
    {
        Http::fake([self::SEND_URL => Http::response(['ok' => true, 'message_id' => 55])]);
        $approval = $this->queueWhatsApp();

        $this->actingAs($this->admin)->post("/approvals/{$approval->id}/approve")->assertRedirect();

        $approval->refresh();
        $this->assertSame('sent', $approval->status);
        $this->assertNotNull($approval->sent_at);
        $this->assertSame($this->admin->id, $approval->decided_by);

        Http::assertSent(fn(HttpRequest $r) => $r->url() === self::SEND_URL
            && $r->hasHeader('Authorization', 'Bearer test-key')
            && $r['number_id'] === 3 && $r['chat_id'] === 991
            && $r['text'] === 'Assalam o Alaikum, please share the bank statement.');

        $comment = Comment::where('commentable_type', Task::class)->where('commentable_id', $this->task->id)->first();
        $this->assertNotNull($comment);
        $this->assertStringContainsString('please share the bank statement', $comment->body);
        $this->assertSame(['created', 'approved', 'sent'], $this->activity());
    }

    public function test_edit_sends_the_edited_text(): void
    {
        Http::fake([self::SEND_URL => Http::response(['ok' => true])]);
        $approval = $this->queueWhatsApp();

        $this->actingAs($this->admin)->post("/approvals/{$approval->id}/edit", ['body' => 'Edited: send June to Nov statements.']);

        $approval->refresh();
        $this->assertSame('sent', $approval->status);
        $this->assertSame('Edited: send June to Nov statements.', $approval->final_body);
        Http::assertSent(fn(HttpRequest $r) => $r['text'] === 'Edited: send June to Nov statements.');
        $this->assertContains('edited_approved', $this->activity());
    }

    public function test_edit_status_is_kept_until_sent(): void
    {
        $approval = $this->queueWhatsApp();
        config(['services.deployed.send_url' => null]);

        $this->actingAs($this->admin)->post("/approvals/{$approval->id}/edit", ['body' => 'Changed text']);

        $approval->refresh();
        $this->assertSame('failed', $approval->status);
        $this->assertStringContainsString('DEPLOYED_SEND_URL', $approval->error);
        $this->assertSame('Changed text', $approval->final_body);

        config(['services.deployed.send_url' => self::SEND_URL]);
        Http::fake([self::SEND_URL => Http::response(['ok' => true])]);
        $this->actingAs($this->admin)->post("/approvals/{$approval->id}/retry");
        $this->assertSame('sent', $approval->fresh()->status);
        Http::assertSent(fn(HttpRequest $r) => $r['text'] === 'Changed text');
    }

    public function test_failure_is_saved_and_retry_sends(): void
    {
        Http::fakeSequence(self::SEND_URL)
            ->push(['error' => 'number disconnected'], 502)
            ->push(['ok' => true]);
        $approval = $this->queueWhatsApp();

        $this->actingAs($this->admin)->post("/approvals/{$approval->id}/approve");
        $approval->refresh();
        $this->assertSame('failed', $approval->status);
        $this->assertStringContainsString('HTTP 502', $approval->error);

        $this->actingAs($this->admin)->get('/approvals?status=failed')->assertSee('Retry')->assertSee('number disconnected');

        $this->actingAs($this->admin)->post("/approvals/{$approval->id}/retry");
        $approval->refresh();
        $this->assertSame('sent', $approval->status);
        $this->assertNull($approval->error);
        $this->assertSame(['created', 'approved', 'send_failed', 'retry', 'sent'], $this->activity());
    }

    public function test_reject_sends_nothing(): void
    {
        Http::fake();
        $approval = $this->queueWhatsApp();

        $this->actingAs($this->admin)->post("/approvals/{$approval->id}/reject", ['reason' => 'Wrong client']);

        $this->assertSame('rejected', $approval->fresh()->status);
        Http::assertNothingSent();
        $this->assertContains('rejected', $this->activity());
    }

    public function test_an_item_is_decided_once(): void
    {
        Http::fake([self::SEND_URL => Http::response(['ok' => true])]);
        $approval = $this->queueWhatsApp();

        $this->actingAs($this->admin)->post("/approvals/{$approval->id}/approve");
        $this->actingAs($this->admin)->post("/approvals/{$approval->id}/approve")->assertSessionHas('error');
        $this->actingAs($this->admin)->post("/approvals/{$approval->id}/reject")->assertSessionHas('error');

        Http::assertSentCount(1);
        $this->assertSame('sent', $approval->fresh()->status);
    }

    public function test_bulk_approve(): void
    {
        Http::fake([self::SEND_URL => Http::response(['ok' => true])]);
        $one = $this->queueWhatsApp('First');
        $two = $this->queueWhatsApp('Second');
        $three = $this->queueWhatsApp('Third');

        $this->actingAs($this->admin)->post('/approvals/bulk', ['ids' => [$one->id, $two->id]]);

        $this->assertSame('sent', $one->fresh()->status);
        $this->assertSame('sent', $two->fresh()->status);
        $this->assertSame('pending', $three->fresh()->status);
        Http::assertSentCount(2);
    }

    public function test_email_without_microsoft_stays_approved_for_outlook(): void
    {
        Http::fake();
        $r = $this->mcp('create_approval', [
            'kind'        => 'email',
            'title'       => 'Email reply',
            'draft_body'  => 'Dear Sir, please find attached.',
            'channel_ref' => ['outlook_draft_id' => 'AAMk-draft', 'to' => 'client@example.com', 'subject' => 'Re: notice'],
            'client_id'   => $this->client->id,
        ]);
        $approval = Approval::findOrFail($r['data']['approval']['id']);

        $this->actingAs($this->admin)->post("/approvals/{$approval->id}/approve");

        $approval->refresh();
        $this->assertSame('approved', $approval->status);
        $this->assertStringContainsString('Outlook Drafts', $approval->error);
        Http::assertNothingSent();

        $this->actingAs($this->admin)->get('/approvals?status=approved')->assertSee('Outlook Drafts')->assertSee('Mark sent');

        $this->actingAs($this->admin)->post("/approvals/{$approval->id}/mark-sent");
        $this->assertSame('sent', $approval->fresh()->status);
    }

    public function test_email_is_sent_through_graph(): void
    {
        \App\Models\MicrosoftEmailSettings::create([
            'user_id' => $this->admin->id, 'client_id' => 'x', 'client_secret' => 'x',
            'access_token' => 'graph-token', 'refresh_token' => 'r', 'token_expires_at' => now()->addHour(),
            'email_address' => 'office@example.com', 'fbr_sender_email' => 'no-reply@fbr.gov.pk',
        ]);
        Http::fake([
            'graph.microsoft.com/v1.0/me/messages/AAMk-draft' => Http::response(['id' => 'AAMk-draft']),
            'graph.microsoft.com/v1.0/me/messages/AAMk-draft/send' => Http::response(null, 202),
        ]);

        $r = $this->mcp('create_approval', [
            'kind' => 'email', 'title' => 'Email reply', 'draft_body' => 'Original',
            'channel_ref' => ['outlook_draft_id' => 'AAMk-draft'], 'client_id' => $this->client->id,
        ]);
        $id = $r['data']['approval']['id'];

        $this->actingAs($this->admin)->post("/approvals/{$id}/edit", ['body' => "Line one\nLine two"]);

        $this->assertSame('sent', Approval::find($id)->status);
        Http::assertSent(fn(HttpRequest $r) => $r->method() === 'PATCH' && str_contains($r['body']['content'], 'Line one<br />'));
        Http::assertSent(fn(HttpRequest $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/send') && $r->hasHeader('Authorization', 'Bearer graph-token'));
    }

    public function test_whatsapp_to_a_phone_number_keeps_the_chat_id_it_gets_back(): void
    {
        Http::fake([self::SEND_URL => Http::response(['chat_id' => 4321, 'number_id' => 7])]);
        $r = $this->mcp('create_approval', [
            'kind' => 'whatsapp_message', 'title' => 'New client', 'draft_body' => 'Hello',
            'channel_ref' => ['phone' => '0300-1234567'], 'client_id' => $this->client->id,
        ]);
        $this->assertSame(['phone' => '923001234567'], $r['data']['approval']['channel_ref']);

        $this->actingAs($this->admin)->post('/approvals/' . $r['data']['approval']['id'] . '/approve');

        Http::assertSent(fn(HttpRequest $req) => $req['phone'] === '923001234567' && !isset($req['chat_id']) && !isset($req['number_id']) && $req['text'] === 'Hello');
        $approval = Approval::find($r['data']['approval']['id']);
        $this->assertSame('sent', $approval->status);
        $this->assertSame(4321, $approval->channel_ref['chat_id']);
        $this->assertSame(7, $approval->channel_ref['number_id']);
    }

    public function test_mcp_validation_and_duplicates(): void
    {
        $noChat = $this->mcp('create_approval', ['kind' => 'whatsapp_message', 'title' => 'x', 'draft_body' => 'y', 'channel_ref' => ['number_id' => 3]]);
        $this->assertTrue($noChat['error']);

        $noDraft = $this->mcp('create_approval', ['kind' => 'email', 'title' => 'x', 'draft_body' => 'y', 'channel_ref' => ['to' => 'a@b.c']]);
        $this->assertTrue($noDraft['error']);

        $tooLong = $this->mcp('create_approval', ['kind' => 'whatsapp_message', 'title' => 'x', 'draft_body' => str_repeat('a', 4097), 'channel_ref' => ['chat_id' => 1]]);
        $this->assertTrue($tooLong['error']);

        $first = $this->queueWhatsApp('Same text');
        $again = $this->mcp('create_approval', [
            'kind' => 'whatsapp_message', 'title' => 'Again', 'draft_body' => 'Same text',
            'channel_ref' => ['number_id' => 3, 'chat_id' => 991], 'task_id' => $this->task->id,
        ]);
        $this->assertTrue($again['data']['duplicate']);
        $this->assertSame($first->id, $again['data']['approval']['id']);
        $this->assertSame(1, Approval::count());

        $list = $this->mcp('list_approvals', ['status' => 'pending']);
        $this->assertSame(1, $list['data']['total']);

        $one = $this->mcp('get_approval', ['id' => $first->id]);
        $this->assertSame('Same text', $one['data']['approval']['draft_body']);
    }
}
