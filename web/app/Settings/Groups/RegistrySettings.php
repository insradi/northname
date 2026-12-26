<?php

namespace App\Settings\Groups;

use App\Settings\SettingDefinition;
use App\Settings\SettingsGroup;
use App\Settings\SettingType;

class RegistrySettings extends SettingsGroup
{
    public static function key(): string
    {
        return 'registries';
    }

    public static function label(): string
    {
        return __('Registries');
    }

    public static function definitions(): array
    {
        return [
            new SettingDefinition('dynadot_api_key', __('Dynadot API key'), SettingType::Secret, 'Dynadot', required: true),
            new SettingDefinition('dynadot_sandbox', __('Use the Dynadot sandbox'), SettingType::Boolean, 'Dynadot', default: true, isSandboxSwitch: true),
            new SettingDefinition(
                'dynadot_low_balance_eur',
                __('Warn when the Dynadot balance falls below (€)'),
                SettingType::Integer,
                'Dynadot',
                default: 50,
                help: __('Dynadot pays for registrations from a prepaid balance. Checked daily.'),
                rules: ['integer', 'between:0,100000'],
            ),

            new SettingDefinition('fi_epp_host', __('EPP host'), SettingType::Text, 'Traficom EPP (.fi)', required: true, default: 'epp.domain.fi'),
            new SettingDefinition('fi_epp_port', __('EPP port'), SettingType::Integer, 'Traficom EPP (.fi)', default: 700, rules: ['integer', 'between:1,65535']),
            new SettingDefinition('fi_epp_registrar_id', __('Registrar ID'), SettingType::Text, 'Traficom EPP (.fi)', required: true),
            new SettingDefinition('fi_epp_username', __('EPP username'), SettingType::Text, 'Traficom EPP (.fi)', required: true),
            new SettingDefinition(
                'fi_epp_password',
                __('EPP password'),
                SettingType::NodeSecret,
                'Traficom EPP (.fi)',
                required: true,
                help: __('Sent sealed to the EPP worker on node, which confirms it. Never stored on this server. Node must be online.'),
            ),
            new SettingDefinition('fi_epp_sandbox', __('Use the Traficom EPP sandbox'), SettingType::Boolean, 'Traficom EPP (.fi)', default: true, isSandboxSwitch: true),

            new SettingDefinition('ax_task_due_hours', __('Hours to complete a manual .ax task'), SettingType::Integer, '.ax manual queue', default: 24, rules: ['integer', 'between:1,168']),

            // OVH (P28). The three credentials belong together: a consumer key is issued for one application.
            new SettingDefinition('ovh_application_key', __('Application key'), SettingType::Text, 'OVH', required: true),
            new SettingDefinition('ovh_application_secret', __('Application secret'), SettingType::Secret, 'OVH', required: true),
            new SettingDefinition(
                'ovh_consumer_key',
                __('Consumer key'),
                SettingType::Secret,
                'OVH',
                required: true,
                help: __('Needs rights on /domain*, /me/contact*, /order/* and /me/order*. `registry:ovh-check` lists what it actually has.'),
            ),
            new SettingDefinition(
                'ovh_api_host',
                __('OVH API host'),
                SettingType::Url,
                'OVH',
                default: 'https://api.eu.ovhcloud.com/v1',
                help: __('The European API. Use the endpoint that issued the keys; a key from another endpoint will not work.'),
                rules: ['url:https'],
            ),
            new SettingDefinition(
                'ovh_subsidiary',
                __('OVH subsidiary'),
                SettingType::Text,
                'OVH',
                default: 'FI',
                help: __('Which OVH company the account buys from. It decides the currency and the prices OVH quotes.'),
                rules: ['regex:/^[A-Z]{2}$/'],
            ),
            new SettingDefinition(
                'ovh_account_nic',
                __('Account NIC handle'),
                SettingType::Text,
                'OVH',
                help: __('The shop’s own OVH handle (e.g. ab12345-ovh), used only where OVH insists on an account for the admin or technical role. The holder is always the customer.'),
            ),
            new SettingDefinition(
                'ovh_low_balance_eur',
                __('Warn when the OVH balance falls below (€)'),
                SettingType::Integer,
                'OVH',
                default: 50,
                help: __('OVH charges the account for every order. Checked daily.'),
                rules: ['integer', 'between:0,100000'],
            ),

            // Names somebody else has, which customers have us watch (P65).
            new SettingDefinition(
                'watched_names_per_account',
                __('Names an account may watch'),
                SettingType::Integer,
                'Watched names',
                default: 25,
                help: __('Customers can have us watch names somebody else has, and hear when one becomes free. Each name is a question to its registry every night.'),
                rules: ['integer', 'between:1,500'],
            ),
        ];
    }

    public function dynadotApiKey(): string
    {
        return $this->requiredString('dynadot_api_key');
    }

    public function dynadotSandbox(): bool
    {
        return $this->bool('dynadot_sandbox');
    }

    public function dynadotLowBalanceCents(): int
    {
        return ($this->int('dynadot_low_balance_eur') ?? 50) * 100;
    }

    public function fiEppHost(): string
    {
        return $this->requiredString('fi_epp_host');
    }

    public function fiEppPort(): int
    {
        return $this->int('fi_epp_port') ?? 700;
    }

    public function fiEppRegistrarId(): string
    {
        return $this->requiredString('fi_epp_registrar_id');
    }

    public function fiEppUsername(): string
    {
        return $this->requiredString('fi_epp_username');
    }

    public function fiEppSandbox(): bool
    {
        return $this->bool('fi_epp_sandbox');
    }

    public function axTaskDueHours(): int
    {
        return $this->int('ax_task_due_hours') ?? 24;
    }

    public function ovhApplicationKey(): string
    {
        return $this->requiredString('ovh_application_key');
    }

    public function ovhApplicationSecret(): string
    {
        return $this->requiredString('ovh_application_secret');
    }

    public function ovhConsumerKey(): string
    {
        return $this->requiredString('ovh_consumer_key');
    }

    public function ovhApiHost(): string
    {
        return rtrim($this->string('ovh_api_host') ?? config()->string('northname.ovh.default_host'), '/');
    }

    public function ovhSubsidiary(): string
    {
        return strtoupper($this->string('ovh_subsidiary') ?? 'FI');
    }

    public function ovhAccountNic(): ?string
    {
        return $this->string('ovh_account_nic');
    }

    public function ovhLowBalanceCents(): int
    {
        return ($this->int('ovh_low_balance_eur') ?? config()->integer('northname.ovh.low_balance_eur')) * 100;
    }

    public function watchedNamesPerAccount(): int
    {
        return $this->int('watched_names_per_account') ?? 25;
    }

    public function ovhConfigured(): bool
    {
        return $this->missingRequired('OVH') === [];
    }
}
