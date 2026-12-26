<?php

namespace App\Notifications;

use App\Enums\AccountRole;
use App\Enums\ApiScope;
use App\Enums\TransferAwayStatus;
use App\Models\TransferAwayRequest;
use App\Models\User;
use App\Security\SecurityAlerts;
use App\Security\SecurityLinks;
use App\Support\Localization\LocaleFormat;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Throwable;

/**
 * A hijack alert (P49), in the recipient's language: what happened to a domain or a sign-in, when, and what to do if
 * it wasn't expected. A request to move a domain away carries the recipient's own deny link.
 */
class SecurityAlert extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  string  $kind  One of the SecurityAlerts constants
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public string $kind,
        public ?string $domain,
        public array $details = [],
        public ?string $transferAwayRequest = null,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $domain = $this->domain === null ? '' : LocaleFormat::domain($this->domain);
        $date = $this->date();
        $message = new MailMessage;

        switch ($this->kind) {
            case SecurityAlerts::TRANSFER_CODE_SHOWN:
                $ip = $this->text('ip');
                $facts = ['name' => $this->text('by'), 'domain' => $domain, 'date' => $date, 'ip' => $ip, 'token' => $this->text('token')];
                $message->subject(__('Security alert: the transfer code of :domain was shown', ['domain' => $domain]))
                    ->line(match (true) {
                        $facts['token'] !== '' => __('A program read the transfer code of :domain on :date, with the API token “:token” of :name, from the IP address :ip.', $facts),
                        $ip === '' => __(':name looked at the transfer code of :domain on :date.', $facts),
                        default => __(':name looked at the transfer code of :domain on :date, from the IP address :ip.', $facts),
                    })
                    ->line(__('With the code, the domain can be moved to another registrar.'))
                    ->line($facts['token'] !== ''
                        ? __('If you did not expect this, revoke the token and lock the domain in your account now, and contact us.')
                        : __('If you did not expect this, lock the domain in your account now and contact us.'));
                $this->openDomain($message);
                break;

            case SecurityAlerts::TRANSFER_AWAY_REQUESTED:
                $message->subject(__('Security alert: someone asked to move :domain to another registrar', ['domain' => $domain]))
                    ->line(__('A request to move :domain to another registrar reached the registry on :date.', ['domain' => $domain, 'date' => $date]))
                    ->line(__('If you did not ask for it, deny it now. The registry lets the transfer go through by itself after five days.'));
                $denyUrl = $this->denyUrl($notifiable);

                if ($denyUrl !== null) {
                    $message->action(__('Deny the transfer'), $denyUrl);
                }

                $message->line(__('If you or someone you work with asked for it, you don’t need to do anything.'));
                break;

            case SecurityAlerts::TRANSFER_AWAY_DENIED:
                $by = $this->text('by');
                $message->subject(__('The transfer of :domain to another registrar was denied', ['domain' => $domain]))
                    ->line($by === ''
                        ? __('The transfer of :domain to another registrar was denied on :date, and the domain is being locked again.', ['domain' => $domain, 'date' => $date])
                        : __(':name denied the transfer of :domain to another registrar on :date, and the domain is being locked again.', ['name' => $by, 'domain' => $domain, 'date' => $date]));
                $this->openDomain($message);
                break;

            case SecurityAlerts::TRANSFERRED_AWAY:
                $message->subject(__('Security alert: :domain has moved to another registrar', ['domain' => $domain]))
                    ->line(__(':domain is no longer with :brand: it moved to another registrar on :date.', ['domain' => $domain, 'date' => $date]))
                    ->line(__('If you did not expect this, contact us straight away.'))
                    ->action(__('Open your account'), route('account'));
                break;

            case SecurityAlerts::REGISTRANT_CHANGED:
                $message->subject(__('Security alert: the holder details of :domain were changed', ['domain' => $domain]))
                    ->line(__('The holder details of :domain at the registry were changed on :date.', ['domain' => $domain, 'date' => $date]))
                    ->line($this->source())
                    ->line(__('If you or someone you work with did this, you don’t need to do anything. If not, contact us straight away.'));
                $this->openDomain($message);
                break;

            case SecurityAlerts::NAMESERVERS_CHANGED:
                $message->subject(__('Security alert: the nameservers of :domain were changed', ['domain' => $domain]))
                    ->line(__('The nameservers of :domain were changed on :date.', ['domain' => $domain, 'date' => $date]))
                    ->line(__('Before: :nameservers', ['nameservers' => $this->hosts('before')]))
                    ->line(__('Now: :nameservers', ['nameservers' => $this->hosts('after')]))
                    ->line($this->source())
                    ->line(__('If you or someone you work with did this, you don’t need to do anything. If not, contact us straight away.'));
                $this->openDomain($message);
                break;

            case SecurityAlerts::MANY_NAMESERVERS_CHANGED:
                $count = is_int($this->details['count'] ?? null) ? $this->details['count'] : 0;
                $message->subject(trans_choice('Security alert: the nameservers of :count domain are being changed|Security alert: the nameservers of :count domains are being changed', $count, ['count' => $count]))
                    ->line(__(':name asked for new nameservers on :date, for: :domains', ['name' => $this->text('by') ?: '?', 'date' => $date, 'domains' => $this->domains($count)]))
                    ->line(__('Now: :nameservers', ['nameservers' => $this->hosts('after')]))
                    ->line(__('If you or someone you work with did this, you don’t need to do anything. If not, contact us straight away.'))
                    ->action(__('Open your account'), route('account.domains'));
                break;

            case SecurityAlerts::API_TOKEN_CREATED:
                $facts = ['token' => $this->text('token'), 'name' => $this->text('of'), 'account' => $this->text('account'), 'date' => $date];
                $message->subject(__('Security alert: a new API token for :account', $facts))
                    ->line(__(':name made the API token “:token” for :account on :date. A program that has it can do this in the account:', $facts));

                foreach ($this->scopes() as $scope) {
                    $message->line('– '.$scope->label());
                }

                $message->line(__('If nobody you work with did this, revoke the token now and change your passwords.'))
                    ->action(__('See the API tokens'), route('account.api'));
                break;

            case SecurityAlerts::API_TOKEN_NEW_ADDRESS:
                $facts = ['token' => $this->text('token'), 'name' => $this->text('of'), 'account' => $this->text('account'), 'date' => $date, 'ip' => $this->text('ip')];
                $message->subject(__('Security alert: an API token was used from a new address'))
                    ->line(__('The API token “:token” of :name for :account was used from the IP address :ip for the first time, on :date.', $facts))
                    ->line(__('If that is a computer of yours, you don’t need to do anything. If you don’t know the address, somebody else may have the token: revoke it now.'))
                    ->line(__('A token can be made to work from your own addresses only.'))
                    ->action(__('See the API tokens'), route('account.api'));
                break;

            case SecurityAlerts::API_TOKEN_REVOKED:
                $facts = ['token' => $this->text('token'), 'name' => $this->text('by'), 'account' => $this->text('account'), 'date' => $date];
                $message->subject(__('The API token “:token” was revoked', $facts))
                    ->line($facts['name'] === ''
                        ? __(':brand support revoked the API token “:token” for :account on :date. Programs that still have it are turned away. Ask us if you want to know why.', $facts)
                        : __(':name revoked the API token “:token” for :account on :date. Programs that still have it are turned away.', $facts))
                    ->action(__('See the API tokens'), route('account.api'));
                break;

            case SecurityAlerts::WEBHOOK_ADDED:
                $facts = ['name' => $this->text('by'), 'account' => $this->text('account'), 'date' => $date, 'host' => $this->text('host')];
                $message->subject(__('Security alert: a new webhook for :account', $facts))
                    ->line(__(':name set up a webhook for :account on :date. From now on we tell :host what happens in the account, such as orders, domains and DNS changes.', $facts))
                    ->line(__('If nobody you work with did this, remove the webhook now and change your passwords.'))
                    ->action(__('See the webhooks'), route('account.api'));
                break;

            case SecurityAlerts::WEBHOOK_REMOVED:
                $facts = ['account' => $this->text('account'), 'date' => $date, 'host' => $this->text('host')];
                $message->subject(__('The webhook at :host is removed.', $facts))
                    ->line(__(':brand support removed the webhook at :host from :account on :date. That server no longer hears what happens in the account. Ask us if you want to know why.', $facts))
                    ->action(__('See the webhooks'), route('account.api'));
                break;

            case SecurityAlerts::EMAIL_CHANGED:
                $facts = ['name' => $this->text('user'), 'from' => $this->text('from'), 'to' => $this->text('to'), 'date' => $date];
                $message->subject(__('Security alert: :name signs in with another email address', $facts))
                    ->line(__('The email address of :name was changed from :from to :to on :date.', $facts))
                    ->line(__('Links to choose a new password go to the new address from now on.'))
                    ->line(__('If you or someone you work with did this, you don’t need to do anything. If not, contact us straight away.'))
                    ->action(__('Contact us'), route('support.create', ['locale' => app()->getLocale()]));
                break;

            case SecurityAlerts::PASSWORD_CHANGED:
                $ip = $this->text('ip');
                $isStaff = $notifiable instanceof User && $notifiable->is_staff;
                $message->subject(__('Security alert: your password was changed'))
                    ->line($ip === ''
                        ? __('The password of your :brand account was changed on :date.', ['date' => $date])
                        : __('The password of your :brand account was changed on :date, from the IP address :ip.', ['date' => $date, 'ip' => $ip]))
                    ->line(__('Everyone who was signed in with the old password has been signed out.'))
                    ->line(__('If this wasn’t you, choose a new password now and contact us.'))
                    ->action(__('Choose a new password'), $isStaff ? url('/admin/password-reset/request') : route('password.request'));
                break;

            case SecurityAlerts::MEMBER_ADDED:
            case SecurityAlerts::MEMBER_ROLE_CHANGED:
                $role = AccountRole::tryFrom($this->text('role'));
                $facts = ['by' => $this->text('by'), 'name' => $this->text('name'), 'email' => $this->text('email'), 'account' => $this->text('account'), 'role' => $role?->label() ?? '?', 'date' => $date];
                $message->subject($this->kind === SecurityAlerts::MEMBER_ADDED
                    ? __('Security alert: :name was added to :account', $facts)
                    : __('Security alert: :name has another role in :account', $facts))
                    ->line($this->kind === SecurityAlerts::MEMBER_ADDED
                        ? __(':by added :name (:email) to :account on :date. Role: :role.', $facts)
                        : __(':by gave :name (:email) another role in :account on :date. Role: :role.', $facts));

                if ($role === AccountRole::Owner) {
                    $message->line(__('An owner can do everything in the account: give its domains away, spend its credit and remove the other members.'));
                }

                $message->line(__('If you or someone you work with did this, you don’t need to do anything. If not, contact us straight away.'))
                    ->action(__('See who is in the account'), route('account.team'));
                break;

            case SecurityAlerts::MAIL_FORWARDED:
                $facts = ['name' => $this->text('by'), 'address' => $this->text('address'), 'mailboxes' => $this->hosts('after'), 'date' => $date];
                $message->subject(__('Security alert: email to :address goes to another mailbox', $facts))
                    ->line(__(':name set up forwarding on :date. Email to :address now goes to: :mailboxes', $facts))
                    ->line(__('Whoever reads that mailbox gets everything written to the address, links to choose new passwords included.'))
                    ->line(__('If you or someone you work with did this, you don’t need to do anything. If not, contact us straight away.'));
                $this->openDomain($message);
                break;

            case SecurityAlerts::MAIL_SERVERS_CHANGED:
                $facts = ['name' => $this->text('by'), 'domain' => $domain, 'servers' => $this->hosts('after'), 'date' => $date];
                $message->subject(__('Security alert: email to :domain goes to other servers', $facts))
                    ->line($facts['name'] === ''
                        ? __('The domain’s mail servers (MX records) were changed on :date. Email to :domain now goes to: :servers', $facts)
                        : __(':name changed the domain’s mail servers (MX records) on :date. Email to :domain now goes to: :servers', $facts))
                    ->line(__('If you or someone you work with did this, you don’t need to do anything. If not, contact us straight away.'));
                $this->openDomain($message);
                break;

            default:
                $name = $this->text('user');
                $email = $this->text('email');
                $message->subject(__('Security alert: two-factor authentication was turned off for :name', ['name' => $name]))
                    ->line(($this->details['by_staff'] ?? false) === true
                        ? __(':brand support removed two-factor authentication from :name (:email) on :date, after an account recovery.', ['name' => $name, 'email' => $email, 'date' => $date])
                        : __('Two-factor authentication was turned off for :name (:email) on :date.', ['name' => $name, 'email' => $email, 'date' => $date]))
                    ->line(__('Until it is turned on again, a password alone is enough to sign in as them.'))
                    ->line(__('If you or someone you work with did this, you don’t need to do anything. If not, contact us straight away.'))
                    ->action(__('Open your account'), route('account'));
        }

        return $message;
    }

    /**
     * Only while the request can still be denied, and only for someone who may deny it.
     */
    private function denyUrl(object $notifiable): ?string
    {
        if ($this->transferAwayRequest === null || ! $notifiable instanceof User) {
            return null;
        }

        $request = TransferAwayRequest::query()->where('uuid', $this->transferAwayRequest)->first();

        if ($request === null || $request->status !== TransferAwayStatus::Pending) {
            return null;
        }

        return SecurityLinks::transferAway($request, $notifiable);
    }

    private function openDomain(MailMessage $message): void
    {
        if ($this->domain !== null) {
            $message->action(__('Open the domain'), route('account.domains.show', ['domain' => $this->domain]));
        }
    }

    private function source(): string
    {
        return $this->text('source') === 'registry'
            ? __('The change was made at the registry, outside :brand.')
            : __('The change was made through your :brand account.');
    }

    private function hosts(string $key): string
    {
        $hosts = $this->details[$key] ?? [];
        $hosts = is_array($hosts) ? array_filter($hosts, is_string(...)) : [];

        return $hosts === [] ? '–' : implode(', ', $hosts);
    }

    /**
     * @return list<ApiScope>
     */
    private function scopes(): array
    {
        $scopes = $this->details['scopes'] ?? [];

        return is_array($scopes) ? array_values(array_filter(array_map(fn (mixed $scope): ?ApiScope => is_string($scope) ? ApiScope::tryFrom($scope) : null, $scopes))) : [];
    }

    private function domains(int $count): string
    {
        $domains = $this->details['domains'] ?? [];
        $names = array_map(fn (string $domain): string => LocaleFormat::domain($domain), is_array($domains) ? array_values(array_filter($domains, is_string(...))) : []);

        return implode(', ', $names).($count > count($names) ? ' …' : '');
    }

    private function text(string $key): string
    {
        $value = $this->details[$key] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }

    private function date(): string
    {
        try {
            return LocaleFormat::dateTime(CarbonImmutable::parse($this->text('at') ?: 'now'));
        } catch (Throwable) {
            return LocaleFormat::dateTime(CarbonImmutable::now());
        }
    }
}
