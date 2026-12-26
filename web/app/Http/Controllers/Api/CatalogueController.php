<?php

namespace App\Http\Controllers\Api;

use App\Api\ApiCall;
use App\Api\ApiProblem;
use App\Api\Reply;
use App\Api\Resources\EndingResource;
use App\Checkout\Agreements;
use App\Enums\ApiErrorCode;
use App\Enums\RegistryBackend;
use App\Models\Tld;
use App\Storefront\DomainSearchService;
use App\Storefront\SearchResult;
use Illuminate\Http\JsonResponse;

/**
 * What there is to order (P74): whether names are free, asked and remembered like the shop's own search, what endings cost, and
 * what an order has to accept.
 */
class CatalogueController
{
    public function availability(ApiCall $call, DomainSearchService $search): JsonResponse
    {
        $asked = self::listed($call, 'domains');
        $most = config()->integer('northname.storefront.search_page_size');

        if (count($asked) > $most) {
            throw ApiProblem::invalid(['domains' => ["Ask for at most {$most} names at a time."]]);
        }

        $names = [];

        foreach ($asked as $typed) {
            [$tld, $name] = $search->orderable($typed) ?? [null, null];
            // Nothing is free where no new names are given out.
            $names[$typed] = $tld?->isOpen() === true ? $name : null;
        }

        $answers = $search->resolve(array_values(array_unique(array_filter($names))));

        return Reply::with(array_map(function (string $typed) use ($names, $answers): array {
            $name = $names[$typed];
            $answer = $name === null ? null : ($answers[$name] ?? null);

            return [
                'domain' => $name ?? $typed,
                'status' => $name === null ? 'not_sold' : ($answer === null ? SearchResult::CHECKING : $answer->status),
                'register_cents' => $answer?->priceCents,
                'renew_cents' => $answer?->renewalCents,
                'currency' => 'EUR',
            ];
        }, $asked));
    }

    public function endings(ApiCall $call, EndingResource $resource): JsonResponse
    {
        return Reply::page($call, Tld::query()->where('is_active', true)->orderBy('name'), $resource->of(...));
    }

    public function ending(string $ending, EndingResource $resource): JsonResponse
    {
        return Reply::with($resource->of($this->tld($ending) ?? throw new ApiProblem(ApiErrorCode::NotFound, 'We don’t sell this ending.')));
    }

    public function agreements(ApiCall $call, Agreements $agreements): JsonResponse
    {
        /** @var list<RegistryBackend> $backends */
        $backends = [];

        foreach (self::listed($call, 'endings') as $ending) {
            $backends[] = $this->tld($ending)->backend ?? throw ApiProblem::invalid(['endings' => ["We don’t sell .{$ending}."]]);
        }

        $list = [];

        foreach ($agreements->for($backends) as $key => $agreement) {
            $list[] = ['key' => $key, 'title' => $agreement['label'], 'url' => $agreement['url'], 'version' => $agreement['version']];
        }

        return Reply::with($list);
    }

    private function tld(string $ending): ?Tld
    {
        return Tld::query()->where('name', mb_strtolower(ltrim($ending, '.')))->where('is_active', true)->first();
    }

    /**
     * @return list<string>
     */
    private static function listed(ApiCall $call, string $parameter): array
    {
        $value = $call->query[$parameter] ?? '';

        return array_values(array_unique(array_filter(array_map(trim(...), explode(',', is_string($value) ? $value : '')), fn (string $part): bool => $part !== '')));
    }
}
