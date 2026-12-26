<?php

namespace App\Filament\Pages;

use App\Models\ServiceBoxStatus;
use App\ServiceBox\BoxConfiguration;
use App\ServiceBox\ServiceBox;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

/**
 * How the service box is doing (P60), as it last said itself. Read-only: it fetches its configuration by itself, so
 * there is nothing to push from here. An installation without a box has no such page.
 */
class ServiceBoxPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedServerStack;

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'service-box';

    protected string $view = 'filament.pages.service-box';

    public static function canAccess(): bool
    {
        return parent::canAccess() && ServiceBox::inUse();
    }

    public static function getNavigationGroup(): ?string
    {
        return 'System';
    }

    public static function getNavigationLabel(): string
    {
        return 'Service box';
    }

    public function getTitle(): string
    {
        return 'Service box';
    }

    public function status(): ?ServiceBoxStatus
    {
        return ServiceBoxStatus::current();
    }

    /**
     * @return array{forwarding: string, parking: string, mail: string}
     */
    public function names(): array
    {
        return BoxConfiguration::ownHosts();
    }
}
