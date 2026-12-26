<?php

namespace App\Demo;

use App\Enums\DomainStatus;
use App\Enums\RegistryOperationType;
use App\Models\DemoEmail;
use App\Models\Domain;
use App\Models\Order;
use App\Registry\Pipeline\OperationQueue;
use Database\Seeders\CatalogueSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Filling a demo and clearing it away (P76). Both ask first whether this can only be a demo: neither may ever touch a shop
 * that somebody runs.
 */
class DemoShop
{
    /** The example customer, whose account has domains in every state. */
    public const CUSTOMER = 'customer@demo.example';

    public const PASSWORD = 'demo-demo-demo';

    public function __construct(private readonly OperationQueue $queue) {}

    /**
     * @return string|null Why no demo can start here
     */
    public function cannotStart(): ?string
    {
        return match (true) {
            app()->environment('production') => 'This is production. A demo never runs here.',
            ! Demo::on() => 'infra/hosts.conf has no DEMO=yes, so this isn’t a demo.',
            ! DemoRegistry::isInUse() && (Domain::query()->exists() || Order::query()->exists()) => 'This shop has domains or orders. A demo starts in an empty one.',
            default => null,
        };
    }

    /**
     * What there is to look at: endings with prices, a seller, and a customer who has domains. Again is no harm.
     */
    public function start(): void
    {
        Artisan::call('db:seed', ['--class' => DemoSeeder::class, '--force' => true]);
    }

    /**
     * @return string|null Why there is nothing here that may be cleared away
     */
    public function cannotEnd(): ?string
    {
        return match (true) {
            app()->environment('production') => 'This is production. Nothing here is a demo’s.',
            ! DemoRegistry::isInUse() => 'No demo has run here, so there is nothing to clear away.',
            default => null,
        };
    }

    /**
     * Empties the shop: nothing of a demo may pass for real afterwards. Staff keep their sign-in.
     */
    public function end(): void
    {
        $staff = DB::table('users')->where('is_staff', true)->get()->map(fn (object $user): array => (array) $user)->all();

        Artisan::call('migrate:fresh', ['--force' => true]);
        DB::table('users')->insert($staff);
        Artisan::call('db:seed', ['--class' => CatalogueSeeder::class, '--force' => true]);
        Cache::flush();
    }

    /**
     * Every minute, while a demo runs: domains on their way here arrive, and old emails go.
     *
     * @return array{asked: int, forgotten: int}
     */
    public function tick(): array
    {
        $waiting = Domain::query()->where('status', DomainStatus::TransferPending->value)->with('tld')->get();

        foreach ($waiting as $domain) {
            if ($domain->tld !== null) {
                $this->queue->queue($domain->tld->backend, RegistryOperationType::TransferStatus, ['domain' => $domain->name], $domain, null, "demo_transfer:{$domain->id}:".now()->format('Y-m-d-H-i'));
            }
        }

        return [
            'asked' => $waiting->count(),
            'forgotten' => DemoEmail::query()->where('created_at', '<', now()->subDays(config()->integer('northname.demo.mail_days')))->delete(),
        ];
    }
}
