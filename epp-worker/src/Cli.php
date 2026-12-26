<?php

namespace Northname\EppWorker;

use InvalidArgumentException;
use Northname\EppWorker\Epp\RateLimiter;
use Northname\EppWorker\Epp\Session;
use Northname\EppWorker\Epp\TlsConnection;
use Northname\EppWorker\Epp\TlsOptions;
use Northname\EppWorker\Node\CurlTransport;
use Northname\EppWorker\Node\HttpTransport;
use Northname\EppWorker\Node\NodeClient;
use Throwable;

/**
 * bin/epp-worker
 *
 *   epp-worker run --config=/etc/northname/epp-worker/staging.env
 *   epp-worker check-config --config=...   (settings, certificate and key; prints nothing secret)
 *   epp-worker --version
 */
final class Cli
{
    /**
     * @param  list<string>  $argv
     */
    public static function main(array $argv): int
    {
        $command = $argv[1] ?? '--help';
        $configPath = null;

        foreach (array_slice($argv, 2) as $argument) {
            if (str_starts_with($argument, '--config=')) {
                $configPath = substr($argument, 9);
            }
        }

        if ($command === '--version' || $command === 'version') {
            fwrite(STDOUT, 'northname-epp-worker '.Version::full()."\n");

            return 0;
        }

        if (! in_array($command, ['run', 'check-config'], true) || $configPath === null) {
            fwrite(STDERR, "Usage: epp-worker run|check-config --config=/etc/northname/epp-worker/<instance>.env\n       epp-worker --version\n");

            return 64;
        }

        try {
            $config = Config::fromFile($configPath);
        } catch (InvalidArgumentException $exception) {
            fwrite(STDERR, 'Config: '.$exception->getMessage()."\n");

            return 78;
        }

        if ($command === 'check-config') {
            return self::checkConfig($config);
        }

        try {
            return self::worker($config)->run();
        } catch (Throwable $exception) {
            // The class and message only: a stack trace could carry arguments.
            (new Log(null, $config->instance))->error('worker_crashed', ['exception' => $exception::class, 'reason' => $exception->getMessage()]);

            return 1;
        }
    }

    public static function worker(Config $config, ?HttpTransport $http = null, ?Clock $clock = null, ?Log $log = null): Worker
    {
        $clock ??= new SystemClock;
        $log ??= new Log(null, $config->instance);
        $state = new StateStore($config->stateDir);
        $session = new Session(
            static fn (TlsOptions $options): TlsConnection => TlsConnection::open($options),
            $clock,
            $log,
            new RateLimiter($clock, $config->eppMessagesPerMinute),
            $config->eppKeepaliveSeconds,
            $config->eppSessionMaxSeconds,
        );
        $epp = new EppGateway($config, $session, $state, $clock, $log);

        return new Worker(
            $config,
            new NodeClient($config, $http ?? new CurlTransport, $clock, $log),
            $epp,
            new JobRunner($epp, $state, $clock),
            $state,
            $clock,
            $log,
        );
    }

    private static function checkConfig(Config $config): int
    {
        $problems = [];
        $certificate = @openssl_x509_read((string) @file_get_contents($config->clientCert));
        $key = @openssl_pkey_get_private((string) @file_get_contents($config->clientKey));

        if ($certificate === false) {
            $problems[] = "The client certificate {$config->clientCert} can't be read.";
        }

        if ($key === false) {
            $problems[] = "The client key {$config->clientKey} can't be read.";
        }

        if ($certificate !== false && $key !== false && ! openssl_x509_check_private_key($certificate, $key)) {
            $problems[] = 'The client certificate and key do not belong together.';
        }

        $parsed = $certificate === false ? false : openssl_x509_parse($certificate);
        $expires = is_array($parsed) ? ($parsed['validTo_time_t'] ?? null) : null;

        fwrite(STDOUT, sprintf(
            "instance %s, environment %s, node API %s\ncertificate %s, expires %s\n",
            $config->instance,
            $config->environment,
            $config->nodeApiUrl,
            $certificate === false ? '-' : openssl_x509_fingerprint($certificate, 'sha256'),
            is_int($expires) ? gmdate('Y-m-d', $expires) : '-',
        ));

        foreach ($problems as $problem) {
            fwrite(STDERR, $problem."\n");
        }

        return $problems === [] ? 0 : 1;
    }
}
