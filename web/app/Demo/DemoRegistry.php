<?php

namespace App\Demo;

use App\Registry\Data\Availability;
use App\Registry\Data\ContactSet;
use App\Registry\Data\DomainInfo;
use App\Registry\Data\DsData;
use App\Registry\Data\HolderChangeState;
use App\Registry\Data\Nameserver;
use App\Registry\Data\RegisterRequest;
use App\Registry\Data\RegistrySnapshot;
use App\Registry\Data\TransferAwayList;
use App\Registry\Data\TransferInfo;
use App\Registry\Data\TransferRequest;
use App\Registry\Data\TransferState;
use App\Registry\Fake\FakeBackend;
use App\Registry\HidesHolders;
use App\Registry\HoldsDomains;
use App\Registry\RegistryBackend;
use App\Registry\RegistryError;
use App\Registry\TransfersAway;
use App\Support\Brand;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * The registry of a demo (P76), in the place of every real one: nothing is ordered anywhere. It is the registry the tests
 * use, kept in the database from one request to the next (`demo_registry`, one row).
 *
 * Around it is a small world to try things in. Well-known names and those of one or two characters belong to somebody
 * else, and can be moved here with TRANSFER_CODE. A name with REFUSED in it is turned down, to see what happens then.
 */
class DemoRegistry implements HidesHolders, HoldsDomains, RegistryBackend, TransfersAway
{
    public const TRANSFER_CODE = 'demo-1234';

    public const REFUSED = 'refused';

    /** Names somebody else has, whatever the ending. */
    public const TAKEN = [
        'bank', 'book', 'books', 'cafe', 'car', 'cars', 'coffee', 'company', 'domain', 'domains', 'example', 'flower', 'flowers', 'food',
        'game', 'games', 'garden', 'hello', 'home', 'hotel', 'hotels', 'house', 'internet', 'kauppa', 'mail', 'market', 'music', 'news',
        'online', 'pizza', 'shop', 'sport', 'store', 'taxi', 'test', 'travel', 'water', 'weather', 'web', 'wine', 'work', 'world',
    ];

    public static function isSomebodyElses(string $domain): bool
    {
        $label = self::label($domain);

        return strlen($label) < 3 || in_array($label, self::TAKEN, true);
    }

    /**
     * A domain the shop has from the start, for the example customer.
     */
    public function hold(string $domain, CarbonImmutable $expiresAt, bool $inRedemption = false): void
    {
        $this->change(function (FakeBackend $registry) use ($domain, $expiresAt, $inRedemption): void {
            $registry->withDomain($domain, $expiresAt);
            $registry->setNameservers($domain, array_map(fn (string $host): Nameserver => new Nameserver($host), array_values(Brand::nameservers())));

            if ($inRedemption) {
                $registry->inRedemption($domain);
            }
        });
    }

    public function check(array $domains): array
    {
        return array_map(
            fn (Availability $answer): Availability => $answer->available && self::isSomebodyElses($answer->domain)
                ? new Availability($answer->domain, false, reason: 'in use')
                : $answer,
            $this->read()->check($domains),
        );
    }

    public function register(RegisterRequest $request): DomainInfo
    {
        if (str_contains(self::label($request->domain), self::REFUSED)) {
            throw RegistryError::permanent(RegistryError::INVALID_REQUEST, 'The demo registry turns down every name with "'.self::REFUSED.'" in it.');
        }

        if (self::isSomebodyElses($request->domain)) {
            throw RegistryError::permanent(RegistryError::DOMAIN_NOT_AVAILABLE, "{$request->domain} is not available for registration.");
        }

        return $this->change(fn (FakeBackend $registry): DomainInfo => $registry->register($request));
    }

    public function renew(string $domain, int $years, CarbonImmutable $currentExpiry): DomainInfo
    {
        return $this->change(fn (FakeBackend $registry): DomainInfo => $registry->renew($domain, $years, $currentExpiry));
    }

    public function restore(string $domain, CarbonImmutable $currentExpiry): DomainInfo
    {
        return $this->change(function (FakeBackend $registry) use ($domain, $currentExpiry): DomainInfo {
            // Time moves domains along here, and the made-up registry doesn't notice by itself.
            if ($registry->expiryOf($domain)?->isPast() === true && ! $registry->isInRedemption($domain)) {
                $registry->inRedemption($domain);
            }

            return $registry->restore($domain, $currentExpiry);
        });
    }

