<?php

/**
 * Starting a Cripay payment for a billing panel's invoice.
 *
 * Generated from plugins/billing-core/src (copied into each gateway by scripts/sync.php).
 *
 * @license MIT
 */

namespace Cripay\FOSSBilling\Core;

/**
 * The panel keeps no record of the payments a gateway opens, so Cripay is asked: the payments with the invoice's
 * merchant_order_id that this panel created (same panel, site and invoice in their metadata) are the invoice's
 * attempts. An open one for the same amount and currency is reused, so paying twice never opens a second payment
 * for one invoice; otherwise the next attempt is created with an Idempotency-Key derived from the invoice and the
 * attempt number, so a retried request (a double click, a timeout) returns the same payment instead of a new one.
 */
final class Checkout
{
    /** An unpaid payment that expires within this many seconds is replaced instead of reused. */
    public const MIN_REMAINING_SECONDS = 120;

    /**
     * Opens (or reuses) the payment for an invoice.
     *
     * @param Api   $api     Client with the gateway's key.
     * @param string $mode   Mode of the key ("test" or "live").
     * @param array $invoice `panel`, `site`, `invoice_id`, `client_id`, `merchant_order_id`, `amount` (decimal
     *                       string), `currency`, `description`, `success_url`, `cancel_url`, optional
     *                       `customer_email` and `metadata` (extra keys).
     * @param array $options `accepted_assets`, `accepted_chains` (lists), `expires_in_minutes`, `plugin_version`.
     * @param int   $now     Current Unix time.
     * @return array `['ok' => bool, 'checkout_url' => string, 'payment' => array|null, 'reused' => bool,
     *               'attempt' => int, 'error' => string, 'response' => array|null]`. `error` is the API's error
     *               code, or `api_unreachable` / `invalid_amount` / `invalid_response`.
     */
    public static function start(Api $api, string $mode, array $invoice, array $options, int $now): array
    {
        $amount = Money::normalize($invoice['amount'] ?? null) !== null ? (string) $invoice['amount'] : null;
        if ($amount === null || Money::compare($amount, '0') !== 1) {
            return self::failure('invalid_amount');
        }
        $currency = strtoupper((string) ($invoice['currency'] ?? ''));
        $orderId = (string) $invoice['merchant_order_id'];

        $listed = $api->paymentsFor($orderId);
        if ($listed['status'] !== 200 || !is_array($listed['body']['data'] ?? null)) {
            return self::failure($listed['status'] === 0 ? 'api_unreachable' : (Api::errorCode($listed) ?: 'invalid_response'), $listed);
        }
        $attempts = 0;
        foreach ($listed['body']['data'] as $payment) {
            if (!is_array($payment) || !self::belongsTo($payment, $invoice)) {
                continue;
            }
            // Every earlier payment of the invoice counts as an attempt, so the next Idempotency-Key is always new;
            // only one opened for the invoice's own client is reused (a reinstalled panel numbers invoices again).
            $attempts++;
            if ((string) ($payment['metadata']['client_id'] ?? '') === (string) $invoice['client_id'] && self::reusable($payment, $amount, $currency, $mode, $now)) {
                return [
                    'ok' => true,
                    'checkout_url' => (string) $payment['checkout_url'],
                    'payment' => $payment,
                    'reused' => true,
                    'attempt' => $attempts,
                    'error' => '',
                    'response' => $listed,
                ];
            }
        }

        $attempt = $attempts + 1;
        $body = self::body($invoice, $options, $amount, $currency);
        $response = $api->createPayment($body, self::idempotencyKey($invoice, $attempt, $amount, $currency, $mode, $options));
        $payment = $response['body'];
        if (!in_array($response['status'], [200, 201], true) || !is_array($payment) || empty($payment['id']) || empty($payment['checkout_url'])) {
            return self::failure($response['status'] === 0 ? 'api_unreachable' : (Api::errorCode($response) ?: 'invalid_response'), $response);
        }

        return [
            'ok' => true,
            'checkout_url' => (string) $payment['checkout_url'],
            'payment' => $payment,
            'reused' => false,
            'attempt' => $attempt,
            'error' => '',
            'response' => $response,
        ];
    }

    /**
     * The POST /v1/payments body.
     *
     * @param array  $invoice  See start().
     * @param array  $options  See start().
     * @param string $amount   Decimal string.
     * @param string $currency ISO 4217 code.
     */
    public static function body(array $invoice, array $options, string $amount, string $currency): array
    {
        $metadata = array_merge(
            (array) ($invoice['metadata'] ?? []),
            [
                'panel' => (string) $invoice['panel'],
                'site' => (string) $invoice['site'],
                'invoice_id' => (string) $invoice['invoice_id'],
                'client_id' => (string) $invoice['client_id'],
                'plugin_version' => (string) ($options['plugin_version'] ?? ''),
            ]
        );
        $body = [
            'amount' => $amount,
            'currency' => $currency,
            'merchant_order_id' => (string) $invoice['merchant_order_id'],
            'description' => self::cut((string) ($invoice['description'] ?? ''), 500),
            'success_url' => (string) $invoice['success_url'],
            'cancel_url' => (string) $invoice['cancel_url'],
            'expires_in_minutes' => self::window($options['expires_in_minutes'] ?? 60),
            'metadata' => array_map(static function ($value) {
                return self::cut((string) $value, 500);
            }, $metadata),
        ];
        if ($body['description'] === '') {
            unset($body['description']);
        }
        $email = trim((string) ($invoice['customer_email'] ?? ''));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $body['customer_email'] = $email;
        }
        $assets = self::listSetting($options['accepted_assets'] ?? [], true);
        if ($assets) {
            $body['accepted_assets'] = $assets;
        }
        $chains = self::listSetting($options['accepted_chains'] ?? [], false);
        if ($chains) {
            $body['accepted_chains'] = $chains;
        }

