<?php

use App\Providers\AppServiceProvider;
use App\Providers\DemoServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\HorizonServiceProvider;
use App\Providers\SettingsServiceProvider;

return [
    AppServiceProvider::class,
    DemoServiceProvider::class,
    SettingsServiceProvider::class,
    AdminPanelProvider::class,
    FortifyServiceProvider::class,
    HorizonServiceProvider::class,
];
