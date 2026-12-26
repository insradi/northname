<?php

namespace App\Providers\Filament;

use App\Filament\Auth\NorthnameAppAuthentication;
use App\Filament\InitialsAvatarProvider;
use App\Filament\NorthnameColors;
use App\Filament\StaffActions;
use App\Support\Brand;
use App\Support\StaffAccess;
use Filament\Actions\Action;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Vite;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    /**
     * Shown in the mono face everywhere (P45): domains, references and IDs, which are read character by character.
     */
    public const MONO_FIELDS = [
        'domain_name', 'unicode_name', 'domain.unicode_name', 'orderItem.domain_name', 'registryOperation.domain.unicode_name',
        'id', 'uuid', 'number', 'order.uuid', 'payment.uuid', 'paymentRequest.uuid', 'registryOperation.uuid', 'orderItem.id',
        'reference', 'gateway_reference', 'bank_reference', 'message_id', 'registry_id', 'full_number', 'statement_id',
        'account_iban', 'payout_iban', 'risk_ip', 'error_code', 'provider_id', 'service_id', 'snapshot',
    ];

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->brandName(Brand::name().' admin')
            // The shop's own mark (P46), built by `npm run brand`; served from our own domain like everything else.
            ->brandLogo(fn (): string => Brand::logo())
            ->darkModeBrandLogo(fn (): string => Brand::logo(dark: true))
            ->brandLogoHeight('1.6rem')
            ->favicon(asset('favicon.ico'))
            // Northname's look (P45): the storefront's colours and fonts, light and dark. The fonts are served from
            // here (the render hook below), never from a font service, and avatars are drawn here too.
            ->colors(NorthnameColors::all())
            ->font('Hanken Grotesk', provider: LocalFontProvider::class)
            ->monoFont('IBM Plex Mono', provider: LocalFontProvider::class)
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->renderHook(PanelsRenderHook::STYLES_AFTER, fn (): Htmlable => app(Vite::class)->fonts(['familjen-grotesk', 'hanken-grotesk', 'ibm-plex-mono']))
            // A demo says so here too (P76).
            ->renderHook(PanelsRenderHook::BODY_START, fn (): View => view('demo.admin-mark'))
            ->renderHook(PanelsRenderHook::FOOTER, fn (): View => view('filament.version'))
            ->defaultAvatarProvider(InitialsAvatarProvider::class)
            ->navigationGroups(['Support', 'Registry', 'Abuse', 'Billing', 'Catalogue', 'DNS', 'Email', 'Security', 'System', 'Settings'])
            ->login()
            ->passwordReset()
            // Staff must use an authenticator app; set-up is forced right after the first sign-in.
            // NorthnameAppAuthentication = Filament's provider with a fixed set-up QR code.
            ->multiFactorAuthentication([
                NorthnameAppAuthentication::make()
                    ->brandName(Brand::name())
                    ->recoverable()
                    ->recoveryCodeCount(8)
                    // A code is good for its own half minute and the ones beside it, not for the four minutes either way that Filament
                    // allows (P51).
                    ->codeWindow(1),
            ], isRequired: true)
            // Admin alerts (e.g. EPP worker offline) arrive as database notifications.
            ->databaseNotifications()
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            // The dashboard (P45) is the widgets in app/Filament/Widgets: what needs a person, money, today, health.
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }

    /**
     * The same formats on every list and detail page (P45): ISO-style dates, and the mono face for MONO_FIELDS.
     */
    public function boot(): void
    {
        // Staff roles (P55): every custom action needs the ability StaffActions names for it. Filament's own actions
        // (create, edit, delete) follow the resource's can*() methods instead.
        Action::configureUsing(function (Action $action): void {
            $ability = StaffActions::ABILITIES[(string) $action->getName()] ?? null;

            if ($ability !== null) {
                $action->authorize(StaffAccess::to($ability));
            }
        });

        Table::configureUsing(fn (Table $table): Table => $table
            ->defaultDateDisplayFormat('Y-m-d')
            ->defaultDateTimeDisplayFormat('Y-m-d H:i'));
        Schema::configureUsing(fn (Schema $schema): Schema => $schema
            ->defaultDateDisplayFormat('Y-m-d')
            ->defaultDateTimeDisplayFormat('Y-m-d H:i'));

        TextColumn::configureUsing(function (TextColumn $column): void {
            if (in_array($column->getName(), self::MONO_FIELDS, true)) {
                $column->fontFamily(FontFamily::Mono);
            }
        });
        TextEntry::configureUsing(function (TextEntry $entry): void {
            if (in_array($entry->getName(), self::MONO_FIELDS, true)) {
                $entry->fontFamily(FontFamily::Mono);
            }
        });
    }
}
