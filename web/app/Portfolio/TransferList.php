<?php

namespace App\Portfolio;

use App\ClientArea\ClientAreaProblem;
use App\Enums\PriceAction;
use App\Enums\RegistryBackend;
use App\Models\Account;
use App\Models\Tld;
use App\Orders\FormerDomain;
use App\Pricing\PriceQuoter;
use App\Storefront\CartManager;
use App\Support\Localization\LocaleFormat;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Domains that move to us from another registrar, as customers paste them (P66): one a line, the name and then its transfer
 * code. The good ones go into the cart; each of the others stays with the reason.
 */
class TransferList
{
    public function __construct(
        private readonly PriceQuoter $prices,
        private readonly CartManager $cart,
    ) {}

    /**
     * @return array{added: list<string>, problems: list<array{line: string, name: string, problem: string}>} Names as people
     *                                                                                                        read them; the lines hold codes and go nowhere but back to the form
     *
     * @throws ClientAreaProblem When there is nothing in it, or too much
     */
    public function toCart(#[SensitiveParameter] string $text, Account $account): array
    {
        $lines = array_values(array_filter(array_map(trim(...), preg_split('/\R/u', $text) ?: []), fn (string $line): bool => $line !== ''));
        $most = config()->integer('northname.portfolio.transfer_most');

        if ($lines === []) {
            throw new ClientAreaProblem(__('Write at least one domain and its transfer code.'));
        }

        if (count($lines) > $most) {
            throw new ClientAreaProblem(__('Paste at most :count lines at a time.', ['count' => $most]));
        }

        $added = [];
        $problems = [];

        foreach ($lines as $line) {
            [$typed, $code] = self::split($line);

            try {
                $added[] = $this->add($typed, $code, $account);
            } catch (ClientAreaProblem $problem) {
                $problems[] = ['line' => $line, 'name' => $typed, 'problem' => $problem->getMessage()];
            }
        }

        return ['added' => array_values(array_unique($added)), 'problems' => $problems];
    }

    /**
     * "example.com CODE", "example.com,CODE" or "example.com; CODE". Codes have punctuation of their own, so only what
     * stands right after the name parts the two.
     *
     * @return array{0: string, 1: string}
     */
    public static function split(#[SensitiveParameter] string $line): array
    {
        return preg_match('/^([^\s,;]+)(?:\s*[,;]\s+|[,;]|\s+)(\S.*)$/u', trim($line), $parts) === 1
            ? [$parts[1], trim($parts[2])]
            : [trim($line, " \t,;"), ''];
    }

    /**
     * What a transfer adds to a domain's registration. Traficom and .ax charge for renewals only, so a transfer adds
     * nothing there; elsewhere it comes with a year.
     */
    public static function years(Tld $tld): ?int
    {
        return in_array($tld->backend, [RegistryBackend::FiEpp, RegistryBackend::AxManual], true) ? null : 1;
    }

    /**
     * @throws ClientAreaProblem
     */
    private function add(string $typed, #[SensitiveParameter] string $code, Account $account): string
    {
        $name = LocaleFormat::domainToAscii($typed);

        if ($name === null || ! str_contains($name, '.')) {
            throw new ClientAreaProblem(__('That isn’t a domain name.'));
        }

        if ($code === '') {
            throw new ClientAreaProblem(__('Write the transfer code after the name.'));
        }

        if (preg_match('/\s/u', $code) === 1 || mb_strlen($code) > 200) {
            throw new ClientAreaProblem(__('A transfer code has no spaces in it. Write one domain a line.'));
        }

        $ending = Str::after($name, '.');
        $tld = Tld::query()->where('name', $ending)->where('is_active', true)->first();
        $price = $tld === null ? null : $this->prices->quote($tld, PriceAction::Transfer, 1);

        // Nothing is sold without its renewal price (P72), and a domain we can't renew is one we can't look after.
        if ($tld === null || $price === null || $this->prices->quote($tld, PriceAction::Renew, 1) === null) {
            throw new ClientAreaProblem(__('We can’t take over .:ending domains.', ['ending' => LocaleFormat::domain($ending)]));
        }

        $obstacle = FormerDomain::obstacle($name, $account->id, transfer: true);

        if ($obstacle !== null) {
            throw new ClientAreaProblem($obstacle);
        }

        $this->cart->addTransfer($tld, $name, $price->priceCents, self::years($tld), $code);

        return LocaleFormat::domain($name);
    }
}
