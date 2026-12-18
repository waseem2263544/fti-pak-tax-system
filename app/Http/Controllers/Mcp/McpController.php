<?php

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Controller;
use App\Mcp\Actor;
use App\Mcp\Toolset;
use App\Mcp\Toolsets\ClientToolset;
use App\Mcp\Toolsets\ApprovalToolset;
use App\Mcp\Toolsets\ComplianceToolset;
use App\Mcp\Toolsets\DocumentToolset;
use App\Mcp\Toolsets\OfficeToolset;
use App\Mcp\Toolsets\WhtToolset;
use App\Mcp\Toolsets\WorkToolset;
use App\Support\Activity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * MCP connector, so Claude in the claude.ai app can work with FTI Pak directly.
 *
 * Speaks JSON-RPC 2.0 over a single POST endpoint, which is what the Streamable
 * HTTP transport needs for a server that never initiates messages of its own.
 *
 * The tools themselves live in App\Mcp\Toolsets, one class per area of the app.
 * This class only authenticates, lists and dispatches.
 *
 * Tool failures come back as a result with isError set, not a JSON-RPC error,
 * so Claude sees the message and can correct itself (ask the user, pass an id).
 */
class McpController extends Controller
{
    private const PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];

    /** @var Toolset[] */
    private array $toolsets;

    public function __construct(
        WhtToolset $wht,
        ClientToolset $clients,
        WorkToolset $work,
        ComplianceToolset $compliance,
        OfficeToolset $office,
        DocumentToolset $documents,
        ApprovalToolset $approvals,
    ) {
        $this->toolsets = [$clients, $work, $compliance, $documents, $approvals, $wht, $office];
    }

    public function handle(Request $request, string $secret)
    {
        $expected = (string) config('services.wht_mcp.secret', '');

        // Unset means the connector is off. 404 rather than 401, so probing
        // cannot confirm the endpoint exists.
        if ($expected === '' || !hash_equals($expected, $secret)) {
            abort(404);
        }

        // Everything done through the connector is done as the actor and
        // logged as "via Claude", so screens and the activity log name them.
        Activity::$via = 'claude';
        if ($actor = Actor::user()) {
            Auth::setUser($actor);
        }

        $body = $request->json()->all();

        // A batch arrives as a list of messages.
        if (array_is_list($body) && $body !== []) {
            $responses = array_values(array_filter(array_map(fn($m) => is_array($m) ? $this->dispatch($m) : null, $body)));

            return $responses ? response()->json($responses) : response()->noContent(202);
        }

        $response = $this->dispatch($body);

        // Notifications get no reply.
        return $response ? response()->json($response) : response()->noContent(202);
    }

    private function dispatch(array $message): ?array
    {
        $id = $message['id'] ?? null;
        $method = $message['method'] ?? '';
        $params = $message['params'] ?? [];

        // No id means a notification: act, but stay silent.
        if ($id === null) {
            return null;
        }

        try {
            $result = match ($method) {
                'initialize' => $this->initialize($params),
                'ping'       => (object) [],
                'tools/list' => ['tools' => $this->listTools()],
                'tools/call' => $this->callTool($params),
                default      => throw new \RuntimeException("Unknown method: {$method}", -32601),
            };

            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
        } catch (\Throwable $e) {
            $code = $e->getCode();

            return [
                'jsonrpc' => '2.0',
                'id'      => $id,
                'error'   => [
                    'code'    => is_int($code) && $code < 0 ? $code : -32603,
                    'message' => $e->getMessage(),
                ],
            ];
        }
    }

    private function initialize(array $params): array
    {
        $asked = $params['protocolVersion'] ?? null;

        return [
            'protocolVersion' => in_array($asked, self::PROTOCOL_VERSIONS, true) ? $asked : self::PROTOCOL_VERSIONS[0],
            'capabilities'    => ['tools' => (object) []],
            'serverInfo'      => ['name' => 'fti-pak', 'version' => '3.0.0'],
            'instructions'    => implode(' ', [
                'FTI Pak practice-management app for Fair Tax: clients, tasks, processes, proceedings,',
                'FBR notices, the income tax return tracker and workings, the file and letter registers,',
                'the blog, and the withholding tax (WHT) module.',
                'Look things up by id where you have one; a name that matches several records is refused rather than guessed.',
                'WHT: never calculate tax yourself — send the payment rows and this server computes every rate and amount.',
                'Importing is two steps: preview_import returns a token and a summary; show that summary to the user',
                'and call commit_import with the token only after they agree. Deleting entries works the same way.',
                'Deleting, merging and bulk changes are two steps too: a preview_… tool returns a token, confirm_… needs it.',
                'Anything meant for a client (WhatsApp reply, email, letter) goes through create_approval; only a person can approve and send it in the app, and no tool can.',
                'Clients, agents, parties and team members are matched by id or exact name only; a near miss returns candidates to ask the user about.',
                'List tools are paged: pass next_offset back as offset for the next page.',
                'Portal passwords, PINs and credentials (IRIS, KPRA, PRA, SECP, bank) are never available here, and nothing is ever filed or submitted to FBR or any portal.',
            ]),
        ];
    }

    private function listTools(): array
    {
        $out = [];

        foreach ($this->definitions() as $name => $def) {
            $schema = ['type' => 'object', 'properties' => (object) ($def['properties'] ?? [])];
            if (!empty($def['required'])) {
                $schema['required'] = $def['required'];
            }

            $out[] = ['name' => $name, 'description' => $def['description'], 'inputSchema' => $schema];
        }

        return $out;
    }

    private function callTool(array $params): array
    {
        $name = (string) ($params['name'] ?? '');
        $args = $params['arguments'] ?? [];
        $def = $this->definitions()[$name] ?? null;

        if (!$def) {
            throw new \RuntimeException("Unknown tool: {$name}", -32602);
        }

        try {
            $payload = ($def['handler'])(is_array($args) ? $args : []);
        } catch (\Throwable $e) {
            // Our own refusals: show them to Claude so it can fix the call.
            // Anything else (a database error, say) is logged, not echoed: its
            // message can carry SQL and column names.
            if ($e instanceof \RuntimeException && $e->getCode() === -32602) {
                return $this->content(['error' => $e->getMessage()], true);
            }

            Log::error('MCP tool failed', ['tool' => $name, 'error' => $e->getMessage()]);

            return $this->content(['error' => "{$name} failed on the server. Nothing further was changed by this call."], true);
        }

        return $this->content($payload);
    }

    private function content(mixed $payload, bool $isError = false): array
    {
        $out = [
            'content' => [[
                'type' => 'text',
                'text' => json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]],
        ];

        return $isError ? $out + ['isError' => true] : $out;
    }

    private function definitions(): array
    {
        static $defs;

        if ($defs === null) {
            $defs = [];
            foreach ($this->toolsets as $set) {
                foreach ($set->tools() as $name => $def) {
                    if (isset($defs[$name])) {
                        throw new \LogicException("Two toolsets define the MCP tool {$name}.");
                    }
                    $defs[$name] = $def;
                }
            }
        }

        return $defs;
    }
}
