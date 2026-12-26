<?php

namespace App\Registry\Ax;

use App\Enums\AxTaskStatus;
use App\Models\AxTask;
use App\Models\RegistryOperation;
use App\Registry\RegistryError;
use App\Settings\Groups\RegistrySettings;
use App\Support\Audit;

/**
 * Turns a registry operation into work for a person. One task per operation: asking again (a repeated attempt, or
 * staff pressing "Retry now") finds the open task instead of making a second one.
 */
class AxTaskQueue
{
    /**
     * Park the operation and hand it to staff.
     */
    public function park(RegistryOperation $operation): never
    {
        $task = $this->open($operation);

        throw RegistryError::waiting(
            RegistryError::MANUAL_TASK_OPEN,
            sprintf(
                '.ax has no API: task #%d is waiting in Admin → Registry → .ax tasks. Do it at %s, then report the result there.',
                $task->id,
                config()->string('northname.ax.portal_url'),
            ),
        );
    }

    public function open(RegistryOperation $operation): AxTask
    {
        $existing = AxTask::query()->where('registry_operation_id', $operation->id)->first();

        if ($existing !== null) {
            return $existing;
        }

        $task = AxTask::create([
            'registry_operation_id' => $operation->id,
            'status' => AxTaskStatus::Open,
            // Staff set this in Admin → Settings → Registries.
            'due_at' => now()->addHours(app(RegistrySettings::class)->axTaskDueHours()),
        ]);

        Audit::record('ax_task.opened', null, [
            'task' => $task->id,
            'operation' => $operation->uuid,
            'type' => $operation->type->value,
            'domain' => $operation->domain?->name,
        ], $operation->domain?->account_id);

        return $task;
    }

    /**
     * Close the task of an operation that ended elsewhere (cancelled by staff, or finished another way), so the
     * queue never shows work nobody should do any more.
     */
    public function closeFor(RegistryOperation $operation, AxTaskStatus $status, string $reason): void
    {
        $task = AxTask::query()->where('registry_operation_id', $operation->id)->first();

        if ($task === null || ! $task->isOpen()) {
            return;
        }

        $result = $task->getAttribute('result');

        $task->update([
            'status' => $status,
            'result' => (is_array($result) ? $result : []) + ['closed' => $reason],
            'completed_at' => now(),
        ]);
    }
}
