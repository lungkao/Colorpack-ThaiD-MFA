<?php
/**
 * Colorpack ThaiD MFA — core library
 * (c) COLORPACK CREATION CO., LTD. — https://colorpack.co.th/
 * License: GNU GPL v2 or later
 */

namespace Colorpack\ThaiD\Exception;

/**
 * One exception type with stable, machine-readable error codes.
 * Adapters translate the code into a user-facing message; the message
 * property is for logs only and never contains tokens or personal data.
 */
class ThaiDException extends \RuntimeException
{
    const CONFIG            = 'config';            // missing / invalid configuration
    const HTTP              = 'http';              // network / TLS / non-2xx from provider
    const DISCOVERY         = 'discovery';         // bad .well-known document
    const PROVIDER_ERROR    = 'provider_error';    // ?error=... returned by ThaiD (user cancelled etc.)
    const STATE_INVALID     = 'state_invalid';     // state missing, tampered or expired
    const TOKEN_EXCHANGE    = 'token_exchange';    // code -> token failed
    const ID_TOKEN_INVALID  = 'id_token_invalid';  // signature / claims check failed
    const CLAIM_MISSING     = 'claim_missing';     // binding claim (e.g. pid) not returned
    const IAL_TOO_LOW       = 'ial_too_low';       // identity assurance below policy
    const TICKET_INVALID    = 'ticket_invalid';    // verification ticket bad / reused / expired
    const MISMATCH          = 'mismatch';          // verified person is not the bound person

    /** @var string */
    private $errorCode;

    public function __construct(string $errorCode, string $logMessage = '', \Throwable $previous = null)
    {
        $this->errorCode = $errorCode;
        parent::__construct($logMessage !== '' ? $logMessage : $errorCode, 0, $previous);
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }
}
