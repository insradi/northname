<?php

namespace Northname\EppWorker\Epp;

use Northname\EppWorker\JobFailure;

/**
 * EPP result codes (RFC 5730 §3 and Traficom's own 7xxx codes) to what the registry pipeline should do.
 *
 * Retry only what time can fix. Refund only when the registry clearly said no. Everything else, including any code
 * this table doesn't know, goes to staff: guessing wrong could double-charge or lose a domain.
 */
final class ResultCodes
{
    /** Traficom: maximum session duration exceeded. */
    public const SESSION_TOO_LONG = 7010;

    /** Traficom: session idle time exceeded. */
    public const SESSION_IDLE = 7020;

    /** Traficom: the new password has been used before. */
    public const PASSWORD_REUSED = 7030;

    /** Traficom: system maintenance. */
    public const MAINTENANCE = 7040;

    /** The server has ended the session: a new login is needed before anything else. */
    public static function endsSession(int $code): bool
    {
        return in_array($code, [2500, 2501, 2502, self::SESSION_TOO_LONG, self::SESSION_IDLE], true);
    }

    public static function failure(Response $response, string $what): JobFailure
    {
        $code = $response->code();
        $shown = mb_substr("Traficom EPP {$code} on {$what}: ".$response->message(), 0, 500);

        return match (true) {
            $code === 2302 => JobFailure::permanent('domain_not_available', $shown),
            $code === 2303 => JobFailure::permanent('object_not_found', $shown),
            $code === 2202 => JobFailure::permanent('auth_code_invalid', $shown),
            $code === 2304, $code === 2305 => JobFailure::permanent('status_prohibits_operation', $shown),
            $code === 2306 => JobFailure::permanent('policy_error', $shown),
            $code === 2300, $code === 2301 => JobFailure::permanent('transfer_state_conflict', $shown),
            $code === 2308 => JobFailure::permanent('data_management_policy', $shown),
            $code === 2400 => JobFailure::retryable('registry_command_failed', $shown, 60),
            $code === self::MAINTENANCE => JobFailure::retryable('registry_maintenance', $shown, 300),
            self::endsSession($code) => JobFailure::retryable('epp_session_ended', $shown, 5),
            $code === 2200, $code === 2201 => JobFailure::needsHuman('epp_not_authorised', $shown.' Check the EPP username, password, client certificate and allowed IP at Traficom.'),
            $code === self::PASSWORD_REUSED => JobFailure::needsHuman('epp_password_reused', $shown),
            $code >= 2000 && $code < 2200 => JobFailure::needsHuman('epp_request_rejected', $shown.' The worker sent something Traficom did not accept.'),
            default => JobFailure::needsHuman('epp_unexpected_result', $shown),
        };
    }
}
