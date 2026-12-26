<?php

namespace App\Api;

use App\Checkout\CheckoutProblem;
use App\ClientArea\ClientAreaProblem;
use App\Dns\Templates\TemplateProblem;
use App\Enums\ApiErrorCode;
use App\Security\SecurityProblem;
use App\Support\Localization\LocaleFormat;
use Closure;
use RuntimeException;

/**
 * A call the API refuses (P74). Nothing was done, so the same call may be repeated once what stood in its way is gone. ApiErrors
 * writes it down in the one shape every refusal has.
 */
final class ApiProblem extends RuntimeException
{
    /** Refusals that the client area words for its pages, with a box to tick or a cart to look into. A program hears them in the API's own words. */
    private const OWN_WORDS = [
        ApiErrorCode::HolderConsentRequired, ApiErrorCode::TransferKeyNotReady, ApiErrorCode::InsufficientCredit,
        ApiErrorCode::DnssecInUse, ApiErrorCode::DnssecManagedByZone,
        ApiErrorCode::NotForSale, ApiErrorCode::DomainNotAvailable, ApiErrorCode::DomainAlreadyHere, ApiErrorCode::DomainNotRegistered,
    ];

    /**
     * @param  array<string, list<string>>|null  $fields  What is wrong with each field
     * @param  array<string, mixed>|null  $details
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public readonly ApiErrorCode $reason,
        ?string $message = null,
        public readonly ?array $fields = null,
        public readonly ?array $details = null,
        public readonly array $headers = [],
    ) {
        parent::__construct($message ?? $reason->meaning());
    }

    /**
     * @param  array<string, list<string>>  $fields
     */
    public static function invalid(array $fields): self
    {
        $first = array_key_first($fields);

        return new self(ApiErrorCode::ValidationFailed, $first === null ? null : trim("{$first}: ".($fields[$first][0] ?? '')), $fields);
    }

    /**
     * Runs what the client area does too, and says its refusals in the API's words.
     *
     * @template T
     *
     * @param  Closure(): T  $do
     * @param  ApiErrorCode  $otherwise  For a refusal that names no reason of its own
     * @return T
     */
    public static function translate(Closure $do, ApiErrorCode $otherwise = ApiErrorCode::Refused): mixed
    {
        try {
            return $do();
        } catch (TemplateProblem $problem) {
            throw $problem->field === null
                ? new self($problem->reason ?? $otherwise, $problem->getMessage())
                : self::invalid([$problem->field === 'host' ? 'host' : "values.{$problem->field}" => [$problem->getMessage()]]);
        } catch (ClientAreaProblem|SecurityProblem|CheckoutProblem $problem) {
            $reason = $problem->reason ?? $otherwise;
            // Which of an order's names it is about: a program can't read that out of a sentence.
            $domain = $problem instanceof CheckoutProblem ? $problem->domain : null;
            $ownWords = ($domain === null ? '' : LocaleFormat::domain($domain).': ').$reason->meaning();

            throw new self($reason, in_array($reason, self::OWN_WORDS, true) ? $ownWords : $problem->getMessage(), details: $domain === null ? null : ['domain' => $domain]);
        }
    }
}
