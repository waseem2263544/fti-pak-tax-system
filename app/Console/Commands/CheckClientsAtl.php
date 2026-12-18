<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Models\Notification;
use App\Models\Task;
use App\Models\User;
use App\Services\Fbr\FbrVerification;
use Illuminate\Console\Command;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Checks every active client's income tax ATL status with FBR, stores it on
 * the client, and opens a task for each client who has dropped off the ATL.
 */
class CheckClientsAtl extends Command
{
    protected $signature = 'clients:check-atl {--client= : Only this client (id)} {--dry-run : Check, but change nothing}';
    protected $description = 'Check all active clients against FBR\'s Active Taxpayers List';

    public function handle(FbrVerification $fbr): int
    {
        $dry = (bool) $this->option('dry-run');
        if (!$dry) {
            $this->ensureColumns();
        }

        $clients = Client::query()
            ->where('is_active', true)->whereNull('archived_at')->whereNull('merged_into')
            ->when($this->option('client'), fn($q, $id) => $q->whereKey($id))
            ->get();

        $admin = User::whereHas('roles', fn($q) => $q->where('name', 'admin'))->first();
        $counts = ['active' => 0, 'inactive' => 0, 'no_record' => 0, 'unknown' => 0, 'no_id' => 0, 'failed' => 0];
        $newlyInactive = [];

        foreach ($clients as $client) {
            $id = $this->identifier($client);
            if (!$id) {
                $counts['no_id']++;
                continue;
            }

            try {
                $status = $fbr->incomeTaxAtl($id);
            } catch (\Throwable $e) {
                $counts['failed']++;
                Log::warning("ATL check failed for client {$client->id}: {$e->getMessage()}");
                continue;
            } finally {
                usleep(config('fbr.throttle_ms') * 1000);
            }

            $counts[$status]++;
            $previous = $client->atl_status ?? null;

            if ($status === 'inactive' && $previous !== 'inactive') {
                $newlyInactive[] = $client;
                $this->line("Inactive: {$client->name}" . ($previous ? " (was {$previous})" : ''));
            }

            if (!$dry && $status !== 'unknown') {
                $client->forceFill(['atl_status' => $status, 'atl_checked_at' => now()])->saveQuietly();
            }
        }

        if (!$dry) {
            foreach ($newlyInactive as $client) {
                $this->openTask($client, $admin);
            }
        }

        $summary = collect($counts)->filter()->map(fn($n, $k) => str_replace('_', ' ', $k) . ": {$n}")->implode(', ');
        $this->info("Checked {$clients->count()} clients. {$summary}" . ($dry ? ' (dry run, nothing saved)' : ''));

        if (!$dry && $admin) {
            Notification::create([
                'user_id'  => $admin->id,
                'title'    => 'Weekly ATL check: ' . count($newlyInactive) . ' newly inactive',
                'message'  => $summary . ($newlyInactive
                    ? "\n\nNewly inactive:\n" . collect($newlyInactive)->pluck('name')->implode("\n")
                    : ''),
                'type'     => 'general',
                'priority' => $newlyInactive ? 'high' : 'low',
            ]);
        }

        return self::SUCCESS;
    }

    /** CNIC for individuals, else NTN. */
    private function identifier(Client $client): ?string
    {
        foreach ([$client->cnic, $client->ntn] as $raw) {
            $digits = preg_replace('/\D/', '', (string) $raw);
            if (in_array(strlen($digits), [7, 8, 13], true)) {
                return $digits;
            }
        }

        return null;
    }

    private function openTask(Client $client, ?User $admin): void
    {
        $title = "ATL inactive: {$client->name}";

        $open = Task::where('client_id', $client->id)->where('title', $title)
            ->whereIn('status', ['pending', 'in_progress', 'overdue'])->exists();
        if ($open) {
            return;
        }

        $task = Task::create([
            'title'       => $title,
            'description' => "FBR's weekly ATL check shows {$client->name} as In-Active for income tax. "
                . 'Check whether a return is pending or the surcharge needs paying, and contact the client.',
            'client_id'   => $client->id,
            'created_by'  => $admin?->id,
            'status'      => 'pending',
            'due_date'    => now()->addDays(7)->toDateString(),
            'priority'    => 2,
        ]);

        $assignee = $client->assigned_to ?: $admin?->id;
        if ($assignee) {
            $task->assignedUsers()->syncWithoutDetaching([$assignee]);
        }
    }

    private function ensureColumns(): void
    {
        if (Schema::hasColumn('clients', 'atl_status')) {
            return;
        }

        Schema::table('clients', function (Blueprint $t) {
            $t->string('atl_status', 20)->nullable();
            $t->timestamp('atl_checked_at')->nullable();
        });
    }
}
