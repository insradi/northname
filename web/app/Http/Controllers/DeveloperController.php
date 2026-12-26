<?php

namespace App\Http\Controllers;

use App\Api\Spec\Endpoints;
use App\Api\Spec\FieldList;
use App\Api\Spec\OpenApi;
use App\Enums\ApiErrorCode;
use App\Enums\ApiScope;
use App\Enums\WebhookEventType;
use App\Support\Localization\Locales;
use Illuminate\Contracts\View\View;

/**
 * /{locale}/developers (P74): the customer API for people. The introduction is in the reader's language; the rest is in English
 * and drawn from the endpoints' own descriptions.
 */
class DeveloperController
{
    /** The pages besides the introduction: how calls work, one for each group of them, and the webhooks. */
    public const SECTIONS = ['basics' => 'How calls work'] + Endpoints::GROUPS + ['webhooks' => 'Webhooks'];

    public function show(): View
    {
        return view('storefront.developers', ['sections' => self::SECTIONS, 'current' => null]);
    }

    public function section(string $locale, string $section): View
    {
        $shared = ['sections' => self::SECTIONS, 'current' => $section, 'heading' => self::SECTIONS[$section]];
        $reader = app()->getLocale();
        // The descriptions speak English whatever the reader's language is, and so must what they name.
        Locales::apply('en');

        try {
            $page = match ($section) {
                'basics' => [
                    'view' => 'basics',
                    'codes' => ApiErrorCode::cases(),
                    'budgets' => OpenApi::budgets(),
                    'scopes' => array_map(fn (ApiScope $scope): string => $scope->label(), array_column(ApiScope::cases(), null, 'value')),
                ],
                'webhooks' => ['view' => 'webhooks', 'events' => WebhookEventType::cases()],
                default => self::reference($section),
            };
        } finally {
            Locales::apply($reader);
        }

        return view('storefront.developers-section', $shared + $page);
    }

    /**
     * @return array<string, mixed>
     */
    private static function reference(string $group): array
    {
        $endpoints = Endpoints::in($group);

        return ['view' => 'reference', 'endpoints' => $endpoints, 'shapes' => FieldList::shapes($endpoints)];
    }
}