    public function transfer(TransferRequest $request): TransferInfo
    {
        return $this->change(function (FakeBackend $registry) use ($request): TransferInfo {
            if (self::isSomebodyElses($request->domain) && ! $registry->has($request->domain)) {
                $registry->transferable($request->domain, self::TRANSFER_CODE);
            }

            return $registry->transfer($request);
        });
    }

    /**
     * A domain on its way here has arrived when somebody next asks after it, which `demo:tick` does within a minute.
     */
    public function transferStatus(string $domain): TransferInfo
    {
        return $this->change(function (FakeBackend $registry) use ($domain): TransferInfo {
            if ($registry->transferStatus($domain)->state === TransferState::Pending) {
                $registry->completeTransfer($domain);
            }

            return $registry->transferStatus($domain);
        });
    }

    public function info(string $domain): DomainInfo
    {
        return $this->read()->info($domain);
    }

    public function setNameservers(string $domain, array $nameservers): void
    {
        $this->change(fn (FakeBackend $registry) => $registry->setNameservers($domain, $nameservers));
    }

    public function setContacts(string $domain, ContactSet $contacts): void
    {
        $this->change(fn (FakeBackend $registry) => $registry->setContacts($domain, $contacts));
    }

    public function changeHolder(string $domain, ContactSet $contacts, #[SensitiveParameter] ?string $key = null): HolderChangeState
    {
        return $this->change(fn (FakeBackend $registry): HolderChangeState => $registry->changeHolder($domain, $contacts, $key));
    }

    public function addDs(string $domain, DsData $ds): void
    {
        $this->change(fn (FakeBackend $registry) => $registry->addDs($domain, $ds));
    }

    public function removeDs(string $domain, DsData $ds): void
    {
        $this->change(fn (FakeBackend $registry) => $registry->removeDs($domain, $ds));
    }

    public function setLock(string $domain, bool $locked): void
    {
        $this->change(fn (FakeBackend $registry) => $registry->setLock($domain, $locked));
    }

    public function setPrivacy(string $domain, bool $hidden): void
    {
        $this->change(fn (FakeBackend $registry) => $registry->setPrivacy($domain, $hidden));
    }

    public function setHold(string $domain, bool $held): void
    {
        $this->change(fn (FakeBackend $registry) => $registry->setHold($domain, $held));
    }

    public function transfersAway(string $domain): TransferAwayList
    {
        return $this->read()->transfersAway($domain);
    }

    public function denyTransferAway(string $domain, string $reference): void
    {
        $this->change(fn (FakeBackend $registry) => $registry->denyTransferAway($domain, $reference));
    }

    public function authCode(string $domain): string
    {
        return $this->read()->authCode($domain);
    }

    public function listDomains(): array
    {
        return $this->read()->listDomains();
    }

    public function snapshot(array $domains, float $deadline): RegistrySnapshot
    {
        return $this->read()->snapshot($domains, $deadline);
    }

    /**
     * Whether a demo has ever run in this database.
     */
    public static function isInUse(): bool
    {
        return DB::table('demo_registry')->exists();
    }

    private static function label(string $domain): string
    {
        return strtolower(explode('.', trim($domain))[0]);
    }

    private function read(): FakeBackend
    {
        return self::unpack(DB::table('demo_registry')->value('state'));
    }

    /**
     * One change at a time, each on what the last one left. A refusal leaves everything as it was.
     *
     * @template T
     *
     * @param  Closure(FakeBackend): T  $change
     * @return T
     */
    private function change(Closure $change): mixed
    {
        DB::table('demo_registry')->insertOrIgnore(['id' => 1, 'state' => self::pack(new FakeBackend), 'updated_at' => now()]);

        return DB::transaction(function () use ($change): mixed {
            $registry = self::unpack(DB::table('demo_registry')->lockForUpdate()->value('state'));
            $answer = $change($registry);
            DB::table('demo_registry')->update(['state' => self::pack($registry), 'updated_at' => now()]);

            return $answer;
        });
    }

    /**
     * Encrypted like everything else that holds transfer codes, and so nobody but the app can have written it.
     */
    private static function pack(FakeBackend $registry): string
    {
        return Crypt::encryptString(serialize($registry));
    }

    private static function unpack(mixed $state): FakeBackend
    {
        $registry = is_string($state) ? unserialize(Crypt::decryptString($state)) : null;

        return $registry instanceof FakeBackend ? $registry : new FakeBackend;
    }
}
