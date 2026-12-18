<?php

namespace App\Observers;

use App\Models\Task;
use Illuminate\Support\Carbon;

/**
 * A recurring task, once completed, puts its next occurrence on the list —
 * whether it was completed in the app or through Claude.
 */
class RecurringTaskObserver
{
    private const STEP = ['monthly' => 1, 'quarterly' => 3, 'annual' => 12];

    public function updated(Task $task): void
    {
        if (!$task->wasChanged('status') || $task->status !== 'completed') {
            return;
        }

        $months = self::STEP[$task->recurrence ?? ''] ?? null;
        if (!$months) {
            return;
        }

        // Completing, reopening and completing again must not stack copies.
        if (Task::where('recurred_from', $task->id)->exists()) {
            return;
        }

        $base = $task->due_date ? Carbon::parse($task->due_date) : now();
        $next = $base->copy()->addMonthsNoOverflow($months);

        if ($task->recurrence_until && $next->gt($task->recurrence_until)) {
            return;
        }

        $copy = Task::create([
            'title'            => $task->title,
            'description'      => $task->description,
            'client_id'        => $task->client_id,
            'created_by'       => $task->created_by,
            'status'           => 'pending',
            'due_date'         => $next->toDateString(),
            'priority'         => $task->priority,
            'recurrence'       => $task->recurrence,
            'recurrence_until' => $task->recurrence_until,
            'recurred_from'    => $task->id,
            'link_type'        => $task->link_type,
            'link_id'          => $task->link_id,
        ]);

        $copy->assignedUsers()->attach($task->assignedUsers()->pluck('users.id'));
    }
}
