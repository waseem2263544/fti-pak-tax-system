<?php

namespace App\Support;

use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\WhtCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * The activity log: who changed what and when, in the app or through Claude.
 *
 * Model changes are picked up by ActivityObserver, so screens need no changes.
 * Bulk query updates bypass model events; callers that make them record a
 * summary with Activity::record() instead.
 *
 * Logging must never break the change being logged: every failure here is
 * swallowed and written to the Laravel log.
 */
class Activity
{
    /** 'app' for the web screens, 'claude' while serving the MCP connector. */
    public static string $via = 'app';

    /** Never stored: credentials, and noise. */
    private const REDACT = [
        'password', 'remember_token', 'fbr_username', 'fbr_password', 'it_pin_code',
        'kpra_username', 'kpra_password', 'kpra_pin', 'secp_password', 'secp_pin',
    ];
    private const SKIP = ['created_at', 'updated_at'];

    private static ?bool $ready = null;

    public static function record(string $action, string $subjectType, ?int $subjectId, ?int $clientId, ?string $summary, array $changes = []): void
    {
        if (!self::ready()) {
            return;
        }

        try {
            ActivityLog::create([
                'user_id'      => auth()->id(),
                'via'          => self::$via,
                'action'       => $action,
                'subject_type' => $subjectType,
                'subject_id'   => $subjectId,
                'client_id'    => $clientId,
                'summary'      => $summary ? mb_substr($summary, 0, 500) : null,
                'changes'      => $changes ?: null,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Activity log write failed', ['error' => $e->getMessage()]);
        }
    }

    public static function model(Model $m, string $action): void
    {
        $changes = [];

        if ($action === 'updated') {
            foreach ($m->getChanges() as $key => $new) {
                if (in_array($key, self::SKIP, true)) {
                    continue;
                }
                $changes[$key] = in_array($key, self::REDACT, true)
                    ? '[changed]'
                    : ['from' => self::short($m->getOriginal($key)), 'to' => self::short($new)];
            }
            if ($changes === []) {
                return;
            }
        } elseif ($action === 'created') {
            foreach ($m->getAttributes() as $key => $value) {
                if (!in_array($key, self::SKIP, true) && !in_array($key, self::REDACT, true) && $value !== null && $value !== '') {
                    $changes[$key] = self::short($value);
                }
            }
        }

        $type = class_basename($m);

        self::record($action, $type, $m->getKey(), self::clientOf($m), self::label($m, $type), $changes);
    }

    private static function clientOf(Model $m): ?int
    {
        if ($m instanceof Client) {
            return $m->id;
        }
        if ($m->client_id ?? null) {
            return (int) $m->client_id;
        }
        if ($m->wht_company_id ?? null) {
            static $agents = [];
            return $agents[$m->wht_company_id] ??= WhtCompany::whereKey($m->wht_company_id)->value('client_id');
        }
        if ($m->proceeding_id ?? null) {
            return \App\Models\Proceeding::whereKey($m->proceeding_id)->value('client_id');
        }

        return null;
    }

    private static function label(Model $m, string $type): string
    {
        $name = $m->title ?? $m->name ?? $m->reference ?? ($m->file_no ? "File {$m->file_no}" : null)
            ?? $m->original_name ?? $m->subject ?? null;

        return trim($type . ' #' . $m->getKey() . ($name ? " — {$name}" : ''));
    }

    private static function short(mixed $v): mixed
    {
        if ($v instanceof \DateTimeInterface) {
            return $v->format('Y-m-d H:i');
        }
        if (is_array($v)) {
            $v = json_encode($v, JSON_UNESCAPED_UNICODE);
        }

        return is_string($v) && mb_strlen($v) > 300 ? mb_substr($v, 0, 300) . '…' : $v;
    }

    private static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = Schema::hasTable('activity_logs');
            } catch (\Throwable) {
                self::$ready = false;
            }
        }

        return self::$ready;
    }
}
