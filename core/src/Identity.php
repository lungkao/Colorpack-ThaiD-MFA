<?php
/**
 * Colorpack ThaiD MFA — core library
 * (c) COLORPACK CREATION CO., LTD. — https://colorpack.co.th/
 * License: GNU GPL v2 or later
 */

namespace Colorpack\ThaiD;

/**
 * A verified person, as returned by ThaiD. Lives only in memory for the
 * duration of the callback request — adapters persist hashes, not this.
 */
final class Identity
{
    /** @var array<string,mixed> */
    private $claims;
    /** @var string */
    private $bindingClaim;
    /** @var string */
    private $ialClaim;

    /**
     * @param array<string,mixed> $claims
     */
    public function __construct(array $claims, string $bindingClaim = 'pid', string $ialClaim = 'ial')
    {
        $this->claims       = $claims;
        $this->bindingClaim = $bindingClaim;
        $this->ialClaim     = $ialClaim;
    }

    public function getBindingValue(): string
    {
        $v = $this->claims[$this->bindingClaim] ?? '';
        return is_scalar($v) ? (string) $v : '';
    }

    public function getSubject(): string
    {
        return (string) ($this->claims['sub'] ?? '');
    }

    public function getIal(): ?float
    {
        $v = $this->claims[$this->ialClaim] ?? null;
        return is_numeric($v) ? (float) $v : null;
    }

    /** @return mixed */
    public function getClaim(string $name)
    {
        return $this->claims[$name] ?? null;
    }

    /** Name for display ("ยืนยันแล้ว: สมชาย ใ."), only if the scope asked for it. */
    public function getDisplayName(): string
    {
        foreach (['name', 'name_en'] as $k) {
            if (!empty($this->claims[$k]) && is_string($this->claims[$k])) {
                return $this->claims[$k];
            }
        }
        $given = (string) ($this->claims['given_name'] ?? '');
        $family = (string) ($this->claims['family_name'] ?? '');
        return trim($given . ' ' . $family);
    }
}
