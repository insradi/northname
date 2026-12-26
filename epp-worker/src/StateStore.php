<?php

namespace Northname\EppWorker;

use RuntimeException;

/**
 * The worker's secrets on node, in its own state directory (0700, files 0600, owned by `epp`):
 *
 * - `config.keypair`: the X25519 key pair that server seals secrets to (node protocol §8). Made on first start and
 *   never sent anywhere; only the public half goes out in the heartbeat.
 * - `epp.password`: the EPP password, once staff have sent it sealed from Admin → Settings.
 * - `contact-records.json`: registry contact IDs the worker created, and a fingerprint of what it sent (P26).
 */
final class StateStore
{
    private const KEYPAIR = 'config.keypair';

    private const PASSWORD = 'epp.password';

    private const CONTACTS = 'contact-records.json';

    private ?string $keyPair = null;

    public function __construct(private readonly string $dir) {}

    public function publicKey(): string
    {
        return base64_encode(sodium_crypto_box_publickey($this->keyPair()));
    }

    /**
     * Open a secret sealed to this worker's public key.
     *
     * @throws JobFailure When it wasn't sealed to this key (e.g. the key pair was replaced since)
     */
    public function openSealed(string $sealed): string
    {
        $raw = base64_decode($sealed, true);
        $plain = $raw === false ? false : sodium_crypto_box_seal_open($raw, $this->keyPair());

        if ($plain === false) {
            throw JobFailure::needsHuman('cannot_decrypt', "The sealed secret could not be opened with this worker's key. Enter it again in Admin → Settings → Registries.");
        }

        return $plain;
    }

    public function savePassword(string $password): void
    {
        $this->write(self::PASSWORD, $password);
    }

    public function password(): ?string
    {
        $path = $this->path(self::PASSWORD);

        if (! is_file($path)) {
            return null;
        }

        $password = (string) file_get_contents($path);

        return $password === '' ? null : $password;
    }

    /**
     * The registry record the worker last wrote for a Northname contact: its handle and a fingerprint of the data
     * sent. Lets a retried job reuse a record instead of creating a second one, and skip updates when nothing
     * changed. Holds no personal data.
     *
     * @return array{handle: string, fingerprint: string}|null
     */
    public function contactRecord(int $contactId): ?array
    {
        $record = $this->contactRecords()[$contactId] ?? null;

        return is_array($record) && is_string($record['handle'] ?? null) && is_string($record['fingerprint'] ?? null)
            ? ['handle' => $record['handle'], 'fingerprint' => $record['fingerprint']]
            : null;
    }

    public function rememberContact(int $contactId, string $handle, string $fingerprint): void
    {
        $records = $this->contactRecords();
        $records[$contactId] = ['handle' => $handle, 'fingerprint' => $fingerprint];
        $this->write(self::CONTACTS, (string) json_encode($records));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function contactRecords(): array
    {
        $path = $this->path(self::CONTACTS);
        $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    private function keyPair(): string
    {
        if ($this->keyPair !== null) {
            return $this->keyPair;
        }

        $path = $this->path(self::KEYPAIR);

        if (is_file($path)) {
            $stored = (string) file_get_contents($path);

            if (strlen($stored) === SODIUM_CRYPTO_BOX_KEYPAIRBYTES) {
                return $this->keyPair = $stored;
            }

            throw new RuntimeException("{$path} is not a valid key pair; move it aside to make a new one.");
        }

        $this->write(self::KEYPAIR, $pair = sodium_crypto_box_keypair());

        return $this->keyPair = $pair;
    }

    /**
     * Written to a temporary file with 0600 first, then renamed, so a secret is never briefly readable or half there.
     */
    private function write(string $name, string $contents): void
    {
        if (! is_dir($this->dir) && ! mkdir($this->dir, 0700, true) && ! is_dir($this->dir)) {
            throw new RuntimeException("Cannot create the state directory {$this->dir}.");
        }

        $temporary = $this->path('.'.$name.'.'.bin2hex(random_bytes(6)));
        $previous = umask(0077);

        try {
            if (file_put_contents($temporary, $contents, LOCK_EX) === false || ! chmod($temporary, 0600) || ! rename($temporary, $this->path($name))) {
                @unlink($temporary);

                throw new RuntimeException("Cannot write {$name} in {$this->dir}.");
            }
        } finally {
            umask($previous);
        }
    }

    private function path(string $name): string
    {
        return $this->dir.'/'.$name;
    }
}
