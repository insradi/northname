<?php

namespace Northname\EppWorker\Epp;

use Closure;
use Northname\EppWorker\Clock;
use Northname\EppWorker\JobFailure;
use Northname\EppWorker\Log;

/**
 * One logged-in EPP session: greeting, login, commands with client transaction IDs, keepalive, logout.
 *
 * Traficom's rules (EPP_interface.pdf §2.2): a session is cut after 30 minutes without requests and after 45 hours in
 * total, and each user may hold at most 4. The worker keeps a single session per environment, says hello well
 * inside the idle limit, and starts a fresh session long before the 45 hours are up.
 */
final class Session
{
    private ?Connection $connection = null;

    private float $loggedInAt = 0.0;

    private float $lastActivityAt = 0.0;

    private int $sequence = 0;

    /**
     * What the last successful login used, to log in again after a dropped connection. Plain values rather than a
     * closure: a closure over $this would keep a replaced session, and its socket, alive.
     *
     * @var array{tls: TlsOptions, username: string, password: string}|null
     */
    private ?array $lastLogin = null;

    /**
     * @param  Closure(TlsOptions): Connection  $connect
     */
    public function __construct(
        private readonly Closure $connect,
        private readonly Clock $clock,
        private readonly Log $log,
        private readonly RateLimiter $limiter,
        private readonly int $keepaliveSeconds,
        private readonly int $maxAgeSeconds,
    ) {}

    public function isOpen(): bool
    {
        return $this->connection !== null;
    }

    /**
     * Connect and log in.
     *
     * @throws JobFailure retryable when the connection fails, or the registry's own verdict when login is refused
     */
    public function open(TlsOptions $tls, string $username, string $password): void
    {
        $this->close();

        try {
            $this->connection = ($this->connect)($tls);
            $greeting = Response::parse($this->connection->receive());
        } catch (ConnectionFailed $exception) {
            $this->connection = null;

            throw JobFailure::retryable('epp_connection_failed', $exception->getMessage(), 60);
        }

        if (! $greeting->isGreeting()) {
            $this->close();

            throw JobFailure::retryable('epp_no_greeting', 'The EPP server did not start with a greeting.', 60);
        }

        $login = $this->request($this->loginXml($username, $password), 'login', mayResend: false);

        if (! $login->succeeded()) {
            $this->close();

            throw ResultCodes::failure($login, 'login');
        }

        $this->loggedInAt = $this->lastActivityAt = $this->clock->now();
        $this->lastLogin = ['tls' => $tls, 'username' => $username, 'password' => $password];
        $this->log->info('epp_logged_in', ['host' => $tls->host, 'port' => $tls->port, 'code' => $login->code()]);
    }

    /**
     * Messages sent in the last minute, so optional work (poll forwarding) can leave room for jobs.
     */
    public function recentMessages(): int
    {
        return $this->limiter->recent();
    }

    /**
     * Send one command and return the answer. A broken connection or a code that ends the session closes the session,
     * so the next command starts with a new login.
     *
     * @param  Closure(string): string  $build  Builds the whole <epp> document from a client transaction ID
     *
     * @throws JobFailure
     */
    public function command(Closure $build, string $what): Response
    {
        if ($this->connection === null) {
            throw JobFailure::retryable('epp_not_connected', 'The EPP session is not open.', 30);
        }

        $response = $this->request($build($this->nextTransactionId()), $what);

        if (ResultCodes::endsSession($response->code())) {
            $this->log->warning('epp_session_ended', ['code' => $response->code()]);
            $this->close();
        }

        return $response;
    }

    /**
     * Say hello when the session has been quiet, and start over when it is getting old. Called from the worker loop.
     */
    public function maintain(): void
    {
        if ($this->connection === null) {
            return;
        }

        $now = $this->clock->now();

        if ($now - $this->loggedInAt >= $this->maxAgeSeconds) {
            $this->log->info('epp_session_rotated', ['age_seconds' => (int) ($now - $this->loggedInAt)]);
            $this->logout();

            return;
        }

        if ($now - $this->lastActivityAt >= $this->keepaliveSeconds) {
            try {
                $answer = $this->exchange(Xml::hello());

                if (! $answer->isGreeting()) {
                    throw new ConnectionFailed('The keepalive was not answered with a greeting.');
                }
            } catch (ConnectionFailed $exception) {
                $this->log->warning('epp_keepalive_failed', ['reason' => $exception->getMessage()]);
                $this->close();
            }
        }
    }

