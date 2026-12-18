<?php

namespace App\Console\Commands;

use App\Models\Notification;
use App\Models\User;
use App\Models\WhtChallan;
use App\Models\WhtCompany;
use App\Models\WhtPurchase;
use App\Models\WhtSalary;
use App\Services\Fbr\FbrVerification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Finds every PSID in the WHT module that has no CPR yet, asks FBR whether it
 * has been paid, and records the CPR and payment date on all its entries.
 * Unpaid PSIDs are left alone and tried again on the next run.
 */
class FetchWhtCprs extends Command
{
    protected $signature = 'wht:fetch-cprs {--agent= : Only this agent (id)} {--dry-run : Look up, but change nothing}';
    protected $description = 'Fetch CPRs from FBR for every paid PSID that has none recorded';

    public function handle(FbrVerification $fbr): int
    {
        $dry = (bool) $this->option('dry-run');
        $agents = WhtCompany::where('is_active', true)
            ->when($this->option('agent'), fn($q, $id) => $q->whereKey($id))
            ->get()->keyBy('id');

        $pending = collect([WhtPurchase::class, WhtSalary::class])
            ->flatMap(fn($model) => $model::query()
                ->whereIn('wht_company_id', $agents->keys())
                ->whereNotNull('psid_no')->where('psid_no', '!=', '')
                ->where(fn($q) => $q->whereNull('cpr_no')->orWhere('cpr_no', ''))
                ->distinct()->get(['wht_company_id', 'psid_no'])
                ->map(fn($r) => $r->wht_company_id . '|' . trim($r->psid_no)))
            ->unique()->values();

        $this->info("{$pending->count()} PSIDs without a CPR.");

        $found = [];
        $failed = 0;

        foreach ($pending as $key) {
            [$agentId, $psid] = explode('|', $key, 2);

            try {
                $hit = $fbr->cprForPsid($psid);
            } catch (\Throwable $e) {
                $failed++;
                Log::warning("CPR lookup failed for PSID {$psid}: {$e->getMessage()}");
                continue;
            } finally {
                usleep(config('fbr.throttle_ms') * 1000);
            }

            if (!$hit) {
                continue; // not paid yet
            }

            $entries = 0;
            if (!$dry) {
                $update = ['cpr_no' => $hit['cpr_no'], 'cpr_date' => $hit['paid_on']?->toDateString(), 'updated_at' => now()];

                foreach ([WhtPurchase::class, WhtSalary::class] as $model) {
                    $entries += $model::where('wht_company_id', $agentId)->where('psid_no', $psid)
                        ->where(fn($q) => $q->whereNull('cpr_no')->orWhere('cpr_no', ''))
                        ->update($update);
                }

                WhtChallan::where('wht_company_id', $agentId)->where('psid_no', $psid)
                    ->where(fn($q) => $q->whereNull('cpr_no')->orWhere('cpr_no', ''))
                    ->update(['cpr_no' => $hit['cpr_no'], 'paid_on' => $hit['paid_on']?->toDateString(), 'updated_at' => now()]);
            }

            $found[] = sprintf('%s: PSID %s → CPR %s (%s)%s',
                $agents[$agentId]->name ?? "Agent {$agentId}", $psid, $hit['cpr_no'],
                $hit['paid_on']?->format('d-M-Y') ?? 'date not given',
                $dry ? '' : ", {$entries} entries");

            $this->line(end($found));
        }

        $this->info(count($found) . " CPRs found, {$failed} lookups failed" . ($dry ? ' (dry run, nothing saved)' : '') . '.');

        if (!$dry && ($found || $failed >= 5)) {
            $this->notifyAdmins($found, $failed);
        }

        return self::SUCCESS;
    }

    private function notifyAdmins(array $found, int $failed): void
    {
        $message = $found ? implode("\n", $found) : '';
        if ($failed) {
            $message .= ($message ? "\n\n" : '') . "{$failed} PSID lookups failed and will be retried on the next run.";
        }

        User::whereHas('roles', fn($q) => $q->where('name', 'admin'))->get()
            ->each(fn($admin) => Notification::create([
                'user_id'  => $admin->id,
                'title'    => count($found) . ' CPRs recorded automatically',
                'message'  => $message,
                'type'     => 'general',
                'priority' => $failed && !$found ? 'high' : 'medium',
            ]));
    }
}
