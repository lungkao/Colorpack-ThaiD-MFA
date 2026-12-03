<?php
/**
 * Colorpack ThaiD MFA — core library
 * (c) COLORPACK CREATION CO., LTD. — https://colorpack.co.th/
 * License: GNU GPL v2 or later
 */

namespace Colorpack\ThaiD\Http;

use Colorpack\ThaiD\Exception\ThaiDException;

final class HttpResponse
{
    /** @var int */
    public $status;
    /** @var string */
    public $body;

    public function __construct(int $status, string $body)
    {
        $this->status = $status;
        $this->body   = $body;
    }

    public function isOk(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /**
     * @return array<string,mixed>
     */
    public function json(): array
    {
        $data = json_decode($this->body, true);
        if (!is_array($data)) {
            throw new ThaiDException(ThaiDException::HTTP, 'Response is not a JSON object (HTTP ' . $this->status . ')');
        }
        return $data;
    }
}
