<?php

namespace App\Filament\Resources\MonitorChecks\Pages;

use App\Filament\Resources\MonitorChecks\MonitorCheckResource;
use App\Models\OutsideWatcher;
use App\Models\User;
use App\Monitoring\MonitoringAlerts;
use App\Monitoring\OutsideWatch;
use App\Settings\Groups\EmailSettings;
use App\Support\Audit;
use App\Support\ServerRole;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;

class ListMonitorChecks extends ListRecords
{
    protected static string $resource = MonitorCheckResource::class;

    /**
     * Who hears about failures, and which checks this environment runs.
     */
    public function getSubheading(): string
    {
        $to = app(EmailSettings::class)->alertTo();

        return 'Checked every five minutes. Alerts by email to '
            .($to === [] ? 'nobody yet (Settings → Email → "Monitoring alerts to")' : implode(', ', $to))
            .', and to owners here. '
            .(ServerRole::ownsServer() ? 'This environment also watches the server as a whole.' : 'The server as a whole is watched by '.ServerRole::owner().'.');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('sendTestAlert')
                ->label('Send a test alert')
                ->icon(Heroicon::OutlinedBellAlert)
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription('Sends a test alert to the addresses in Settings → Email → "Monitoring alerts to" and to the owners here.')
                ->action(function (): void {
                    $sent = app(MonitoringAlerts::class)->test(self::staff());

                    if ($sent === 0) {
                        Notification::make()->warning()->title('No email address to send to')->body('Add one in Settings → Email → "Monitoring alerts to". The owners got it here.')->send();

                        return;
                    }

                    Notification::make()->success()->title("Sent to {$sent} address(es).")->body('Admin → Email → Mail log shows what the mail server said.')->send();
                }),
            ActionGroup::make([
                Action::make('lookFromOutside')
                    ->label('Look from another machine')
                    ->icon(Heroicon::OutlinedEye)
                    ->modalDescription('A server that is gone tells nobody. A small script on any other Linux machine, at home or at another provider, looks at the shop every five minutes and tells you. The service box does it by itself.')
                    ->schema([
                        TextInput::make('name')
                            ->label('What you call that machine')
                            ->placeholder('home')
                            ->helperText('Small letters, digits and hyphens.')
                            ->required()
                            ->regex(OutsideWatch::NAME)
                            ->rules([fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                if ($value === OutsideWatch::BOX) {
                                    $fail('That is what the service box is called.');
                                }
                            }]),
                    ])
                    ->modalSubmitActionLabel('Show its settings')
                    ->action(function (array $data): void {
                        $watcher = OutsideWatcher::query()->firstOrCreate(['name' => (string) $data['name']]);
                        Audit::record('monitoring.outside_settings_shown', self::staff(), ['name' => $watcher->name]);
                        $this->replaceMountedAction('showOutsideSettings', ['name' => $watcher->name]);
                    }),
                Action::make('forgetOutsideWatcher')
                    ->label('Stop expecting a machine')
                    ->icon(Heroicon::OutlinedEyeSlash)
                    ->visible(fn (): bool => OutsideWatcher::query()->exists())
                    ->modalDescription('For one that no longer looks. If it does after all, it is expected again.')
                    ->schema([
                        Select::make('name')->label('Machine')->options(fn (): array => OutsideWatcher::query()->orderBy('name')->pluck('name', 'name')->all())->required(),
                    ])
                    ->action(function (array $data): void {
                        OutsideWatcher::query()->where('name', (string) $data['name'])->delete();
                        Audit::record('monitoring.outside_watcher_forgotten', self::staff(), ['name' => (string) $data['name']]);
                        Notification::make()->success()->title("{$data['name']} is no longer expected.")->send();
                    }),
            ])->label('From outside')->icon(Heroicon::OutlinedGlobeEuropeAfrica)->color('gray')->button()->dropdownWidth(Width::Small),
        ];
    }

    /**
     * The settings of a machine that looks from outside, ready to be put there.
     */
    public function showOutsideSettingsAction(): Action
    {
        return Action::make('showOutsideSettings')
            ->modalHeading(fn (array $arguments): string => 'Settings for '.self::machine($arguments))
            ->modalDescription(new HtmlString(<<<'HTML'
                <ol class="list-decimal space-y-1 ps-5 text-start">
                    <li>Copy <code>outside/watch.sh</code> from the project to that machine, and the text below into a file beside it, <code>watch.conf</code>, that only you can read (<code>chmod 600 watch.conf</code>).</li>
                    <li>Fill in how it tells you: email, push messages or both.</li>
                    <li>Try it: <code>bash watch.sh check watch.conf</code>, then <code>bash watch.sh test watch.conf</code>.</li>
                    <li>Have cron run it (<code>crontab -e</code>): <code>*/5 * * * * bash /path/to/watch.sh run /path/to/watch.conf</code></li>
                </ol>
                <p class="mt-2 text-start">More of it, and what to enter at an uptime service instead: <code>docs/runbooks/monitoring.md</code>.</p>
                HTML))
            ->fillForm(fn (array $arguments): array => ['settings' => app(OutsideWatch::class)->forMachine(self::machine($arguments))])
            ->schema([
                Textarea::make('settings')->hiddenLabel()->rows(32)->readOnly()->extraInputAttributes(['class' => 'font-mono text-xs', 'spellcheck' => 'false']),
            ])
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    private static function staff(): User
    {
        $staff = Filament::auth()->user();
        abort_unless($staff instanceof User, 403);

        return $staff;
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     */
    private static function machine(array $arguments): string
    {
        $name = $arguments['name'] ?? null;
        abort_unless(is_string($name) && preg_match(OutsideWatch::NAME, $name) === 1 && $name !== OutsideWatch::BOX, 404);

        return $name;
    }
}
