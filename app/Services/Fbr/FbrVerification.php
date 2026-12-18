<?php

namespace App\Services\Fbr;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Read-only lookups against FBR's IRIS Online Verification API.
 * Used by the scheduled CPR and ATL jobs. Never stores identifiers it is given.
 */
class FbrVerification
{
    private const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    /** CPR for a PSID: ['cpr_no' => ..., 'paid_on' => Carbon|null] or null when unpaid / not found. */
    public function cprForPsid(string $psid): ?array
    {
        $fields = $this->fields($this->call(1010, 5, trim($psid), 'PSID'));

        $cpr = $this->field($fields, 'cpr');
        if (!$cpr) {
            return null;
        }

        return ['cpr_no' => $cpr, 'paid_on' => $this->parseDate($this->field($fields, 'payment date'))];
    }

    /**
     * Income tax ATL status for a CNIC (13 digits) or NTN (7–8 digits).
     * Returns active | inactive | no_record | unknown.
     */
    public function incomeTaxAtl(string $id): string
    {
        $digits = preg_replace('/\D/', '', $id);

        if (strlen($digits) === 13) {
            $type = 'CNIC';
        } elseif (in_array(strlen($digits), [7, 8], true)) {
            $type = 'NTN';
            $digits = substr($digits, 0, 7);
        } else {
            throw new RuntimeException('Not a CNIC or NTN.');
        }

        $raw = $this->call(1004, 4, $digits, $type, $this->fbrDate(now()));
        $fields = $this->fields($raw);
        $status = strtolower((string) $this->field($fields, 'status'));
        $blob = strtolower(is_string($raw) ? $raw : json_encode($raw));

        return match (true) {
            str_contains($status, 'in-active') || str_contains($status, 'inactive') => 'inactive',
            str_contains($status, 'active') => 'active',
            str_contains($blob, 'no record') || str_contains($blob, 'not found') => 'no_record',
            default => 'unknown',
        };
    }

    // ------------------------------------------------------------------ internals

    private function call(int $protocol, int $output, string $identifier, string $type, string $date = ''): mixed
    {
        $body = [
            'protocolId'     => (string) $protocol,
            'outputType'     => (string) $output,
            'identifier'     => $identifier,
            'identifierType' => $type,
            'date'           => $date,
        ];

        $res = Http::timeout(45)->withToken($this->token())->post(config('fbr.verify_endpoint'), $body);

        if (in_array($res->status(), [401, 403], true)) {
            Cache::forget('fbr.verify_token');
            $res = Http::timeout(45)->withToken($this->token())->post(config('fbr.verify_endpoint'), $body);
        }

        if (!$res->successful()) {
            throw new RuntimeException("FBR returned HTTP {$res->status()}.");
        }

        $body = $res->body();

        // Some protocols answer in SOAP XML with the HTML escaped inside <Response>.
        if (str_starts_with(ltrim($body), '<?xml') || str_contains($body, '<soapenv:')) {
            return preg_match('#<Response>(.*?)</Response>#is', $body, $m) ? $m[1] : $body;
        }

        $json = $res->json();
        $payload = is_array($json) && array_key_exists('response', $json) ? $json['response'] : ($json ?? $body);

        if (is_string($payload) && ($decoded = json_decode($payload, true)) !== null) {
            $payload = $decoded;
        }

        return $payload;
    }

    private function token(): string
    {
        return Cache::remember('fbr.verify_token', now()->addHours(6), function () {
            $key = Http::timeout(20)->get(config('fbr.token_url'))->json('key');

            if (!$key) {
                throw new RuntimeException('Could not get the FBR verification key from ' . config('fbr.token_url'));
            }

            return $key;
        });
    }

    /** Flatten FBR's Title/Value pairs (JSON or HTML table) into label => value. */
    private function fields(mixed $payload): array
    {
        $out = [];

        $walk = function ($node) use (&$walk, &$out) {
            if (is_array($node)) {
                $lower = array_change_key_case($node, CASE_LOWER);
                if (isset($lower['title']) && array_key_exists('value', $lower) && !is_array($lower['value'])) {
                    $out[$this->label($lower['title'])] = trim((string) $lower['value']);
                    return;
                }
                foreach ($node as $v) {
                    $walk($v);
                }
            } elseif (is_string($node) && str_contains(html_entity_decode($node), '<')) {
                $html = html_entity_decode(html_entity_decode($node, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $html = str_replace("\u{00A0}", ' ', $html);

                // <p><b>Filing Status:</b> Active</p> style answers (ATL, profile)
                foreach (preg_split('#</(?:p|div|li)\s*>#i', preg_replace('#<table\b.*?</table>#is', ' ', $html)) as $part) {
                    $line = trim(preg_replace('/\s+/u', ' ', strip_tags($part)));
                    if (preg_match('/^([^:]{1,60}):\s*(.+)$/u', $line, $m)) {
                        $out[$this->label($m[1])] ??= trim($m[2]);
                    }
                }

                preg_match_all('#<tr\b.*?</tr>#is', $html, $rows);
                foreach ($rows[0] as $row) {
                    preg_match_all('#<t[hd]\b[^>]*>(.*?)</t[hd]>#is', $row, $cells);
                    $cells = array_map(fn($c) => trim(preg_replace('/\s+/', ' ', strip_tags($c))), $cells[1]);
                    if (count($cells) >= 2) {
                        $out[$this->label($cells[0])] = trim(implode(' ', array_slice($cells, 1)));
                    }
                }
            }
        };

        $walk($payload);

        return $out;
    }

    private function label(string $s): string
    {
        return strtolower(trim(rtrim(trim($s), ':')));
    }

    private function field(array $fields, string $needle): ?string
    {
        foreach ($fields as $label => $value) {
            if (str_contains($label, $needle) && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    private function parseDate(?string $s): ?Carbon
    {
        if (!$s) {
            return null;
        }

        foreach (['d-M-y', 'd-M-Y', 'd/m/Y', 'Y-m-d'] as $fmt) {
            try {
                return Carbon::createFromFormat($fmt, ucfirst(strtolower($s)))->startOfDay();
            } catch (\Throwable) {
            }
        }

        return null;
    }

    private function fbrDate(Carbon $d): string
    {
        return sprintf('%02d,%s,%d', $d->day, self::MONTHS[$d->month - 1], $d->year);
    }
}
