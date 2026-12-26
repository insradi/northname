<?php

namespace App\Checkout\Fraud;

use Illuminate\Support\Facades\File;

/**
 * Is this address from a throwaway mailbox service (P47)?
 *
 * Matched against a list kept in the repository (`resources/fraud/disposable-email-domains.txt`), because the
 * alternative — asking an outside service about a customer's email address — would send personal data away for a
 * signal that is worth a few points. The list is deliberately small and conservative: **a false positive only adds
 * points, it never rejects an order by itself**, but staff time is worth something too.
 */
class DisposableEmail
{
    private const LIST = 'fraud/disposable-email-domains.txt';

    /** @var list<string>|null */
    private ?array $domains = null;

    public function isDisposable(?string $email): bool
    {
        $domain = $this->domainOf($email);

        if ($domain === null) {
            return false;
        }

        $domains = $this->domains();

        if (in_array($domain, $domains, true)) {
            return true;
        }

        // A subdomain of a throwaway service counts too (e.g. inbox.mailinator.com).
        foreach ($domains as $known) {
            if (str_ends_with($domain, '.'.$known)) {
                return true;
            }
        }

        return false;
    }

    public function domainOf(?string $email): ?string
    {
        if ($email === null || ! str_contains($email, '@')) {
            return null;
        }

        $domain = mb_strtolower(trim(substr($email, (int) strrpos($email, '@') + 1)));

        return $domain === '' ? null : $domain;
    }

    /**
     * @return list<string>
     */
    public function domains(): array
    {
        if ($this->domains !== null) {
            return $this->domains;
        }

        $path = resource_path(self::LIST);

        if (! File::isFile($path)) {
            return $this->domains = [];
        }

        $lines = preg_split('/\R/', File::get($path)) ?: [];
        $domains = [];

        foreach ($lines as $line) {
            $line = mb_strtolower(trim($line));

            if ($line !== '' && ! str_starts_with($line, '#')) {
                $domains[] = $line;
            }
        }

        return $this->domains = array_values(array_unique($domains));
    }
}
