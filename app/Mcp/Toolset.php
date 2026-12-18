<?php

namespace App\Mcp;

use App\Models\Client;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * One module's worth of MCP tools.
 *
 * tools() returns name => [description, properties, required, handler]. The
 * controller turns that into the tools/list schema and routes tools/call to the
 * handler, so a module only has to say what its tools are and what they do.
 *
 * What a toolset must never do: hand out a client's portal passwords or PINs.
 * Those live on the clients table next to everything else, so every client
 * payload here is built from an explicit field list, never toArray().
 */
abstract class Toolset
{
    /** Fields of a client that are safe to send to Claude. */
    protected const CLIENT_FIELDS = [
        'id', 'name', 'status', 'email', 'contact_no', 'whatsapp', 'contact_person', 'ntn', 'strn', 'cnic',
        'address', 'city', 'rto', 'fee', 'client_since', 'assigned_to', 'is_active', 'archived_at',
        'merged_into', 'notes', 'folder_link',
    ];

    private const STAGE_MINUTES = 30;

    /** @return array<string, array{description: string, properties?: array, required?: array, handler: callable}> */
    abstract public function tools(): array;

    // ── errors ───────────────────────────────────────────────────────────────

    protected function fail(string $message): never
    {
        throw new \RuntimeException($message, -32602);
    }

    // ── lookups ──────────────────────────────────────────────────────────────

    /**
     * A client by id or exact name (case and spacing ignored). A partial name
     * is never guessed: the error lists the close matches so Claude can ask.
     */
    protected function client(mixed $key): Client
    {
        $key = trim((string) $key);

        if ($key === '') {
            $this->fail('A client is required — give its id or exact name. Use find_clients to look it up.');
        }

        if (ctype_digit($key)) {
            return Client::find($key) ?? $this->fail("No client with id {$key}.");
        }

        $norm = mb_strtolower(preg_replace('/\s+/', ' ', $key));
        $exact = Client::whereRaw('LOWER(TRIM(name)) = ?', [$norm])->get();

        if ($exact->count() === 1) {
            return $exact->first();
        }

        if ($exact->count() > 1) {
            $this->fail("Several clients are named '{$key}' (" . $exact->map(fn($c) => "id {$c->id}")->implode(', ') . '). Pass the id.');
        }

        $close = Client::where('name', 'like', '%' . $key . '%')->orderBy('name')->limit(8)->get();

        $this->fail($close->isEmpty()
            ? "No client named '{$key}'. Use find_clients to search."
            : "No client is named exactly '{$key}'. Close matches: " . $close->map(fn($c) => "{$c->id}: {$c->name}")->implode('; ') . '. Pass the id of the right one.');
    }

    protected function optionalClient(mixed $key): ?Client
    {
        return trim((string) $key) === '' ? null : $this->client($key);
    }

    /** A team member by id, email or exact name. */
    protected function user(mixed $key): User
    {
        $key = trim((string) $key);

        $found = match (true) {
            $key === ''             => collect(),
            ctype_digit($key)       => User::whereKey($key)->get(),
            str_contains($key, '@') => User::where('email', $key)->get(),
            default                 => User::whereRaw('LOWER(name) = ?', [mb_strtolower($key)])->get(),
        };

        if ($found->count() === 1) {
            return $found->first();
        }

        $close = User::where('name', 'like', "%{$key}%")->limit(6)->get();
        $this->fail(($found->count() > 1 ? "Several team members are named '{$key}'." : "No team member is named exactly '{$key}'.")
            . ($close->isNotEmpty() ? ' Candidates: ' . $close->map(fn($u) => "{$u->id}: {$u->name}")->implode('; ') . '.' : ' Use list_users.'));
    }

    protected function optionalUser(mixed $key): ?User
    {
        return trim((string) $key) === '' ? null : $this->user($key);
    }

    /** Whom the app records as having done what Claude does. See Actor. */
    protected function actor(): User
    {
        return Actor::user() ?? $this->fail('No user exists to record this against.');
    }

    // ── values ───────────────────────────────────────────────────────────────

    protected function str(array $args, string $key): ?string
    {
        if (!array_key_exists($key, $args) || $args[$key] === null) {
            return null;
        }

        return trim((string) $args[$key]);
    }

    /** A date in d/m/Y or Y-m-d, returned as Y-m-d. Blank stays null. */
    protected function date(?string $v, string $what = 'date'): ?string
    {
        $v = trim((string) $v);

        if ($v === '') {
            return null;
        }

        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y'] as $format) {
            try {
                $d = Carbon::createFromFormat('!' . $format, $v);
                if ($d && $d->format($format) === $v) {
                    return $d->toDateString();
                }
            } catch (\Throwable) {
            }
        }

        $this->fail("Could not read '{$v}' as a {$what}. Use YYYY-MM-DD.");
    }

    protected function oneOf(?string $v, array $allowed, string $what): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }

        if (!in_array($v, $allowed, true)) {
            $this->fail("{$what} must be one of: " . implode(', ', $allowed) . '.');
        }

        return $v;
    }

    protected function limit(array $args, int $default = 50, int $max = 500): int
    {
        return max(1, min($max, (int) ($args['limit'] ?? $default)));
    }

    /**
     * One page of a query: total, offset, next_offset and the mapped rows.
     * Every list tool pages the same way.
     */
    protected function page($query, array $args, callable $map, int $default = 50, int $max = 500): array
    {
        $limit = $this->limit($args, $default, $max);
        $offset = max(0, (int) ($args['offset'] ?? 0));
        $total = (clone $query)->count();
        $rows = $query->skip($offset)->take($limit)->get()->map($map)->values();

        return [
            'total'       => $total,
            'offset'      => $offset,
            'returned'    => $rows->count(),
            'next_offset' => $offset + $rows->count() < $total ? $offset + $rows->count() : null,
            'items'       => $rows,
        ];
    }

    /** Schema for the two paging arguments every list tool takes. */
    protected function paging(int $default = 50): array
    {
        return [
            'limit'  => ['type' => 'integer', 'description' => "Page size, default {$default}."],
            'offset' => ['type' => 'integer', 'description' => 'Rows to skip; pass next_offset from the previous page.'],
        ];
    }

    protected function money(mixed $v, string $what): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        $n = str_replace([',', ' '], '', (string) $v);
        if (!is_numeric($n)) {
            $this->fail("{$what} must be a number.");
        }

        return round((float) $n, 2);
    }

    protected function clientSummary(?Client $c): ?array
    {
        return $c ? ['id' => $c->id, 'name' => $c->name] : null;
    }

    // ── two-step actions ─────────────────────────────────────────────────────

    /**
     * Park an action so it runs only when Claude comes back with the token,
     * after the user has seen what it will do.
     */
    protected function stage(string $action, array $payload): string
    {
        $token = Str::uuid()->toString();
        Cache::put("fti_mcp_stage:{$token}", ['action' => $action] + $payload, now()->addMinutes(self::STAGE_MINUTES));

        return $token;
    }

    /** Single-use: the token is spent before the action runs, so a retry cannot repeat it. */
    protected function unstage(?string $token, string $action): array
    {
        $key = 'fti_mcp_stage:' . trim((string) $token);
        $payload = $token ? Cache::get($key) : null;

        if (!$payload || ($payload['action'] ?? null) !== $action) {
            $this->fail('That confirmation token has expired, was already used, or belongs to a different action. Start again.');
        }

        Cache::forget($key);

        return $payload;
    }
}