        return $body;
    }

    /**
     * Same invoice, attempt, amount, currency, mode and coin choice: same key, so a retried request never creates a
     * second payment. The site's hash keeps two installations on one Cripay account apart.
     *
     * @param array  $invoice  See start().
     * @param int    $attempt  1 for the invoice's first payment, then 2, 3…
     * @param string $amount   Decimal string.
     * @param string $currency ISO 4217 code.
     * @param string $mode     Key mode.
     * @param array  $options  See start().
     */
    public static function idempotencyKey(array $invoice, int $attempt, string $amount, string $currency, string $mode, array $options): string
    {
        $terms = implode('|', [
            Money::normalize($amount),
            $currency,
            $mode,
            implode(',', self::listSetting($options['accepted_assets'] ?? [], true)),
            implode(',', self::listSetting($options['accepted_chains'] ?? [], false)),
        ]);
        $key = sprintf(
            'cripay-%s-%s-%s-%d-%s',
            preg_replace('/[^a-z0-9]/', '', strtolower((string) $invoice['panel'])),
            substr(hash('sha256', (string) $invoice['site']), 0, 12),
            preg_replace('/[^A-Za-z0-9_.-]/', '', (string) $invoice['merchant_order_id']),
            $attempt,
            substr(hash('sha256', $terms), 0, 12)
        );

        return substr($key, 0, 255);
    }

    /**
     * A comma- or space-separated setting ("USDT, USDC") as the list the API takes: coins upper-case, network ids
     * lower-case, anything else dropped.
     *
     * @param mixed $value  Setting value (string or list).
     * @param bool  $assets True for coins, false for network ids.
     * @return string[]
     */
    public static function listSetting($value, bool $assets): array
    {
        $items = is_array($value) ? $value : preg_split('/[\s,;]+/', (string) $value);
        $out = [];
        foreach ((array) $items as $item) {
            $item = trim((string) $item);
            if ($item === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,39}$/', $item) !== 1) {
                continue;
            }
            $out[] = $assets ? strtoupper($item) : strtolower($item);
        }

        return array_slice(array_values(array_unique($out)), 0, 20);
    }

    /**
     * The payment window the API accepts, in minutes (5 to 2880).
     *
     * @param mixed $minutes Setting value.
     */
    public static function window($minutes): int
    {
        $minutes = is_numeric($minutes) ? (int) $minutes : 60;

        return min(2880, max(5, $minutes));
    }

    /**
     * True when a listed payment was opened by this panel for this invoice.
     *
     * @param array $payment Payment object.
     * @param array $invoice See start().
     */
    public static function belongsTo(array $payment, array $invoice): bool
    {
        $meta = is_array($payment['metadata'] ?? null) ? $payment['metadata'] : [];

        return (string) ($meta['panel'] ?? '') === (string) $invoice['panel']
            && (string) ($meta['site'] ?? '') === (string) $invoice['site']
            && (string) ($meta['invoice_id'] ?? '') === (string) $invoice['invoice_id'];
    }

    /**
     * True when the payment can still take the customer's money for this amount: not final, not held, same amount,
     * currency and mode, and (when nothing was sent yet) not about to expire. One the customer has started paying
     * is reused until it ends, so the rest of a short payment goes to the same payment.
     *
     * @param array  $payment  Payment object.
     * @param string $amount   Decimal string.
     * @param string $currency ISO 4217 code.
     * @param string $mode     Key mode.
     * @param int    $now      Current Unix time.
     */
    public static function reusable(array $payment, string $amount, string $currency, string $mode, int $now): bool
    {
        $status = (string) ($payment['status'] ?? '');
        if (!empty($payment['is_final']) || !in_array($status, ['pending', 'processing', 'underpaid'], true) || empty($payment['checkout_url'])) {
            return false;
        }
        if (strtoupper((string) ($payment['currency'] ?? '')) !== $currency || Money::compare($payment['amount'] ?? null, $amount) !== 0) {
            return false;
        }
        if ((string) ($payment['mode'] ?? '') !== $mode) {
            return false;
        }
        if ($status === 'pending') {
            $expires = isset($payment['expires_at']) ? strtotime((string) $payment['expires_at']) : false;
            if ($expires === false || $expires < $now + self::MIN_REMAINING_SECONDS) {
                return false;
            }
        }

        return true;
    }

    /**
     * The first characters of a string, without splitting a UTF-8 character.
     *
     * @param string $value Text.
     * @param int    $max   Maximum length in characters.
     */
    private static function cut(string $value, int $max): string
    {
        return function_exists('mb_substr') ? mb_substr($value, 0, $max, 'UTF-8') : substr($value, 0, $max);
    }

    /**
     * A failed start.
     *
     * @param string     $error    Error code.
     * @param array|null $response API answer.
     */
    private static function failure(string $error, ?array $response = null): array
    {
        return ['ok' => false, 'checkout_url' => '', 'payment' => null, 'reused' => false, 'attempt' => 0, 'error' => $error, 'response' => $response];
    }
}