    public function logout(): void
    {
        if ($this->connection === null) {
            return;
        }

        try {
            $answer = $this->exchange(Xml::command('<logout/>', $this->nextTransactionId()));
            $this->log->info('epp_logged_out', ['code' => $answer->code()]);
        } catch (ConnectionFailed) {
            // The session is gone either way.
        } finally {
            $this->close();
        }
    }

    public function close(): void
    {
        $this->connection?->close();
        $this->connection = null;
    }

    /**
     * Sends a command and reads the answer.
     *
     * Traficom drops a quiet connection after a few minutes (seen on the test registry on 2026-09-16), and the worker
     * only notices when it writes. When the write itself fails, the registry never received the command, so it is
     * safe to log in again and send it once more. When the answer is lost after a successful write, nobody knows
     * whether Traficom acted, so that is reported and never repeated here (at-most-once, node protocol §1).
     *
     * @throws JobFailure retryable when the connection breaks
     */
    private function request(string $xml, string $what, bool $mayResend = true): Response
    {
        if ($this->connection === null) {
            throw JobFailure::retryable('epp_not_connected', 'The EPP session is not open.', 30);
        }

        try {
            $this->limiter->acquire();
            $this->connection->send($xml);
        } catch (ConnectionFailed $exception) {
            $this->close();
            $login = $this->lastLogin;

            if ($mayResend && $login !== null) {
                $this->log->info('epp_reconnect_to_send', ['command' => $what, 'reason' => $exception->getMessage()]);
                $this->open($login['tls'], $login['username'], $login['password']);

                return $this->request($xml, $what, mayResend: false);
            }

            throw JobFailure::retryable('epp_connection_lost', "The EPP connection broke before {$what} was sent: ".$exception->getMessage(), 30);
        }

        try {
            $response = Response::parse($this->connection->receive());
        } catch (ConnectionFailed $exception) {
            $this->close();

            throw JobFailure::retryable('epp_connection_lost', "The EPP connection broke while waiting for the answer to {$what}; Traficom may or may not have acted: ".$exception->getMessage(), 30);
        }

        $this->lastActivityAt = $this->clock->now();

        return $response;
    }

    /**
     * @throws ConnectionFailed
     */
    private function exchange(string $xml): Response
    {
        if ($this->connection === null) {
            throw new ConnectionFailed('The EPP session is not open.');
        }

        $this->limiter->acquire();
        $this->connection->send($xml);
        $response = Response::parse($this->connection->receive());
        $this->lastActivityAt = $this->clock->now();

        return $response;
    }

    /**
     * Log in for domain, host and contact objects with the secDNS and domain-ext extensions, as Traficom's login
     * example does. Its greeting doesn't list host-1.0, but host commands work after this login (tested 2026-09-16),
     * so the list is fixed rather than taken from the greeting.
     */
    private function loginXml(string $username, string $password): string
    {
        $svcs = implode('', array_map(fn (string $uri): string => '<objURI>'.$uri.'</objURI>', [Xml::NS_DOMAIN, Xml::NS_HOST, Xml::NS_CONTACT]))
            .'<svcExtension><extURI>'.Xml::NS_SECDNS.'</extURI><extURI>'.Xml::NS_DOMAIN_EXT.'</extURI></svcExtension>';

        return Xml::command(
            '<login><clID>'.Xml::escape($username).'</clID><pw>'.Xml::escape($password).'</pw>'
            .'<options><version>1.0</version><lang>en</lang></options><svcs>'.$svcs.'</svcs></login>',
            $this->nextTransactionId(),
        );
    }

    /**
     * Unique per session and traceable in Traficom's logs: NN-<unix time>-<sequence>.
     */
    private function nextTransactionId(): string
    {
        $this->sequence++;

        return sprintf('NN-%d-%d', (int) $this->clock->now(), $this->sequence);
    }
}
