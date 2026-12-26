<?php

namespace App\Registry\Ax;

use App\Enums\AxTaskStatus;
use App\Models\AxTask;
use App\Models\User;
use App\Support\Audit;
use Carbon\CarbonInterface;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Log;

/**
 * Manual work is only as good as the person remembering it, so an .ax task that stays open past its due time
 * reminds staff, and keeps reminding at a fixed interval until it is reported. Admin-facing: English only.
 */
class AxReminders
{
    public function __construct(private readonly AxTaskInstructions $instructions) {}

    /**
     * @return array{overdue: int, reminded: int}
     */
    public function run(): array
    {
        $repeat = now()->subHours(config()->integer('northname.ax.reminder_every_hours'));

        $overdue = AxTask::query()
            ->whereIn('status', [AxTaskStatus::Open->value, AxTaskStatus::InProgress->value])
            ->where('due_at', '<=', now())
            ->with('registryOperation.domain')
            ->orderBy('due_at')
            ->get();

        $due = $overdue->filter(function (AxTask $task) use ($repeat): bool {
            $reminded = $task->getAttribute('reminded_at');

            return ! $reminded instanceof CarbonInterface || $reminded->lt($repeat);
        });

        if ($due->isEmpty()) {
            return ['overdue' => $overdue->count(), 'reminded' => 0];
        }

        $titles = $due->take(5)->map(fn (AxTask $task): string => $this->instructions->title($task))->all();
        $summary = implode('; ', $titles).($due->count() > 5 ? '; …' : '');

        Log::warning('.ax tasks are waiting.', ['overdue' => $due->count()]);
        Audit::record('ax_task.overdue', null, ['tasks' => $due->pluck('id')->all()]);

        $staff = User::query()->where('is_staff', true)->get();

        if ($staff->isNotEmpty()) {
            Notification::make()
                ->warning()
                ->title($due->count() === 1 ? 'An .ax task is waiting' : $due->count().' .ax tasks are waiting')
                ->body($summary)
                ->sendToDatabase($staff);
        }

        AxTask::query()->whereIn('id', $due->pluck('id'))->update(['reminded_at' => now()]);

        return ['overdue' => $overdue->count(), 'reminded' => $due->count()];
    }
}
