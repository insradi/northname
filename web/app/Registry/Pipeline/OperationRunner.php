<?php

namespace App\Registry\Pipeline;

use App\Enums\RegistryOperationStatus;
use App\Jobs\RunRegistryOperation;
use App\Models\RegistryOperation;
use App\Registry\BackendManager;
use App\Registry\RegistryError;
use App\Registry\RegistryErrorKind;
use App\Settings\MissingSettingException;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

class OperationRunner
{
    /** Wait before retry N (by attempt number); the last value repeats. */
    public const BACKOFF_SECONDS = [60, 300, 900, 1800, 3600, 7200];

    /** After this many attempts a temporary error goes to staff instead of another retry. */
    public const MAX_ATTEMPTS = 7;

    public function __construct(
        private readonly BackendManager $backends,
        private readonly OperationExecutor $executor,
        private readonly OperationCompletion $completion,
        private readonly CurrentOperation $current,
    ) {}

    public function run(int $operationId): void
    {
        $operation = $this->claim($operationId);

        if ($operation === null) {
            return;
        }

        try {
            $result = $this->current->during(
                $operation,
                fn () => $this->executor->execute($operation, $this->backends->for($operation->backend)),
            );
        } catch (RegistryError $error) {
            $this->handleError($operation, $error);

            return;
        } catch (MissingSettingException $exception) {
            $this->handleError($operation, RegistryError::needsHuman(RegistryError::MISSING_SETTING, $exception->getMessage()));

            return;
        } catch (Throwable $exception) {
            // Adapters wrap their own failures in RegistryError; anything else is a bug. The full exception goes
            // to the application log, the operation only keeps the class name.
            report($exception);
            $this->handleError($operation, RegistryError::retryable(RegistryError::UNEXPECTED, 'Unexpected '.$exception::class.'; details are in the application log.'));

            return;
        }

        $this->completion->succeeded($operation, $result);
    }

    public static function backoffSeconds(int $attempt): int
    {
        $index = min(max($attempt, 1), count(self::BACKOFF_SECONDS)) - 1;

        return self::BACKOFF_SECONDS[$index];
    }

    /**
     * Moves a due operation to Running under a row lock. A duplicate or early job delivery gets null and stops.
     */
    private function claim(int $operationId): ?RegistryOperation
    {
        return DB::transaction(function () use ($operationId): ?RegistryOperation {
            $operation = RegistryOperation::query()->lockForUpdate()->find($operationId);

            if ($operation === null || ! $operation->status->isRunnable()) {
                return null;
            }

            $availableAt = $operation->getAttribute('available_at');

            if ($availableAt instanceof CarbonInterface && $availableAt->isFuture()) {
                return null;
            }

            $operation->update([
                'status' => RegistryOperationStatus::Running,
                'attempts' => $operation->attempts + 1,
                'started_at' => now(),
                'available_at' => null,
            ]);

            return $operation;
        });
    }

    private function handleError(RegistryOperation $operation, RegistryError $error): void
    {
        if ($error->kind === RegistryErrorKind::Permanent) {
            $this->completion->failed($operation, $error);

            return;
        }

        if ($error->kind === RegistryErrorKind::Waiting) {
            $this->completion->waiting($operation, $error);

            return;
        }

        if ($error->kind === RegistryErrorKind::NeedsHuman) {
            $this->completion->needsHuman($operation, $error);

            return;
        }

        if ($operation->attempts >= self::MAX_ATTEMPTS) {
            $this->completion->needsHuman($operation, $error, "Gave up after {$operation->attempts} attempts.");

            return;
        }

        $availableAt = now()->addSeconds(max(self::backoffSeconds($operation->attempts), $error->retryAfterSeconds ?? 0));

        $operation->update([
            'status' => RegistryOperationStatus::Retrying,
            'error_code' => $error->errorCode,
            'error_message' => $error->getMessage(),
            'available_at' => $availableAt,
            'started_at' => null,
        ]);

        // If this delayed job is lost, OperationSweeper dispatches the retry.
        RunRegistryOperation::dispatch($operation->id)->delay($availableAt);
    }
}
