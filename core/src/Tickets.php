<?php
/**
 * Colorpack ThaiD MFA — core library
 * (c) COLORPACK CREATION CO., LTD. — https://colorpack.co.th/
 * License: GNU GPL v2 or later
 */

namespace Colorpack\ThaiD;

use Colorpack\ThaiD\Crypto\IdentityHasher;
use Colorpack\ThaiD\Crypto\Sealer;
use Colorpack\ThaiD\Exception\ThaiDException;

/**
 * Verification tickets: the short-lived, single-use proof that
 * "ThaiD just verified the person whose ID hashes to X", handed from the
 * callback request back to the page that started the flow.
 *
 * A ticket carries only a keyed hash + masked ID, never the raw ID.
 *
 * Single use + anti-CSRF ("session binding"):
 *   1. Adapter calls Tickets::newSessionBinding() when the flow starts,
 *      keeps ['hash'] in the user's session, and puts ['raw'] in the context.
 *   2. The raw value travels inside the sealed state → ticket.
 *   3. On redeem, adapter checks Tickets::checkSessionBinding() and then
 *      deletes the session value. A stolen or replayed ticket is useless in
 *      any other session, and useless twice in the same one.
 */
final class Tickets
{
    /** @var Sealer */
    private $sealer;
    /** @var IdentityHasher */
    private $hasher;
    /** @var int */
    private $ttl;

    public function __construct(Sealer $sealer, IdentityHasher $hasher, int $ttlSeconds = 300)
    {
        $this->sealer = $sealer;
        $this->hasher = $hasher;
        $this->ttl    = max(60, $ttlSeconds);
    }

    /** @return array{raw:string,hash:string} */
    public static function newSessionBinding(): array
    {
        $raw = bin2hex(random_bytes(16));
        return ['raw' => $raw, 'hash' => hash('sha256', $raw)];
    }

    public static function checkSessionBinding(string $raw, ?string $storedHash): bool
    {
        return $raw !== '' && is_string($storedHash) && $storedHash !== ''
            && hash_equals($storedHash, hash('sha256', $raw));
    }

    /**
     * @param array<string,mixed> $context whatever the adapter put in the state
     */
    public function issue(Identity $identity, array $context): string
    {
        $value = $identity->getBindingValue();
        if ($value === '') {
            throw new ThaiDException(ThaiDException::CLAIM_MISSING, 'Binding claim is empty');
        }
        return $this->sealer->seal([
            'ctx' => $context,
            'ph'  => $this->hasher->hash($value),
            'pm'  => IdentityHasher::mask($value),
            'ial' => $identity->getIal(),
            'dn'  => $identity->getDisplayName(),
            'at'  => time(),
        ], 'ticket', $this->ttl);
    }

    /**
     * Opens a ticket and checks that every key in $expect equals the context.
     *
     * @param array<string,mixed> $expect e.g. ['purpose' => 'login', 'uid' => 42, 'rid' => 7]
     * @return array{ctx:array<string,mixed>,ph:string,pm:string,ial:?float,dn:string,at:int}
     */
    public function redeem(string $ticket, array $expect): array
    {
        $data = $this->sealer->open($ticket, 'ticket', ThaiDException::TICKET_INVALID);
        $ctx  = isset($data['ctx']) && is_array($data['ctx']) ? $data['ctx'] : [];
        foreach ($expect as $k => $v) {
            if (!array_key_exists($k, $ctx) || (string) $ctx[$k] !== (string) $v) {
                throw new ThaiDException(ThaiDException::TICKET_INVALID, 'Ticket context mismatch on ' . $k);
            }
        }
        $data['ctx'] = $ctx;
        return $data;
    }

    public function hasher(): IdentityHasher
    {
        return $this->hasher;
    }
}
