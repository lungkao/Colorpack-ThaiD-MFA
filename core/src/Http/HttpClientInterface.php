<?php
/**
 * Colorpack ThaiD MFA — core library
 * (c) COLORPACK CREATION CO., LTD. — https://colorpack.co.th/
 * License: GNU GPL v2 or later
 */

namespace Colorpack\ThaiD\Http;

/**
 * Minimal HTTP abstraction so adapters can plug in the CMS's own client
 * (or a fake one in tests) without the core depending on any framework.
 */
interface HttpClientInterface
{
    /**
     * @param string               $method  GET or POST
     * @param string               $url
     * @param array<string,string> $headers
     * @param string|null          $body    already-encoded body
     */
    public function request(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse;
}
