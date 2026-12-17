<?php

/**
 * Calls to Cripay's API (https://api.cripay.app, documented at https://docs.cripay.app).
 *
 * Generated from plugins/billing-core/src (copied into each gateway by scripts/sync.php).
 *
 * @license MIT
 */

namespace Cripay\FOSSBilling\Core;

/**
 * A small client with no dependencies: cURL, which every billing panel already requires. Every call returns
 * `['status' => int, 'body' => array|null, 'error' => string]`, status 0 when the request did not complete.
 */
final class Api
{
    public const DEFAULT_URL = 'https://api.cripay.app';

    /** @var string */
    private $key;

    /** @var string */
    private $baseUrl;

    /** @var string */
    private $userAgent;

    /** @var callable|null */
    private $transport;

    /**
     * @param string        $key       API key (cpr_test_… or cpr_live_…).
     * @param string        $baseUrl   API base URL; empty for https://api.cripay.app.
     * @param string        $userAgent Sent with every call, so Cripay's request log shows where a call came from.
     * @param callable|null $transport For tests: fn(string $method, string $url, array $headers, ?string $body):
     *                                 array{status:int, body:string, error:string}. Defaults to cURL.
     */
    public function __construct(string $key, string $baseUrl = '', string $userAgent = 'Cripay-Billing', ?callable $transport = null)
    {
        $this->key = trim($key);
        $this->baseUrl = self::baseUrl($baseUrl);
        $this->userAgent = $userAgent;
        $this->transport = $transport;
    }

    /**
     * The API base URL to use: the configured one when it is an http(s) URL, otherwise Cripay's.
     *
     * @param string $configured Value of the gateway's API URL setting.
     */
    public static function baseUrl(string $configured): string
    {
        $configured = trim($configured);
        if ($configured !== '' && preg_match('~^https?://[^\s/?#]+(?:/[^\s?#]*)?$~i', $configured) === 1) {
            return rtrim($configured, '/');
        }

        return self::DEFAULT_URL;
    }

    /**
     * Mode of a key from its prefix: "test", "live", or "" for something that is not a Cripay secret key.
     *
     * @param string $key API key.
     */
    public static function keyMode(string $key): string
    {
        $key = trim($key);
        if (preg_match('/^cpr_test_[A-Za-z0-9_-]{8,}$/', $key) === 1) {
            return 'test';
        }
        if (preg_match('/^cpr_live_[A-Za-z0-9_-]{8,}$/', $key) === 1) {
            return 'live';
        }

        return '';
    }

    /**
     * True for a webhook signing secret (whsec_…).
     *
     * @param string $secret Value of the setting.
     */
    public static function isWebhookSecret(string $secret): bool
    {
        return preg_match('/^whsec_[A-Za-z0-9_-]{8,}$/', trim($secret)) === 1;
    }

    /**
     * Sends one request.
     *
     * @param string     $method         HTTP method.
     * @param string     $path           Path under the API, starting with /v1/.
     * @param array|null $body           JSON body.
     * @param string     $idempotencyKey Idempotency-Key header for creates.
     * @param array      $query          Query string parameters.
     */
    public function request(string $method, string $path, ?array $body = null, string $idempotencyKey = '', array $query = []): array
    {
        $headers = [
            'Authorization' => 'Bearer ' . $this->key,
            'Accept' => 'application/json',
            'User-Agent' => $this->userAgent,
        ];
        $payload = null;
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $payload = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        if ($idempotencyKey !== '') {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        $url = $this->baseUrl . $path . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
        $raw = $this->transport ? ($this->transport)($method, $url, $headers, $payload) : self::curl($method, $url, $headers, $payload);
        if (($raw['status'] ?? 0) === 0) {
            return ['status' => 0, 'body' => null, 'error' => (string) ($raw['error'] ?? 'request failed')];
        }
        $decoded = json_decode((string) ($raw['body'] ?? ''), true);

        return ['status' => (int) $raw['status'], 'body' => is_array($decoded) ? $decoded : null, 'error' => ''];
    }

    /**
     * Creates a payment (POST /v1/payments).
     *
     * @param array  $body           Payment fields.
     * @param string $idempotencyKey Same key, same payment: a retried request never creates a second one.
     */
    public function createPayment(array $body, string $idempotencyKey): array
    {
        return $this->request('POST', '/v1/payments', $body, $idempotencyKey);
    }

    /**
     * Reads a payment (GET /v1/payments/{id}).
     *
     * @param string $id Payment id (pay_…).
     */
    public function getPayment(string $id): array
    {
        return $this->request('GET', '/v1/payments/' . rawurlencode($id));
    }

    /**
     * Lists the key's payments with one merchant_order_id, newest first (GET /v1/payments).
     *
     * @param string $merchantOrderId Value the payments were created with.
     */
    public function paymentsFor(string $merchantOrderId): array
    {
        return $this->request('GET', '/v1/payments', null, '', ['merchant_order_id' => $merchantOrderId, 'limit' => 100]);
    }

    /**
     * Describes the key: mode, business and scopes (GET /v1/whoami).
     */
    public function whoami(): array
    {
        return $this->request('GET', '/v1/whoami');
    }

    /**
     * Cripay's public configuration (GET /v1/public/config): networks, coins and the currencies prices can be given
     * in. Null when it cannot be read.
     */
    public function publicConfig(): ?array
    {
        $response = $this->request('GET', '/v1/public/config');

        return $response['status'] === 200 && is_array($response['body']) ? $response['body'] : null;
    }

    /**
     * ISO 4217 codes Cripay prices payments in (`fiat_currencies` of the public configuration), upper-case. USD when
     * the configuration does not list them or could not be read.
     *
     * @param array|null $config Result of publicConfig().
     * @return string[]
     */
    public static function fiatCurrencies(?array $config): array
    {
        $codes = [];
        foreach ((array) ($config['fiat_currencies'] ?? []) as $code) {
            if (is_string($code) && preg_match('/^[A-Za-z]{3}$/', $code) === 1) {
                $codes[] = strtoupper($code);
            }
        }

        return $codes ? array_values(array_unique($codes)) : ['USD'];
    }

    /**
     * Error code of an API answer (`error.code`), or "" when there is none.
     *
     * @param array $response Result of request().
     */
    public static function errorCode(array $response): string
    {
        $code = $response['body']['error']['code'] ?? '';

        return is_string($code) ? $code : '';
    }

    /**
     * The default transport.
     *
     * @param string      $method  HTTP method.
     * @param string      $url     Full URL.
     * @param array       $headers Header name => value.
     * @param string|null $body    Request body.
     */
    private static function curl(string $method, string $url, array $headers, ?string $body): array
    {
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'body' => '', 'error' => 'the PHP cURL extension is not installed'];
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $ch = curl_init($url);
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $options);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = $response === false ? curl_error($ch) : '';
        // No curl_close(): it has done nothing since PHP 8.0 and is deprecated in 8.5; the handle is freed here.
        unset($ch);
        if ($response === false || $status === 0) {
            return ['status' => 0, 'body' => '', 'error' => $error !== '' ? $error : 'no response'];
        }

        return ['status' => $status, 'body' => (string) $response, 'error' => ''];
    }
}
