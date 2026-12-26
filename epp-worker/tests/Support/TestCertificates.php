<?php

namespace Tests\Support;

use RuntimeException;

/**
 * Throwaway TLS material for the mock EPP server, made once per test run:
 *
 * - a CA and a server certificate for 127.0.0.1 signed by it (the worker verifies the server as it would Traficom);
 * - a self-signed client certificate, like the ones made on node for Traficom (14-epp-client-certs.sh), and a second
 *   one the mock server doesn't know.
 */
final class TestCertificates
{
    public readonly string $dir;

    private static ?self $instance = null;

    private function __construct()
    {
        $this->dir = sys_get_temp_dir().'/epp-worker-tls-'.getmypid();

        if (! is_dir($this->dir)) {
            mkdir($this->dir, 0700, true);
        }

        $config = $this->dir.'/openssl.cnf';
        file_put_contents($config, implode("\n", [
            '[req]',
            'distinguished_name = dn',
            '[dn]',
            '[v3_ca]',
            'basicConstraints = critical,CA:TRUE',
            'keyUsage = critical,keyCertSign,cRLSign',
            'subjectKeyIdentifier = hash',
            '[v3_server]',
            'basicConstraints = critical,CA:FALSE',
            'keyUsage = critical,digitalSignature,keyEncipherment',
            'extendedKeyUsage = serverAuth',
            'subjectAltName = IP:127.0.0.1',
            'authorityKeyIdentifier = keyid',
            '[v3_client]',
            'basicConstraints = critical,CA:FALSE',
            'keyUsage = critical,digitalSignature,keyEncipherment',
            'extendedKeyUsage = clientAuth',
            '',
        ]));

        [$caKey, $caCert] = $this->certificate('Mock EPP CA', $config, 'v3_ca');
        $this->write('ca.crt', $caCert);

        [$serverKey, $serverCert] = $this->certificate('127.0.0.1', $config, 'v3_server', $caCert, $caKey);
        $this->write('server.pem', $serverCert.$serverKey);

        foreach (['client', 'stranger'] as $name) {
            [$key, $cert] = $this->certificate("Northname EPP {$name}", $config, 'v3_client');
            $this->write("{$name}.crt", $cert);
            $this->write("{$name}.key", $key);
        }
    }

    public static function get(): self
    {
        return self::$instance ??= new self;
    }

    public function path(string $name): string
    {
        return $this->dir.'/'.$name;
    }

    public function fingerprint(string $name): string
    {
        return (string) openssl_x509_fingerprint((string) file_get_contents($this->path($name)), 'sha256');
    }

    /**
     * @return array{0: string, 1: string} PEM key and PEM certificate
     */
    private function certificate(string $commonName, string $config, string $extensions, ?string $issuerCert = null, ?string $issuerKey = null): array
    {
        $options = ['config' => $config, 'digest_alg' => 'sha256', 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $key = openssl_pkey_new($options);

        if ($key === false) {
            throw new RuntimeException('openssl_pkey_new failed: '.openssl_error_string());
        }

        $csr = openssl_csr_new(['commonName' => $commonName], $key, $options);

        if ($csr === false) {
            throw new RuntimeException('openssl_csr_new failed: '.openssl_error_string());
        }

        $signed = openssl_csr_sign($csr, $issuerCert, $issuerKey ?? $key, 30, $options + ['x509_extensions' => $extensions], random_int(1, PHP_INT_MAX));

        if ($signed === false) {
            throw new RuntimeException('openssl_csr_sign failed: '.openssl_error_string());
        }

        openssl_pkey_export($key, $keyPem);
        openssl_x509_export($signed, $certPem);

        return [(string) $keyPem, (string) $certPem];
    }

    private function write(string $name, string $contents): void
    {
        file_put_contents($this->path($name), $contents);
        chmod($this->path($name), 0600);
    }
}
