<?php
/**
 * Colorpack ThaiD MFA — core library
 * (c) COLORPACK CREATION CO., LTD. — https://colorpack.co.th/
 * License: GNU GPL v2 or later
 */

namespace Colorpack\ThaiD;

use Colorpack\ThaiD\Exception\ThaiDException;

/**
 * All provider-specific knowledge lives here, as data. If DOPA changes a URL,
 * a scope name or a claim name, it is a settings change — not a code change.
 */
final class Config
{
    const ISSUER_PRODUCTION = 'https://imauth.bora.dopa.go.th';
    const ISSUER_SANDBOX    = 'https://imauthsbx.bora.dopa.go.th';

    /** @var string */ public $issuer = self::ISSUER_PRODUCTION;
    /** @var string */ public $discoveryUrl = '';
    /** @var string */ public $clientId = '';
    /** @var string */ public $clientSecret = '';
    /** @var string */ public $redirectUri = '';
    /** @var string Data minimisation: ask only for what MFA needs. */
    public $scope = 'openid pid';
    /** @var string client_secret_basic | client_secret_post */
    public $tokenAuthMethod = 'client_secret_basic';
    /** @var bool */ public $usePkce = true;
    /** @var bool */ public $useNonce = true;
    /** @var string Claim that identifies the person (ThaiD: "pid" = 13-digit citizen ID). */
    public $bindingClaim = 'pid';
    /** @var string Claim holding the identity assurance level. */
    public $ialClaim = 'ial';
    /** @var float|null Minimum IAL accepted (null = no check). */
    public $minIal = null;
    /** @var bool Revoke the access token right after use — we never need it again. */
    public $revokeAfterUse = true;
    /** @var bool Call the userinfo endpoint if the binding claim is not in the id_token. */
    public $userinfoFallback = true;
    /** @var int */ public $leeway = 120;
    /** @var string[] */ public $allowedAlgs = ['RS256', 'RS384', 'RS512', 'ES256', 'ES384'];
    /** @var string Optional DOPA API key and the header to send it in (unknown → leave empty). */
    public $apiKey = '';
    /** @var string */ public $apiKeyHeader = '';
    /** @var int */ public $stateTtl = 600;
    /** @var int */ public $ticketTtl = 300;
    /** @var array<string,string> e.g. ['prompt' => 'login'] */
    public $extraAuthParams = [];

    /**
     * @param array<string,mixed> $values
     */
    public static function fromArray(array $values): self
    {
        $c = new self();
        foreach ($values as $k => $v) {
            if (!property_exists($c, $k) || $v === null || $v === '') {
                continue;
            }
            switch (gettype($c->$k)) {
                case 'boolean': $c->$k = (bool) $v; break;
                case 'integer': $c->$k = (int) $v; break;
                case 'array':   $c->$k = is_array($v) ? $v : array_filter(array_map('trim', explode(',', (string) $v))); break;
                default:        $c->$k = is_string($v) ? trim($v) : $v;
            }
        }
        if (isset($values['minIal']) && $values['minIal'] !== '' && $values['minIal'] !== null) {
            $c->minIal = (float) $values['minIal'];
        }
        $c->validate();
        return $c;
    }

    public function getDiscoveryUrl(): string
    {
        return $this->discoveryUrl !== ''
            ? $this->discoveryUrl
            : rtrim($this->issuer, '/') . '/.well-known/openid-configuration';
    }

    public function validate(): void
    {
        $missing = [];
        foreach (['issuer', 'clientId', 'clientSecret', 'redirectUri'] as $f) {
            if ($this->$f === '') {
                $missing[] = $f;
            }
        }
        if ($missing) {
            throw new ThaiDException(ThaiDException::CONFIG, 'Missing settings: ' . implode(', ', $missing));
        }
        if (stripos($this->issuer, 'https://') !== 0) {
            throw new ThaiDException(ThaiDException::CONFIG, 'Issuer must be HTTPS');
        }
        if (!in_array($this->tokenAuthMethod, ['client_secret_basic', 'client_secret_post'], true)) {
            throw new ThaiDException(ThaiDException::CONFIG, 'Unsupported token auth method');
        }
        if (strpos(' ' . $this->scope . ' ', ' openid ') === false) {
            $this->scope = 'openid ' . $this->scope;
        }
    }
}
