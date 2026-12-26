<?php

namespace Northname\EppWorker;

use DateTimeImmutable;
use Exception;
use Northname\EppWorker\Epp\Commands\PollQueue;
use Northname\EppWorker\Node\NodeApiException;
use Northname\EppWorker\Node\NodeClient;

/**
 * The loop: heartbeat every 30 s, keep the EPP session healthy, lease one job at a time (EPP sessions are serial),
 * run it and report the result (node protocol §10).
 */
final class Worker
{
    private float $nextHeartbeatAt = 0.0;

    private float $nextPollAt = 0.0;

    private bool $stopping = false;

    public function __construct(
        private readonly Config $config,
        private readonly NodeClient $node,
        private readonly EppGateway $epp,
        private readonly JobRunner $jobs,
        private readonly StateStore $state,
        private readonly Clock $clock,
        private readonly Log $log,
    ) {}

    public function run(): int
    {
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, fn () => $this->stop());
            pcntl_signal(SIGINT, fn () => $this->stop());
        }

        $this->log->info('worker_started', ['version' => Version::full(), 'environment' => $this->config->environment]);

        while (! $this->stopping) {
            $this->cycle($this->config->leaseWaitSeconds);
        }

        $this->epp->shutdown();
        $this->log->info('worker_stopped');

        return 0;
    }

    public function stop(): void
    {
        $this->stopping = true;
    }

    /**
     * One round. With $maxWait 0 it doesn't wait for jobs (tests, and the first round after start).
     */
    public function cycle(int $maxWait = 0): void
    {
        if ($this->clock->now() >= $this->nextHeartbeatAt) {
            $this->heartbeat();
        }

        $this->epp->tick();

        // Wake up in time for the next heartbeat.
        $wait = (int) max(0, min($maxWait, floor($this->nextHeartbeatAt - $this->clock->now()) - 1));

        try {
            $jobs = $this->node->lease(1, $wait);
        } catch (NodeApiException $exception) {
            $this->log->warning('lease_failed', ['reason' => $exception->getMessage()]);

            if ($maxWait > 0) {
                $this->clock->sleep(5);
            }

            return;
        }

        foreach ($jobs as $job) {
            if ($this->stopping) {
                // Not started, so it simply goes back to server when the lease runs out.
                break;
            }

            $this->handle($job);
        }

        if ($jobs === [] && $this->clock->now() >= $this->nextPollAt) {
            $this->forwardPollMessages();
        }
    }

    /**
     * Moves registry poll messages to server, a few at a time between jobs. A message is acknowledged at Traficom
     * only after server has stored it, so nothing is lost when server can't be reached.
     */
    public function forwardPollMessages(int $max = 3): int
    {
        $this->nextPollAt = $this->clock->now() + $this->config->pollSeconds;

        if (! $this->epp->state()['connected']) {
            return 0;
        }

        $forwarded = 0;
        // Each message costs two EPP messages (read, acknowledge). Jobs keep at least half of the per-minute allowance.
        $budget = intdiv($this->config->eppMessagesPerMinute, 2);

        try {
            $queue = new PollQueue($this->epp->session());

            while ($forwarded < $max && $this->epp->recentMessages() + 2 <= $budget && ($message = $queue->next()) !== null) {
                if (! $this->node->pollMessage($message)) {
                    $this->log->warning('poll_message_not_stored', ['message' => $message['message_id']]);

                    break;
                }

                $queue->acknowledge($message['message_id']);
                $forwarded++;
                $this->log->info('poll_message_forwarded', ['message' => $message['message_id'], 'text' => $message['text'], 'remaining' => $message['remaining']]);
            }
        } catch (JobFailure|NodeApiException $exception) {
            $this->log->warning('poll_failed', ['reason' => $exception->getMessage()]);
        }

        // More may be waiting (a full batch, or the budget ran out): come back soon instead of in five minutes.
        if ($forwarded > 0) {
            $this->nextPollAt = $this->clock->now() + 20;
        }

        return $forwarded;
    }

    public function heartbeat(): void
    {
        $this->nextHeartbeatAt = $this->clock->now() + $this->config->heartbeatSeconds;

        try {
            $answer = $this->node->heartbeat([
                'worker_version' => mb_substr(Version::full(), 0, 50),
                'environment' => $this->config->environment,
                'epp' => $this->epp->state(),
                'config_public_key' => $this->state->publicKey(),
            ]);
        } catch (NodeApiException $exception) {
            $this->log->warning('heartbeat_failed', ['reason' => $exception->getMessage()]);

            return;
        }

        $this->epp->useSettings(EppSettings::fromHeartbeat($answer['epp'] ?? null));
    }

    /**
     * @param  array<string, mixed>  $job
     */
    private function handle(array $job): void
    {
        $id = (string) $job['id'];
        $command = (string) $job['command'];
        $leaseExpiresAt = $this->time($job['lease_expires_at'] ?? null) ?? $this->clock->now() + 60;
        $deadline = $this->time($job['deadline_at'] ?? null);

        if ($deadline !== null && $this->clock->now() >= $deadline) {
            // Nobody waits for it any more; running it could change the registry behind the pipeline's back.
            $this->log->warning('job_skipped_past_deadline', ['job' => $id, 'command' => $command]);

            return;
        }

        $started = $this->clock->now();
        $outcome = $this->jobs->run($job);
        $milliseconds = (int) round(($this->clock->now() - $started) * 1000);

        $report = $this->node->reportResult($id, ['lease_token' => $job['lease_token']] + $outcome, $leaseExpiresAt);

        $this->log->info('job_done', [
            'job' => $id,
            'command' => $command,
            'status' => $outcome['status'],
            'code' => $outcome['error']['code'] ?? null,
            'duration_ms' => $milliseconds,
            'reported' => $report,
        ]);

        // After a config job the heartbeat should tell server right away whether the new password logs in.
        if ($command === 'config.set_secret' && $outcome['status'] === 'succeeded') {
            $this->epp->tick();
            $this->nextHeartbeatAt = 0.0;
        }
    }

    private function time(mixed $value): ?float
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return (float) (new DateTimeImmutable($value))->format('U.u');
        } catch (Exception) {
            return null;
        }
    }
}
