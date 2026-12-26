<?php

namespace App\Invitations;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Order;
use App\Privacy\IpAddress;
use Illuminate\Support\Str;

/**
 * Whether two accounts belong to one and the same person (P71), who would be paying themselves for an invitation.
 *
 * The same member, email address, phone number or business settles it. The same internet address doesn't: a family, an office and
 * a mobile operator's customers share one, so then a person looks. Nobody outside is asked about anybody.
 */
class SamePerson
{
    public function sign(Account $inviter, Account $invited, ?Order $order = null): ?Doubt
    {
        if ($inviter->users()->whereIn('users.id', $invited->users()->pluck('users.id'))->exists()) {
            return new Doubt('member', 'Somebody is a member of both accounts.', true);
        }

        foreach ([
            'email' => ['Both accounts have the email address %s.', self::emails(...)],
            'phone' => ['Both accounts have the phone number %s.', self::phones(...)],
            'business' => ['Both accounts are for the business %s.', self::businesses(...)],
        ] as $reason => [$text, $of]) {
            $shared = array_values(array_intersect($of($inviter), $of($invited)));

            if ($shared !== []) {
                return new Doubt($reason, sprintf($text, $shared[0]), true);
            }
        }

        $shared = array_intersect_key(self::addresses($inviter), self::addresses($invited, $order));

        return $shared === [] ? null : new Doubt('address', sprintf('Both accounts have been used from %s.', reset($shared)), false);
    }

    /**
     * Of members and holders, without what can be added to one address to make many of it.
     *
     * @return list<string>
     */
    private static function emails(Account $account): array
    {
        $emails = [...$account->users()->pluck('email'), ...$account->contacts()->own()->pluck('email')];

        return array_values(array_unique(array_filter(array_map(function (mixed $email): string {
            $email = mb_strtolower(trim((string) $email));
            $name = Str::before(Str::beforeLast($email, '@'), '+');
            $host = Str::afterLast($email, '@');

            return in_array($host, ['gmail.com', 'googlemail.com'], true) ? str_replace('.', '', $name).'@gmail.com' : "{$name}@{$host}";
        }, $emails), fn (string $email): bool => preg_match('/^[^@]+@[^@]+$/', $email) === 1)));
    }

    /**
     * @return list<string>
     */
    private static function phones(Account $account): array
    {
        $phones = array_map(fn (mixed $phone): string => (string) preg_replace('/[^0-9+]/', '', (string) $phone), $account->contacts()->own()->pluck('phone')->all());

        return array_values(array_unique(array_filter($phones, fn (string $phone): bool => strlen($phone) >= 8)));
    }

    /**
     * With the country's letters in front, as a VAT ID has them: two countries give the same number to different businesses, and in
     * many a VAT ID is the business ID behind those letters.
     *
     * @return list<string>
     */
    private static function businesses(Account $account): array
    {
        $tidy = fn (mixed $id): string => mb_strtoupper((string) preg_replace('/[^\pL\pN]/u', '', (string) $id));
        $ids = [$tidy($account->getAttribute('vat_id'))];

        foreach ($account->contacts()->own()->whereNotNull('registration_number')->get(['registration_number', 'country_code']) as $holder) {
            $id = $tidy($holder->getAttribute('registration_number'));
            $country = $tidy($holder->getAttribute('country_code'));
            $ids[] = str_starts_with($id, $country) ? $id : $country.$id;
        }

        return array_values(array_unique(array_filter($ids, fn (string $id): bool => strlen($id) >= 6)));
    }

    /**
     * Where an account was used from lately: what one subscriber has => an address of theirs.
     *
     * @return array<string, string>
     */
    private static function addresses(Account $account, ?Order $order = null): array
    {
        $members = $account->users()->get(['users.id', 'last_login_ip']);
        $found = [
            $order?->risk_ip,
            ...$account->orders()->latest('id')->limit(100)->pluck('risk_ip'),
            ...$members->pluck('last_login_ip'),
            ...AuditLog::query()->whereIn('user_id', $members->pluck('id'))->where('created_at', '>=', now()->subMonths(3))->whereNotNull('ip')->distinct()->limit(500)->pluck('ip'),
        ];
        $addresses = [];

        foreach ($found as $ip) {
            // An address that was shortened for privacy names a network, not a subscriber.
            if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                $addresses['ip:'.IpAddress::subscriber($ip)] = $ip;
            }
        }

        return $addresses;
    }
}
