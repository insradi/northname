<?php

namespace Northname\EppWorker;

use Northname\EppWorker\Epp\Session;
use Northname\EppWorker\Epp\TlsOptions;

/**
 * Keeps one EPP session in the state server wants: logged in whenever the settings, the password and the client
 * certificate allow it, so the heartbeat can report "connected" and server hands out jobs.
 *
 * Failed logins back off, and an authentication refusal backs off for a long time: hammering Traficom with a wrong
 * password or an unregistered certificate helps nobody and may get the account locked.
 */
final class EppGateway
{
    private const BACKOFF_SECONDS = [10, 30, 60, 300, 900];

    private const AUTH_BACKOFF_SECONDS = 900;

    private ?EppSettings $settings = null;

    private ?string $lastError = null;

    private int $failures = 0;

    private float $retryAt = 0.0;

    public function __construct(
        private readonly Config $config,
        private readonly Session $session,
        private readonly StateStore $state,
        private readonly Clock $clock,
        private readonly Log $log,
    ) {}

    /**
     * New settings from a heartbeat. A change (host, user, environment) ends the current session.
     */
    public function useSettings(?EppSettings $settings): void
    {
        if ($settings === null ? $this->settings === null : $settings->equals($this->settings)) {
            return;
        }

        $this->log->info('epp_settings_changed', [
            'host' => $settings?->host,
            'port' => $settings?->port,
            'environment' => $settings?->environment,
        ]);

        $this->settings = $settings;
        $this->reset();
    }

    /**
     * The password changed: log in again with the new one right away.
     */
    public function passwordChanged(): void
    {
        $this->reset();
    }

    /**
     * Connect when possible, keep the session alive, rotate it when old. Never throws.
     */
    public function tick(): void
    {
        if ($this->session->isOpen()) {
            $this->session->maintain();

            return;
        }

        if ($this->clock->now() < $this->retryAt || $this->blocker() !== null) {
            return;
        }

        try {
            $this->connect();
        } catch (JobFailure) {
            // Recorded by connect(); the heartbeat reports it.
        }
    }

    /**
     * The open session, connecting first if allowed.
     *
     * @throws JobFailure
     */
    public function session(): Session
    {
        if ($this->session->isOpen()) {
            return $this->session;
        }

        $blocker = $this->blocker();

        if ($blocker !== null) {
            throw $blocker;
        }

        if ($this->clock->now() < $this->retryAt) {
            throw JobFailure::retryable(
                'epp_not_connected',
                'The worker is not logged in to Traficom EPP'.($this->lastError === null ? '.' : ': '.$this->lastError),
                max(5, (int) ceil($this->retryAt - $this->clock->now())),
            );
        }

        $this->connect();

        return $this->session;
    }

    /**
     * @return array{connected: bool, error: string|null}
     */
    public function state(): array
    {
        $blocker = $this->session->isOpen() ? null : $this->blocker();
        $error = $this->session->isOpen() ? null : ($blocker?->getMessage() ?? $this->lastError);

        return ['connected' => $this->session->isOpen(), 'error' => $error === null ? null : mb_substr($error, 0, 255)];
    }

    public function recentMessages(): int
    {
        return $this->session->recentMessages();
    }

    public function shutdown(): void
    {
        $this->session->logout();
    }

    /**
     * What stops the worker from even trying: missing settings, a settings/worker environment mismatch, no password.
     */
    private function blocker(): ?JobFailure
    {
        if ($this->settings === null) {
            return JobFailure::retryable('epp_not_configured', 'The Traficom EPP settings are not complete in Admin → Settings → Registries.', 60);
        }

        if ($this->settings->environment !== $this->config->environment) {
            // A test worker must never log in to production, or the other way round.
            return JobFailure::needsHuman('node_environment_mismatch', "The EPP settings are for {$this->settings->environment}, but this worker is configured for {$this->config->environment}.");
        }

        if ($this->config->allowedHosts !== [] && ! in_array($this->settings->host, $this->config->allowedHosts, true)) {
            // The environment switch alone can't stop a test worker being pointed at the production host by a typo.
            return JobFailure::needsHuman('epp_host_not_allowed', "The EPP host is set to {$this->settings->host}, but this {$this->config->environment} worker only connects to ".implode(', ', $this->config->allowedHosts).'. Fix the host in Admin → Settings → Registries.');
        }

        if ($this->state->password() === null) {
            return JobFailure::retryable('epp_password_missing', 'The EPP password has not been sent to node yet (Admin → Settings → Registries).', 60);
        }

        return null;
    }

    /**
     * @throws JobFailure
     */
    private function connect(): void
    {
        $settings = $this->settings;
        $password = $this->state->password();

        if ($settings === null || $password === null) {
            throw JobFailure::retryable('epp_not_configured', 'The EPP settings or password are missing.', 60);
        }

        try {
            $this->session->open(new TlsOptions(
                $settings->host,
                $settings->port,
                $this->config->clientCert,
                $this->config->clientKey,
                $this->config->caFile,
                $this->config->eppTimeoutSeconds,
            ), $settings->username, $password);
        } catch (JobFailure $failure) {
            $this->failures++;
            $this->lastError = $failure->getMessage();
            $wait = $failure->errorCode === 'epp_not_authorised'
                ? self::AUTH_BACKOFF_SECONDS
                : self::BACKOFF_SECONDS[min($this->failures, count(self::BACKOFF_SECONDS)) - 1];
            $this->retryAt = $this->clock->now() + $wait;
            $this->log->warning('epp_login_failed', ['code' => $failure->errorCode, 'reason' => $failure->getMessage(), 'retry_in_seconds' => $wait]);

            throw $failure;
        }

        $this->failures = 0;
        $this->lastError = null;
        $this->retryAt = 0.0;
    }

    private function reset(): void
    {
        $this->session->logout();
        $this->failures = 0;
        $this->lastError = null;
        $this->retryAt = 0.0;
    }
}
