<?php

namespace App\Settings\Groups;

use App\MailForwarding\SpamLists;
use App\Settings\SettingDefinition;
use App\Settings\SettingsGroup;
use App\Settings\SettingType;

/**
 * Email forwarding (P62): how much of it a domain may use, which lists the spam filter asks, where the shop's own
 * addresses go, and the way out for a shop that has a mail server of its own for it.
 */
class ForwardingSettings extends SettingsGroup
{
    private const RELAY = 'A mail server of its own for forwarded mail';

    public static function key(): string
    {
        return 'forwarding';
    }

    public static function label(): string
    {
        return 'Email forwarding';
    }

    public static function definitions(): array
    {
        return [
            new SettingDefinition('addresses_per_domain', 'Addresses per domain', SettingType::Integer, 'Limits', default: 25, rules: ['integer', 'between:1,500']),
            new SettingDefinition('messages_per_domain', 'Messages a day per domain', SettingType::Integer, 'Limits', default: 200, help: 'When a domain has had this many forwarded since midnight UTC, its senders are asked to try again later, as mail servers do by themselves for some days.', rules: ['integer', 'between:1,100000']),
            new SettingDefinition('messages_total', 'Messages a day, all domains together', SettingType::Integer, 'Limits', default: 2000, help: 'Forwarded mail leaves through the same connection as this shop\'s own email. Keep this well under what your mail provider lets you send in a day, or order emails have to wait.', rules: ['integer', 'between:1,1000000']),
            new SettingDefinition('spam_lists', 'Lists the spam filter may ask', SettingType::Choices, 'Spam filter', default: SpamLists::default(), help: 'The filter works without them, from the message itself and from SPF, DKIM and DMARC. Each list has terms of its own, and a shop is a commercial user: switch on only what you may use.', options: SpamLists::options()),
            new SettingDefinition('own_addresses', 'Your own addresses', SettingType::Textarea, 'The shop\'s own domain', help: 'Where mail to people at the shop\'s own domain goes, one address per line: the name, a space, and a mailbox elsewhere, such as "anna anna@example.org". Several mailboxes with commas between them. Mail to support@, abuse@, postmaster@, hostmaster@ and security@ comes to this admin by itself.', rules: ['nullable', 'regex:/^(?:[ \t]*(?:[A-Za-z0-9._-]+[ \t]+[^\s@,]+@[^\s@,]+(?:[ \t]*,[ \t]*[^\s@,]+@[^\s@,]+)*)?[ \t]*(?:\r?\n|$))*$/']),
            new SettingDefinition('any_sender', 'The outgoing mail server takes any sender', SettingType::Boolean, self::RELAY, default: false, help: 'Leave this off for Amazon SES and most providers: they only take mail from addresses you have verified, so a forwarded message goes out in the shop\'s name, as "Anna via …", and answers go to Anna. Switch it on for a mail server of your own that sends whatever it is given: messages then keep their sender.'),
            new SettingDefinition('relay_host', 'SMTP host', SettingType::Text, self::RELAY, help: 'Leave empty to use the connection of Settings → Email. A shop that forwards a lot does better with one of its own, so that spam somebody forwards can\'t harm its order emails.'),
            new SettingDefinition('relay_port', 'SMTP port', SettingType::Integer, self::RELAY, default: 587, rules: ['integer', 'between:1,65535']),
            new SettingDefinition('relay_encryption', 'Encryption', SettingType::Select, self::RELAY, default: 'tls', options: [
                'tls' => 'STARTTLS (usually port 587)',
                'ssl' => 'TLS from the start (usually port 465)',
            ]),
            new SettingDefinition('relay_username', 'SMTP username', SettingType::Text, self::RELAY),
            new SettingDefinition('relay_password', 'SMTP password', SettingType::Secret, self::RELAY),
        ];
    }

    public function addressesPerDomain(): int
    {
        return $this->int('addresses_per_domain') ?? 25;
    }

    public function messagesPerDomain(): int
    {
        return $this->int('messages_per_domain') ?? 200;
    }

    public function messagesTotal(): int
    {
        return $this->int('messages_total') ?? 2000;
    }

    /**
     * The lists the filter may ask (SpamLists).
     *
     * @return list<string>
     */
    public function spamLists(): array
    {
        $chosen = explode(',', (string) $this->string('spam_lists'));

        return array_values(array_intersect(array_keys(SpamLists::options()), $chosen));
    }

    /**
     * The shop's own addresses that go to a mailbox elsewhere: the name before the @ => the mailboxes.
     *
     * @return array<string, list<string>>
     */
    public function ownAddresses(): array
    {
        $addresses = [];

        foreach (preg_split('/\R/', mb_strtolower((string) $this->string('own_addresses'))) ?: [] as $line) {
            $parts = preg_split('/[\s,]+/', trim($line)) ?: [];
            $name = array_shift($parts);

            if ($name !== '' && $name !== null && $parts !== []) {
                $addresses[$name] = array_values(array_unique([...$addresses[$name] ?? [], ...$parts]));
            }
        }

        return $addresses;
    }

    /**
     * Whether forwarded messages may keep their sender.
     */
    public function anySender(): bool
    {
        return $this->bool('any_sender');
    }

    public function relayHost(): ?string
    {
        return $this->string('relay_host');
    }

    public function relayPort(): int
    {
        return $this->int('relay_port') ?? 587;
    }

    public function relayEncryption(): string
    {
        return $this->string('relay_encryption') ?? 'tls';
    }

    public function relayUsername(): ?string
    {
        return $this->string('relay_username');
    }

    public function relayPassword(): ?string
    {
        return $this->string('relay_password');
    }
}
