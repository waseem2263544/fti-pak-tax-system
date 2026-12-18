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
    protected const CLIENT_FIELDS = ['id', 'name', 'email', 'contact_no', 'status', 'notes', 'folder_link'];

    private const STAGE_MINUTES = 30;

    /** @return array<string, array{description: string, properties?: array, required?: array, handler: callable}> */
    abstract public function tools(): array;

    // ── errors ───────────────────────────────────────────────────────────────

    protected function fail(string $message): never
    {
        throw new \RuntimeException($message, -32602);
    }

    // ── lookups ──────────────────────────────────────────────────────────────

    /** A client by id or part of its name. Ambiguous names are refused, not guessed. */
    protected function client(mixed $key): Client
    {
        $key = trim((string) $key);

        if ($key === '') {
            $this->fail('A client is required — give its id or name. Use find_clients to look it up.');
        }

        if (ctype_digit($key)) {
            return Client::find($key) ?? $this->fail("No client with id {$key}.");
        }

        $exact = Client::where('name', $key)->get();
        if ($exact->count() === 1) {
            return $exact->first();
        }

        $like = Client::where('name', 'like', "%{$key}%")->orderBy('name')->limit(6)->get();

        if ($like->count() === 1) {
            return $like->first();
        }

        if ($like->isEmpty()) {
            $this->fail("No client matches '{$key}'. Use find_clients to search.");
        }

        $names = $like->map(fn($c) => "{$c->id}: {$c->name}")->implode('; ');
        $this->fail("'{$key}' matches several clients ({$names}). Pass the id instead.");
    }

    protected function optionalClient(mixed $key): ?Client
    {
        return trim((string) $key) === '' ? null : $this->client($key);
    }

    /** A team member by id, email or part of their name. */
    protected function user(mixed $key): User
    {
        $key = trim((string) $key);

        $user = match (true) {
            ctype_digit($key)          => User::find($key),
            str_contains($key, '@')    => User::where('email', $key)->first(),
            default                    => User::where('name', 'like', "%{$key}%")->first(),
        };

        return $user ?? $this->fail("No team member matches '{$key}'. Use list_users to see them.");
    }

    protected function optionalUser(mixed $key): ?User
    {
        return trim((string) $key) === '' ? null : $this->user($key);
    }

    /**
     * Whom the app records as having done what Claude does: created_by on a
     * task, the author of a comment. Set FTI_MCP_ACTOR_EMAIL; otherwise the
     * first administrator.
     */
    protected function actor(): User
    {
        static $actor;

        if ($actor) {
            return $actor;
        }

        $email = (string) config('services.wht_mcp.actor_email', '');

        $actor = ($email !== '' ? User::where('email', $email)->first() : null)
            ?? User::whereHas('roles', fn($q) => $q->where('name', 'admin'))->orderBy('id')->first()
            ?? User::orderBy('id')->first();

        return $actor ?? $this->fail('No user exists to record this against.');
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
