<?php

namespace App\Registry\Ovh;

use App\Registry\RegistryError;

/**
 * What the OVH consumer key can actually do (P28's `registry:ovh-check`).
 *
 * A consumer key is issued with a list of paths and methods. One created too narrowly fails much later, in the
 * middle of a customer's order, so this asks OVH what it holds and says plainly what is missing. It only reads.
 */
class OvhCredentialCheck
{
    /** What the adapter needs, as method + path prefix. */
    public const REQUIRED = [
        ['GET', '/domain'],
        ['PUT', '/domain'],
        ['POST', '/domain'],
        ['GET', '/me'],
        ['POST', '/me/contact'],
        ['PUT', '/me/contact'],
        ['GET', '/order/cart'],
        ['POST', '/order/cart'],
        ['GET', '/me/order'],
    ];

    public function __construct(private readonly OvhApi $api) {}

    /**
     * @return array{configured: bool, account: string|null, rights: list<array{method: string, path: string}>, missing: list<string>, error: string|null}
     */
    public function run(): array
    {
        if (! $this->api->isConfigured()) {
            return ['configured' => false, 'account' => null, 'rights' => [], 'missing' => [], 'error' => 'The OVH credentials are not filled in yet (Admin → Settings → Registries).'];
        }

        try {
            $me = $this->api->get('/me');
            $credential = $this->api->get('/auth/currentCredential');
        } catch (RegistryError $error) {
            return ['configured' => true, 'account' => null, 'rights' => [], 'missing' => [], 'error' => $error->getMessage()];
        }

        $rights = [];

        foreach ($credential['rules'] ?? [] as $rule) {
            if (is_array($rule) && is_string($rule['method'] ?? null) && is_string($rule['path'] ?? null)) {
                $rights[] = ['method' => strtoupper($rule['method']), 'path' => $rule['path']];
            }
        }

        $missing = [];

        foreach (self::REQUIRED as [$method, $path]) {
            if (! $this->allows($rights, $method, $path)) {
                $missing[] = $method.' '.$path.'/*';
            }
        }

        $account = $me['nichandle'] ?? null;

        return [
            'configured' => true,
            'account' => is_string($account) ? $account : null,
            'rights' => $rights,
            'missing' => $missing,
            'error' => null,
        ];
    }

    /**
     * OVH's own matching: `*` stands for any run of characters, and `GET`/`*` cover the method.
     *
     * @param  list<array{method: string, path: string}>  $rights
     */
    private function allows(array $rights, string $method, string $path): bool
    {
        foreach ($rights as $right) {
            if ($right['method'] !== $method && $right['method'] !== '*') {
                continue;
            }

            $pattern = '#^'.str_replace('\*', '.*', preg_quote($right['path'], '#')).'$#';

            if (preg_match($pattern, $path) === 1 || preg_match($pattern, $path.'/anything') === 1) {
                return true;
            }
        }

        return false;
    }
}
