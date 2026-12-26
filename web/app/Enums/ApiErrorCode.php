<?php

namespace App\Enums;

/**
 * Why the customer API refused a call (P74). The code is the contract: programs act on it, while the message beside it is
 * for whoever reads the log, and may change. A code is never renamed or given another meaning; new ones may come.
 */
enum ApiErrorCode: string
{
    // The call itself.
    case Unauthenticated = 'unauthenticated';
    case AddressNotAllowed = 'address_not_allowed';
    case MissingScope = 'missing_scope';
    case RoleForbidden = 'role_forbidden';
    case NotFound = 'not_found';
    case MethodNotAllowed = 'method_not_allowed';
    case InvalidJson = 'invalid_json';
    case ValidationFailed = 'validation_failed';
    case RateLimited = 'rate_limited';
    case IdempotencyKeyRequired = 'idempotency_key_required';
    case IdempotencyKeyReused = 'idempotency_key_reused';
    case IdempotencyInProgress = 'idempotency_in_progress';
    case IdempotencyUnfinished = 'idempotency_unfinished';
    case ServerError = 'server_error';
    case Unavailable = 'unavailable';

    // Domains.
    case AccountFrozen = 'account_frozen';
    case DomainNotActive = 'domain_not_active';
    case DomainSuspended = 'domain_suspended';
    case ChangePending = 'change_pending';
    case NothingToChange = 'nothing_to_change';
    case DnssecInUse = 'dnssec_in_use';
    case DnssecNotSupported = 'dnssec_not_supported';
    case DnssecManagedByZone = 'dnssec_managed_by_zone';
    case TooManyDsRecords = 'too_many_ds_records';
    case LockNotSupported = 'lock_not_supported';
    case PrivacyNotSupported = 'privacy_not_supported';
    case HolderConsentRequired = 'holder_consent_required';
    case TransferKeyNotReady = 'transfer_key_not_ready';

    // Orders.
    case AgreementsRequired = 'agreements_required';
    case HolderIncomplete = 'holder_incomplete';
    case InsufficientCredit = 'insufficient_credit';
    case PriceChanged = 'price_changed';
    case PromoCodeNotValid = 'promo_code_not_valid';
    case NotForSale = 'not_for_sale';
    case OrdersClosed = 'orders_closed';
    case DomainNotAvailable = 'domain_not_available';
    case DomainAlreadyHere = 'domain_already_here';
    case DomainNotRegistered = 'domain_not_registered';
    case NotRenewable = 'not_renewable';
    case RegistryUnavailable = 'registry_unavailable';

    // DNS.
    case ZoneBeingDeleted = 'zone_being_deleted';
    case ZoneInUse = 'zone_in_use';
    case ZoneChanged = 'zone_changed';
    case RecordConflict = 'record_conflict';
    case TooManyRecords = 'too_many_records';
    case CannotUndo = 'cannot_undo';

    case Refused = 'refused';

    public function status(): int
    {
        return match ($this) {
            self::InvalidJson, self::IdempotencyKeyRequired => 400,
            self::Unauthenticated => 401,
            self::InsufficientCredit => 402,
            self::AddressNotAllowed, self::MissingScope, self::RoleForbidden => 403,
            self::NotFound => 404,
            self::MethodNotAllowed => 405,
            self::ValidationFailed, self::IdempotencyKeyReused, self::HolderConsentRequired, self::AgreementsRequired, self::HolderIncomplete, self::PromoCodeNotValid => 422,
            self::RateLimited => 429,
            self::ServerError => 500,
            self::Unavailable, self::RegistryUnavailable => 503,
            default => 409,
        };
    }

