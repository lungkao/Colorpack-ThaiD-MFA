<?php
/**
 * Colorpack ThaiD MFA — core library
 * (c) COLORPACK CREATION CO., LTD. — https://colorpack.co.th/
 * License: GNU GPL v2 or later
 */

namespace Colorpack\ThaiD\Http;

use Colorpack\ThaiD\Exception\ThaiDException;

/**
 * Plain cURL client. TLS verification is always on; redirects are not
 * followed (an identity provider has no reason to redirect API calls).
 */
final class CurlHttpClient implements HttpClientInterface
{
    /** @var int */
    private $timeout;
    /** @var string|null */
    private $caBundle;

    public function __construct(int $timeoutSeconds = 15, ?string $caBundle = null)
    {
        if (!function_exists('curl_init')) {
            throw new ThaiDException(ThaiDException::CONFIG, 'PHP cURL extension is required');
        }
        $this->timeout  = max(3, $timeoutSeconds);
        $this->caBundle = $caBundle;
    }

    public function request(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse
    {
        if (stripos($url, 'https://') !== 0) {
            throw new ThaiDException(ThaiDException::CONFIG, 'Refusing non-HTTPS URL: ' . $url);
        }

        $ch = curl_init($url);
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = $k . ': ' . $v;
        }

        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeout),
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => $lines,
            CURLOPT_USERAGENT      => 'Colorpack-ThaiD-MFA/1.0',
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        ];
        if ($this->caBundle) {
            $opts[CURLOPT_CAINFO] = $this->caBundle;
        }
        if (strtoupper($method) === 'POST') {
            $opts[CURLOPT_POST]       = true;
            $opts[CURLOPT_POSTFIELDS] = (string) $body;
        }
        curl_setopt_array($ch, $opts);

        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new ThaiDException(ThaiDException::HTTP, 'cURL error: ' . $err);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return new HttpResponse($status, (string) $raw);
    }
}
