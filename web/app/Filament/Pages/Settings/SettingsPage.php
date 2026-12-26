<?php

namespace App\Filament\Pages\Settings;

use App\Enums\StaffAbility;
use App\Filament\Auth\FreshCode;
use App\Models\NodeStatus;
use App\Models\User;
use App\Node\NodeSecretForwarder;
use App\Settings\MissingSettingException;
use App\Settings\SettingDefinition;
use App\Settings\SettingsGroup;
use App\Settings\SettingsRepository;
use App\Settings\SettingType;
use App\Support\Audit;
use App\Support\StaffAccess;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\OneTimeCodeInput;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;
use LogicException;

/**
 * One admin page per settings group. Secrets are write-only, every save needs a fresh authenticator code,
 * switching a sandbox to live needs explicit confirmation, and changes are audited by key name only.
 *
 * @property-read Schema $form Provided by Filament's InteractsWithSchemas (magic getter).
 */
abstract class SettingsPage extends Page
{
    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * What the page was opened with (never a secret), so a save can tell which fields were changed on it.
     *
     * @var array<string, mixed>
     */
    #[Locked]
    public array $openedWith = [];

    /**
     * @return class-string<SettingsGroup>
     */
    abstract protected static function group(): string;

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return static::group()::label();
    }

    public function getTitle(): string
    {
        return __('Settings').' · '.static::group()::label();
    }

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->is_staff && $user->hasStaffMultiFactor()
            && StaffAccess::allows(StaffAbility::Configure, $user);
    }

    public function mount(): void
    {
        $this->showStored();
    }

    private function showStored(): void
    {
        $this->openedWith = $this->currentState();
        $this->form->fill($this->openedWith);
    }

    public function form(Schema $schema): Schema
    {
        $sections = [];

        foreach (static::editableDefinitions() as $definition) {
            $sections[$definition->section][] = $this->field($definition);
        }

        $components = [];

        foreach ($sections as $title => $fields) {
            $components[] = Section::make(__($title))->schema($fields)->columns(2);
        }

        return $schema->components($components)->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedSchema::make('form'),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->testConnectionAction(),
            $this->removeSecretAction(),
            ...$this->extraHeaderActions(),
            $this->saveAction(),
        ];
    }

    /**
     * @return list<Action>
     */
    protected function extraHeaderActions(): array
    {
        return [];
    }

    /**
     * Hook for pages with extra rules before anything is stored: returns what to store. Call $action->halt() to stop,
     * but only when nothing at all may be saved.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    protected function beforeSave(array $state, Action $action): array
    {
        return $state;
    }

    /**
     * Hook for pages that must tell something else once settings have changed.
     *
     * @param  list<string>  $changed  The keys that changed
     */
    protected function afterSave(array $changed): void {}

    /**
     * Integrations override this with a real connection test. By default: are the required settings filled in?
     */
    protected function testConnection(): void
    {
        $group = app(static::group());
        $sections = array_values(array_unique(array_map(
            fn (SettingDefinition $definition): string => $definition->section,
            static::editableDefinitions(),
        )));

        $lines = [];
        $complete = true;

        foreach ($sections as $section) {
            $missing = $group->missingRequired($section);
            $complete = $complete && $missing === [];
            $lines[] = $missing === []
                ? __(':section: complete', ['section' => __($section)])
                : __(':section: missing :settings', ['section' => __($section), 'settings' => implode(', ', $missing)]);
        }

        $notification = Notification::make()
            ->title(__('Configuration check'))
            ->body(implode(' · ', $lines))
            ->persistent();

        ($complete ? $notification->success() : $notification->warning())->send();
    }

    protected function saveAction(): Action
    {
        return Action::make('save')
            ->label(__('Save changes'))
            // The page's own fields come first: an error in one would hide behind the code window, with the code spent.
            ->beforeFormFilled(function (): void {
                $this->form->validate();
            })
            ->modalHeading(__('Confirm with your authenticator app'))
            ->modalDescription(__('Enter the current code from your authenticator app to save these settings.'))
            ->modalSubmitActionLabel(__('Save'))
            ->schema([
                OneTimeCodeInput::make('code')
                    ->label(__('Authenticator code'))
                    ->required(),
                Toggle::make('confirm_live')
                    ->label(__('Yes, switch to live mode (real money or real registry changes)')),
            ])
            ->action(function (array $data, Action $action): void {
                $this->save($data, $action);
            });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function save(array $data, Action $action): void
    {
        $user = $this->staff();

        if (! $this->codeIsValid((string) ($data['code'] ?? ''), $user)) {
            Notification::make()->danger()->title(__('That code is not valid. Nothing was saved.'))->send();
            $action->halt();
        }

        /** @var array<string, mixed> $state */
        $state = $this->form->getState();
        $state = $this->withStoredWhereUntouched($state);

        // Secrets for the EPP worker on node are sealed and sent there, never stored here. Check that node can take
        // them before anything is saved.
        $nodeSecrets = [];
        $nodeSecretLabels = [];

        foreach (static::editableDefinitions() as $definition) {
            $value = $state[$definition->key] ?? null;

            if ($definition->type === SettingType::NodeSecret && is_string($value) && $value !== '') {
                $nodeSecrets[$definition->key] = $value;
                $nodeSecretLabels[] = $definition->label;
            }
        }

        if ($nodeSecrets !== []) {
            $reason = app(NodeSecretForwarder::class)->unavailableReason();

            if ($reason !== null) {
                foreach (array_keys($nodeSecrets) as $key) {
                    $this->data[$key] = null;
                }

                Notification::make()
                    ->danger()
                    ->title(__(':settings not sent to node. Nothing was saved.', ['settings' => implode(', ', $nodeSecretLabels)]))
                    ->body($reason)
                    ->persistent()
                    ->send();
                $action->halt();
            }
        }

        $switchedToLive = $this->liveSwitches($state);

        if ($switchedToLive !== [] && ! (bool) ($data['confirm_live'] ?? false)) {
            Notification::make()
                ->warning()
                ->title(__('Switching to live needs your confirmation. Nothing was saved.'))
                ->body(implode(', ', $switchedToLive))
                ->persistent()
                ->send();
            $action->halt();
        }

        $state = $this->beforeSave($state, $action);

        $group = app(static::group());
        $repository = app(SettingsRepository::class);
        $changed = [];

        foreach (static::editableDefinitions() as $definition) {
            $new = $state[$definition->key] ?? null;

            if ($definition->type === SettingType::NodeSecret) {
                if (isset($nodeSecrets[$definition->key])) {
                    app(NodeSecretForwarder::class)->forward($definition->key, $nodeSecrets[$definition->key], $user);
                    $this->data[$definition->key] = null;
                    $changed[] = $definition->key;
                }

                continue;
            }

            if ($definition->type === SettingType::Secret) {
                if (blank($new) || ! is_scalar($new)) {
                    continue; // Empty means: keep the stored secret.
                }

                $repository->set($group::key(), $definition->key, (string) $new, $user, secret: true);
                $changed[] = $definition->key;

                continue;
            }

            $new = $this->normalise($definition, $new);

            if ($new === $this->normalise($definition, $group->value($definition->key))) {
                continue;
            }

            $repository->set($group::key(), $definition->key, $new, $user);
            $changed[] = $definition->key;
        }

        if ($changed === []) {
            $this->showStored();
            Notification::make()->title(__('Nothing changed.'))->send();

            return;
        }

        Audit::record('settings.changed', $user, [
            'group' => $group::key(),
            'keys' => $changed,
            'switched_to_live' => $switchedToLive,
        ]);

        $this->afterSave($changed);
        $this->showStored();

        Notification::make()
            ->success()
            ->title(__('Settings saved.'))
            ->body($nodeSecrets === [] ? null : __('Sent encrypted to the EPP worker on node. It confirms within a minute; the field then shows the confirmation.'))
            ->send();
    }

    protected function testConnectionAction(): Action
    {
        return Action::make('testConnection')
            ->label(__('Test connection'))
            ->color('gray')
            ->action(function (): void {
                try {
                    $this->testConnection();
                } catch (MissingSettingException $exception) {
                    Notification::make()
                        ->danger()
                        ->title(__('Test failed'))
                        ->body($exception->getMessage())
                        ->persistent()
                        ->send();
                }
            });
    }

    protected function removeSecretAction(): Action
    {
        return Action::make('removeSecret')
            ->label(__('Remove a secret'))
            ->color('danger')
            ->visible(fn (): bool => $this->storedSecretOptions() !== [])
            ->schema([
                Select::make('key')
                    ->label(__('Secret'))
                    ->options(fn (): array => $this->storedSecretOptions())
                    ->required(),
                OneTimeCodeInput::make('code')
                    ->label(__('Authenticator code'))
                    ->required(),
            ])
            ->action(function (array $data, Action $action): void {
                $user = $this->staff();

                if (! $this->codeIsValid((string) ($data['code'] ?? ''), $user)) {
                    Notification::make()->danger()->title(__('That code is not valid. Nothing was removed.'))->send();
                    $action->halt();
                }

                $key = (string) ($data['key'] ?? '');

                if (! array_key_exists($key, $this->storedSecretOptions())) {
                    $action->halt();
                }

                app(SettingsRepository::class)->forget(static::group()::key(), $key, $user);
                Audit::record('settings.secret_removed', $user, ['group' => static::group()::key(), 'key' => $key]);

                $this->showStored();

                Notification::make()->success()->title(__('Secret removed.'))->send();
            });
    }

    /**
     * @return list<SettingDefinition>
     */
    protected static function editableDefinitions(): array
    {
        return array_values(array_filter(
            static::group()::definitions(),
            fn (SettingDefinition $definition): bool => ! $definition->internal,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    protected function currentState(): array
    {
        $group = app(static::group());
        $state = [];

        foreach (static::editableDefinitions() as $definition) {
            $value = $definition->isSecret() ? null : $group->value($definition->key);
            $state[$definition->key] = $definition->type === SettingType::Choices
                ? array_values(array_intersect(explode(',', is_string($value) ? $value : ''), array_keys($definition->options)))
                : $value;
        }

        return $state;
    }

    protected function field(SettingDefinition $definition): Field
    {
        $field = match ($definition->type) {
            SettingType::Boolean => Toggle::make($definition->key),
            SettingType::Select => Select::make($definition->key)->options($definition->options),
            SettingType::Choices => CheckboxList::make($definition->key)->options($definition->options),
            SettingType::Textarea => Textarea::make($definition->key)->rows(3),
            SettingType::Integer => TextInput::make($definition->key)->integer(),
            SettingType::Email => TextInput::make($definition->key)->email(),
            SettingType::Url => TextInput::make($definition->key)->url(),
            SettingType::Secret, SettingType::NodeSecret => TextInput::make($definition->key)
                ->password()
                ->autocomplete('new-password')
                ->placeholder($this->secretStatus($definition)),
            SettingType::Text => TextInput::make($definition->key),
        };

        return $field
            ->label($definition->label)
            ->helperText($definition->help)
            ->rules($definition->rules);
    }

    protected function secretStatus(SettingDefinition $definition): string
    {
        if ($definition->type === SettingType::NodeSecret) {
            $applied = NodeStatus::current()?->secret($definition->key);

            if ($applied !== null) {
                return __('On node since :date (fingerprint :fingerprint). Never stored on this server.', [
                    'date' => Carbon::parse($applied['applied_at'])->toDateTimeString(),
                    'fingerprint' => $applied['fingerprint'],
                ]);
            }

            return app(NodeSecretForwarder::class)->isWaiting($definition->key)
                ? __('Sent to node, waiting for its confirmation.')
                : __('Not set on node. Never stored on this server.');
        }

        $meta = app(SettingsRepository::class)->meta(static::group()::key(), $definition->key);

        if ($meta === null) {
            return __('Not set');
        }

        $by = $meta['updated_by'] !== null ? User::query()->whereKey($meta['updated_by'])->value('email') : null;

        return __('Set :date:by, ends in :end. Leave empty to keep it.', [
            'date' => $meta['updated_at']?->toDateString() ?? '',
            'by' => is_string($by) ? ' '.__('by :user', ['user' => $by]) : '',
            'end' => $meta['fingerprint'] ?? '…',
        ]);
    }

    /**
     * @return array<string, string>
     */
    protected function storedSecretOptions(): array
    {
        $repository = app(SettingsRepository::class);
        $options = [];

        foreach (static::editableDefinitions() as $definition) {
            if ($definition->type === SettingType::Secret && $repository->has(static::group()::key(), $definition->key)) {
                $options[$definition->key] = $definition->label;
            }
        }

        return $options;
    }

    /**
     * A field nobody touched on this page counts with the value stored now, not with the one the page was opened with:
     * a page left open must not put back what another one has changed since.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function withStoredWhereUntouched(array $state): array
    {
        $group = app(static::group());

        foreach (static::editableDefinitions() as $definition) {
            $entered = $this->normalise($definition, $state[$definition->key] ?? null);

            if (! $definition->isSecret() && $entered === $this->normalise($definition, $this->openedWith[$definition->key] ?? null)) {
                $state[$definition->key] = $group->value($definition->key);
            }
        }

        return $state;
    }

    /**
     * Labels of sandbox/test switches that this save would turn off (i.e. switch to live).
     *
     * @param  array<string, mixed>  $state
     * @return list<string>
     */
    protected function liveSwitches(array $state): array
    {
        $group = app(static::group());
        $labels = [];

        foreach (static::editableDefinitions() as $definition) {
            if ($definition->isSandboxSwitch && (bool) $group->value($definition->key) && ! (bool) ($state[$definition->key] ?? true)) {
                $labels[] = $definition->label;
            }
        }

        return $labels;
    }

    protected function normalise(SettingDefinition $definition, mixed $value): mixed
    {
        return match ($definition->type) {
            SettingType::Boolean => (bool) $value,
            SettingType::Integer => is_numeric($value) ? (int) $value : null,
            SettingType::Choices => is_array($value) ? self::chosen($definition, $value) : (is_string($value) ? $value : null),
            default => is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null,
        };
    }

    /**
     * The chosen options in their own order, so that the same choice is always the same text.
     *
     * @param  array<array-key, mixed>  $chosen
     */
    private static function chosen(SettingDefinition $definition, array $chosen): string
    {
        $keys = array_values(array_intersect(array_keys($definition->options), $chosen));

        return $keys === [] ? 'none' : implode(',', $keys);
    }

    protected function codeIsValid(string $code, User $user): bool
    {
        return FreshCode::accepts($code, $user);
    }

    protected function staff(): User
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User || ! $user->is_staff) {
            throw new LogicException('Settings can only be changed by staff.');
        }

        return $user;
    }
}
