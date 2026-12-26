<?php

namespace App\MailForwarding;

use App\ClientArea\ClientAreaProblem;
use App\Models\Domain;
use App\Models\MailAlias;
use App\ServiceBox\BoxConfiguration;
use App\Support\Brand;
use App\Support\Localization\LocaleFormat;
use Illuminate\Support\Str;

/**
 * Addresses as customers type them for email forwarding (P62), checked and in one form: small letters, the domain in
 * ASCII.
 */
final class MailAddresses
{
    /**
     * The part before the @ of an address at the domain, also when it is typed whole; "*" for every other name.
     *
     * @throws ClientAreaProblem
     */
    public static function localPart(Domain $domain, string $input): string
    {
        $name = mb_strtolower(trim($input));

        if (str_contains($name, '@')) {
            if (LocaleFormat::domainToAscii(Str::afterLast($name, '@')) !== $domain->name) {
                throw new ClientAreaProblem(__(':address is not an address of :domain.', ['address' => $name, 'domain' => LocaleFormat::domain($domain->name)]));
            }

            $name = Str::beforeLast($name, '@');
        }

        if ($name === MailAlias::EVERY) {
            return $name;
        }

        if (preg_match('/^[a-z0-9_](?:[a-z0-9._-]{0,62}[a-z0-9_-])?$/D', $name) !== 1 || str_contains($name, '..')) {
            throw new ClientAreaProblem(__('Write the name before the @ with letters a to z, digits, dots, hyphens and underscores, such as info.'));
        }

        return $name;
    }

    /**
     * The mailboxes an address goes to, separated by commas, spaces or lines.
     *
     * @return list<string>
     *
     * @throws ClientAreaProblem
     */
    public static function mailboxes(Domain $domain, string $input): array
    {
        $mailboxes = [];

        foreach (preg_split('/[\s,;]+/', trim($input)) ?: [] as $typed) {
            if ($typed !== '') {
                $mailboxes[] = self::mailbox($domain, $typed);
            }
        }

        $mailboxes = array_values(array_unique($mailboxes));
        $most = config()->integer('northname.mail_forwarding.max_destinations');

        if ($mailboxes === []) {
            throw new ClientAreaProblem(__('Write the mailbox to forward to.'));
        }

        if (count($mailboxes) > $most) {
            throw new ClientAreaProblem(__('An address can go to at most :count mailboxes.', ['count' => $most]));
        }

        return $mailboxes;
    }

    /**
     * @throws ClientAreaProblem
     */
    private static function mailbox(Domain $domain, string $typed): string
    {
        $host = str_contains($typed, '@') ? LocaleFormat::domainToAscii(Str::afterLast($typed, '@')) : null;
        $address = $host === null ? null : BoxConfiguration::emailAddress(Str::beforeLast($typed, '@').'@'.$host);

        if ($address === null || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            throw new ClientAreaProblem(__(':address is not an email address.', ['address' => $typed]));
        }

        // It would only come back here.
        if ($host === $domain->name) {
            throw new ClientAreaProblem(__('Write a mailbox somewhere else: :address is at the same domain.', ['address' => $address]));
        }

        if ($host === Brand::domain()) {
            throw new ClientAreaProblem(__('Email can’t be forwarded to one of our own addresses.'));
        }

        return $address;
    }
}
