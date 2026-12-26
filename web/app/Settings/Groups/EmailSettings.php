<?php

namespace App\Settings\Groups;

use App\Settings\SettingDefinition;
use App\Settings\SettingsGroup;
use App\Settings\SettingType;
use App\Support\Brand;

class EmailSettings extends SettingsGroup
{
    public const ALERT_TO = 'alert_to';

    public static function key(): string
    {
        return 'email';
    }

    public static function label(): string
    {
        return __('Email');
    }

    public static function definitions(): array
    {
        return [
            new SettingDefinition('mailer', __('Delivery'), SettingType::Select, 'Delivery', default: 'log', options: [
                'log' => __('Write to the log only (no email is sent)'),
                'smtp' => __('Send through SMTP'),
            ], help: __('SMTP works with every provider, Amazon SES included. Queue workers pick up a change within a minute.')),
            new SettingDefinition('deliver_only_to', __('Deliver only to'), SettingType::Textarea, 'Delivery', help: __('Addresses or @domains, one per line. On staging, email only ever goes to these; everything else is kept in the mail log as held. In production, leave it empty to deliver to everyone.')),
            new SettingDefinition('smtp_host', __('SMTP host'), SettingType::Text, 'SMTP', required: true),
            new SettingDefinition('smtp_port', __('SMTP port'), SettingType::Integer, 'SMTP', default: 587, rules: ['integer', 'between:1,65535']),
            new SettingDefinition('smtp_username', __('SMTP username'), SettingType::Text, 'SMTP'),
            new SettingDefinition('smtp_password', __('SMTP password'), SettingType::Secret, 'SMTP'),
            new SettingDefinition('smtp_encryption', __('Encryption'), SettingType::Select, 'SMTP', default: 'tls', options: [
                'tls' => __('STARTTLS (usually port 587)'),
                'ssl' => __('TLS from the start (usually port 465)'),
            ]),
            new SettingDefinition('from_address', __('From address'), SettingType::Email, 'Sender', required: true, default: 'noreply@'.Brand::domain()),
            new SettingDefinition('from_name', __('From name'), SettingType::Text, 'Sender', default: Brand::name()),
            new SettingDefinition('reply_to', __('Reply-to address'), SettingType::Email, 'Sender', help: __('Where replies go: an address someone reads. A shop with a service box can name support@ at its own domain, which reaches Admin → Support. Without one the shop\'s domain takes no email, and a reply to the From address bounces.')),
            new SettingDefinition('support_address', __('Support address'), SettingType::Email, 'Sender', help: __('Where emailed replies to support requests go, as support+(the request’s token)@…, so each finds its request. Set it once the service box takes the shop\'s email, which is when the domain\'s MX record leads to it: support@ at the shop\'s own domain. Until then leave it empty: answers go out with the reply-to address above, and customers write back through the link in the email.')),
            new SettingDefinition('ses_topic_arn', __('SNS topic ARN'), SettingType::Text, 'Bounces (Amazon SES)', help: __('The SNS topic SES sends bounce, complaint and delivery notifications to. Subscribe this site\'s /mail/webhooks/ses to it over HTTPS; the subscription is confirmed by itself.'), rules: ['nullable', 'regex:/^arn:aws(-[a-z]+)?:sns:[a-z0-9-]+:\d{12}:[A-Za-z0-9_-]{1,256}$/']),
            new SettingDefinition(self::ALERT_TO, __('Monitoring alerts to'), SettingType::Textarea, 'Alerts', help: __('Addresses, one per line, that hear at once when a check on System → Monitoring fails: backups, disk space, the website, the nameservers, the EPP worker, the queue. Use an address that doesn\'t depend on :brand\'s own servers. They are sent even on staging and whatever "Deliver only to" says.'), rules: ['nullable', 'regex:/^[\s,;]*(?:[^\s@,;]+@[^\s@,;.]+(?:\.[^\s@,;.]+)+(?:[\s,;]+|$))*$/']),
            new SettingDefinition('tell_staff', __('Email staff what waits in the admin'), SettingType::Boolean, 'Alerts', default: true, help: __('What somebody hasn\'t seen in the admin within a few minutes goes to their own address, only the headlines and all in one email. Each person can stop theirs in Security → Staff.')),
        ];
    }

    public function mailer(): string
    {
        return $this->string('mailer') ?? 'log';
    }

    public function smtpHost(): string
    {
        return $this->requiredString('smtp_host');
    }

    public function smtpPort(): int
    {
        return $this->int('smtp_port') ?? 587;
    }

    public function smtpUsername(): ?string
    {
        return $this->string('smtp_username');
    }

    public function smtpPassword(): ?string
    {
        return $this->string('smtp_password');
    }

    public function smtpEncryption(): string
    {
        return $this->string('smtp_encryption') ?? 'tls';
    }

    public function fromAddress(): string
    {
        return $this->requiredString('from_address');
    }

    public function fromName(): string
    {
        return $this->string('from_name') ?? 'Northname';
    }

    public function replyTo(): ?string
    {
        return $this->string('reply_to');
    }

    /**
     * The address emailed replies to support requests go to (P58), lower case; null while nothing receives them.
     */
    public function supportAddress(): ?string
    {
        $address = $this->string('support_address');

        return $address === null || ! str_contains($address, '@') ? null : mb_strtolower(trim($address));
    }

    /**
     * The addresses and @domains email may go to where delivery is restricted, lowercase.
     *
     * @return list<string>
     */
    public function deliverOnlyTo(): array
    {
        $entries = preg_split('/[\s,;]+/', mb_strtolower((string) $this->string('deliver_only_to'))) ?: [];

        return array_values(array_filter($entries, fn (string $entry): bool => $entry !== ''));
    }

    public function sesTopicArn(): ?string
    {
        return $this->string('ses_topic_arn');
    }

    /**
     * Whether admin notifications also go out by email (P56, App\StaffMail\StaffMail).
     */
    public function tellsStaff(): bool
    {
        return $this->bool('tell_staff');
    }

    /**
     * Where monitoring alerts go (P04), lower case and without repeats; empty when nobody is set.
     *
     * @return list<string>
     */
    public function alertTo(): array
    {
        $entries = preg_split('/[\s,;]+/', mb_strtolower((string) $this->string(self::ALERT_TO))) ?: [];
        $addresses = [];

        foreach ($entries as $entry) {
            if (filter_var($entry, FILTER_VALIDATE_EMAIL) !== false && ! in_array($entry, $addresses, true)) {
                $addresses[] = $entry;
            }
        }

        return $addresses;
    }
}
