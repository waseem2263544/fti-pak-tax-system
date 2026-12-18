<?php

namespace App\Jobs;

use App\Models\Approval;
use App\Services\Approvals\ApprovalSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Sends one approved item. Dispatched after the response (see
 * ApprovalController), so the phone gets its page back at once and sending
 * does not depend on a queue worker, which the cPanel host does not run.
 */
class SendApproval implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public int $approvalId)
    {
    }

    public function handle(ApprovalSender $sender): void
    {
        if ($approval = Approval::find($this->approvalId)) {
            $sender->send($approval);
        }
    }
}