    /**
     * What it means and what to do, for the documentation. English, like the messages.
     */
    public function meaning(): string
    {
        return match ($this) {
            self::Unauthenticated => 'The token is missing, wrong, expired or revoked, or its owner is no longer in the account.',
            self::AddressNotAllowed => 'The token only works from the addresses it was given, and this call came from another one.',
            self::MissingScope => 'The token doesn’t have the scope this call needs. `details.scopes` names the ones that would do.',
            self::RoleForbidden => 'Whoever made the token may not do this in the account. A token can never do more than its owner.',
            self::NotFound => 'There is no such thing in this account, or no such address.',
            self::MethodNotAllowed => 'The address exists, but not with this method.',
            self::InvalidJson => 'The body isn’t valid JSON, or isn’t a JSON object.',
            self::ValidationFailed => 'Something in the call isn’t right. `fields` says what, field by field.',
            self::RateLimited => 'Too many calls. Wait as many seconds as `Retry-After` says.',
            self::IdempotencyKeyRequired => 'Orders need an `Idempotency-Key`, so that a repeated call never buys twice.',
            self::IdempotencyKeyReused => 'This `Idempotency-Key` was used for a different call. Take a new one for each thing you do.',
            self::IdempotencyInProgress => 'The first call with this `Idempotency-Key` is still running. Repeat this one in a few seconds.',
            self::IdempotencyUnfinished => 'The first call with this `Idempotency-Key` broke off, and nobody can say how far it came. Look at your orders before you try again with a new key.',
            self::ServerError => 'Something went wrong at our end, and we have a record of it. Write to us if it goes on, with the `request_id`.',
            self::Unavailable => 'We can’t do this right now. Try again later.',
            self::AccountFrozen => 'The account is frozen after a payment was reversed. Contact us.',
            self::DomainNotActive => 'The domain isn’t active, so it can’t be changed.',
            self::DomainSuspended => 'The domain is suspended because of a report of abuse. Contact us.',
            self::ChangePending => 'A change of this kind is on its way already, or an order for the domain is. Wait until it is done.',
            self::NothingToChange => 'It is like that already.',
            self::DnssecInUse => 'DNSSEC is on in the domain’s zone here, so its nameservers can’t change. Switch it off first.',
            self::DnssecNotSupported => 'The ending has no DNSSEC.',
            self::DnssecManagedByZone => 'The domain’s zone is hosted here, and its DS record is published and removed for you. Switch DNSSEC on or off on the zone.',
            self::TooManyDsRecords => 'The ending takes no more DS records for a domain. Remove one first.',
            self::LockNotSupported => 'The ending has no lock to open. A transfer key does the same.',
            self::PrivacyNotSupported => 'The ending has no switch for what the public record shows about the holder.',
            self::HolderConsentRequired => 'Showing the holder in the public record needs their agreement: `holder_agrees`.',
            self::TransferKeyNotReady => 'There is no transfer key. Ask for one, and wait until the change is done.',
            self::AgreementsRequired => 'The order needs more agreements than it accepts. `details.missing` names them.',
            self::HolderIncomplete => 'The contact lacks something the ending’s registry asks for. The message says what.',
            self::InsufficientCredit => 'The account credit doesn’t cover the order. Add credit in the client area.',
            self::PriceChanged => 'The order costs something else than `total_cents` says. `details.total_cents` is the price now.',
            self::PromoCodeNotValid => 'One of the `promo_codes` can’t be used for this order. The message says why, and `details.promo_code` names it.',
            self::NotForSale => 'We don’t sell this ending, or not for that many years. `details.domain` is the name.',
            self::OrdersClosed => 'We take no orders for new domains at the moment. The domains you have are renewed as before.',
            self::DomainNotAvailable => 'Somebody else has the name, or it is sold at a premium price, which can’t be ordered here. `details.domain` is the name.',
            self::DomainAlreadyHere => 'The name is with us already, in this account or another one. `details.domain` is the name.',
            self::DomainNotRegistered => 'Nobody has the name, so there is nothing to transfer: register it instead. `details.domain` is the name.',
            self::NotRenewable => 'The domain can’t be renewed now, or not for that many years.',
            self::RegistryUnavailable => 'The registry didn’t answer, so nothing was done. Try again in a moment, with the same `Idempotency-Key`.',
            self::ZoneBeingDeleted => 'The zone is being deleted.',
            self::ZoneInUse => 'The domain still uses the zone, or a change of its nameservers or of DNSSEC is on its way.',
            self::ZoneChanged => 'The zone changed after you looked at it. Look again.',
            self::RecordConflict => 'The record doesn’t go together with the ones the zone has. The message says why.',
            self::TooManyRecords => 'The zone is full.',
            self::CannotUndo => 'The change can’t be undone any more. The message says why.',
            self::Refused => 'It can’t be done, for the reason in the message.',
        };
    }
}
