<?php

/**
 * Cripay for FOSSBilling: crypto payments on Cripay's hosted checkout.
 *
 * Install in library/Payment/Adapter/Cripay/ (the extension directory does it for you), then enable it in
 * System → Payment gateways.
 *
 * @license MIT
 * @link https://docs.cripay.app/docs/plugins/fossbilling
 */

declare(strict_types=1);

require_once __DIR__ . '/lib/Signature.php';
require_once __DIR__ . '/lib/Money.php';
require_once __DIR__ . '/lib/Api.php';
require_once __DIR__ . '/lib/Checkout.php';
require_once __DIR__ . '/lib/Events.php';
require_once __DIR__ . '/lib/Notes.php';

use Cripay\FOSSBilling\Core\Api;
use Cripay\FOSSBilling\Core\Checkout;
use Cripay\FOSSBilling\Core\Events;
use Cripay\FOSSBilling\Core\Money;
use Cripay\FOSSBilling\Core\Notes;
use Cripay\FOSSBilling\Core\Signature;

/**
 * The customer pays on Cripay's hosted checkout; FOSSBilling's IPN endpoint (ipn.php?gateway_id=N) receives Cripay's
 * signed webhook, and processTransaction() credits the client and pays the invoice the way FOSSBilling's own Stripe
 * adapter does. Coming back from the checkout never pays an invoice.
 *
 * FOSSBilling's "Test mode" switch on the gateway picks the key: the test key and test webhook secret while it is
 * on, the live ones while it is off.
 */
class Payment_Adapter_Cripay implements FOSSBilling\InjectionAwareInterface
{
    public const VERSION = '1.0.1';

    /** Written in every payment's metadata, so the webhook only acts on payments this panel opened. */
    public const PANEL = 'fossbilling';

    protected ?Pimple\Container $di = null;

    /**
     * @param array $config The gateway's settings plus FOSSBilling's URLs (return_url, cancel_url, notify_url…),
     *                      gateway_id and test_mode.
     */
    public function __construct(private $config)
    {
    }

    public function setDi(Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?Pimple\Container
    {
        return $this->di;
    }

    public static function getConfig(): array
    {
        return [
            'supports_one_time_payments' => true,
            'supports_subscriptions' => false,
            'description' => 'Crypto payments (USDT, USDC, Bitcoin) on Cripay\'s hosted checkout. An invoice is paid only when Cripay\'s signed webhook confirms the payment. '
                . 'In Cripay → Developers → Webhooks, add the address <code>https://your-billing-site/ipn.php?gateway_id=N</code> (N is the number at the end of this page\'s address) and the payment events, in the same mode as the key, and paste its secret below. '
                . 'Turn on <strong>Test mode</strong> to use the test key: payments are then paid by Cripay\'s simulator and no real money moves.',
            'logo' => [
                'logo' => 'Cripay/cripay.png',
                'height' => '30px',
                'width' => '30px',
            ],
            'form' => [
                'api_key' => [
                    'password', [
                        'label' => 'Live API key (cpr_live_…)',
                        'description' => 'From your Cripay console → Developers → Keys → New live key, with the mode on Live.',
                        'required_when' => ['enabled' => true, 'test_mode' => false],
                        'secret' => true,
                    ],
                ],
                'webhook_secret' => [
                    'password', [
                        'label' => 'Live webhook secret (whsec_…)',
                        'required_when' => ['enabled' => true, 'test_mode' => false],
                        'secret' => true,
                    ],
                ],
                'test_api_key' => [
                    'password', [
                        'label' => 'Test API key (cpr_test_…)',
                        'description' => 'Used while Test mode is on. Test payments are paid by Cripay\'s simulator and still mark invoices paid, so use a test client.',
                        'required_when' => ['enabled' => true, 'test_mode' => true],
                        'secret' => true,
                    ],
                ],
                'test_webhook_secret' => [
                    'password', [
                        'label' => 'Test webhook secret (whsec_…)',
                        'required_when' => ['enabled' => true, 'test_mode' => true],
                        'secret' => true,
                    ],
                ],
                'accepted_assets' => [
                    'text', [
                        'label' => 'Accepted coins (optional)',
                        'description' => 'Comma-separated, for example `USDT, USDC`. Empty: the coins set in your Cripay console.',
                    ],
                ],
                'accepted_chains' => [
                    'text', [
                        'label' => 'Accepted networks (optional)',
                        'description' => 'Comma-separated network ids, for example `tron, base`. Empty: every network of your Cripay account.',
                    ],
                ],
                'payment_window' => [
                    'text', [
                        'label' => 'Payment window in minutes (optional, default 60)',
                        'description' => 'How long the customer has to send the payment, 5 to 2880. A transfer that arrives up to an hour late, or up to 24 hours late on Bitcoin, still pays the invoice.',
                    ],
                ],
                'api_url' => [
                    'text', [
                        'label' => 'API URL (advanced, optional)',
                        'description' => 'Leave empty. Only to test against another Cripay API.',
                    ],
                ],
            ],
        ];
    }

    /**
     * The page the client sees after choosing Cripay on an invoice: it opens (or reuses) the invoice's payment and
     * sends the client to Cripay's checkout.
     */
    public function getHtml($api_admin, $invoice_id, $subscription): string
    {
        [$key, $secret] = $this->credentials();
        $mode = Api::keyMode($key);
        if ($mode === '' || !Api::isWebhookSecret($secret)) {
            $this->log('error', 'the gateway needs an API key and a webhook secret for the current mode (System → Payment gateways → Cripay)');

            return self::message('Crypto payments are unavailable right now. Please choose another payment method.');
        }
        $invoice = $this->di['db']->load('Invoice', (int) $invoice_id);
        if (!$invoice instanceof Model_Invoice || $invoice->status !== Model_Invoice::STATUS_UNPAID) {
            return self::message('This invoice cannot be paid right now.');
        }
        $invoiceService = $this->di['mod_service']('Invoice');
        $amount = Money::fromPanel($invoiceService->getTotalWithTax($invoice));
        if ($amount === null || Money::compare($amount, '0') !== 1) {
            return self::message('There is nothing to pay on this invoice.');
        }
        $client = $this->di['db']->load('Client', (int) $invoice->client_id);
        $number = trim(($invoice->serie ?? '') . ($invoice->nr ?? ''));

        $result = Checkout::start(
            $this->api($key),
            $mode,
            [
                'panel' => self::PANEL,
                'site' => self::site(),
                'invoice_id' => (string) $invoice->id,
                'client_id' => (string) $invoice->client_id,
                'merchant_order_id' => self::PANEL . '-' . $invoice->id,
                'amount' => $amount,
                'currency' => (string) $invoice->currency,
                'description' => sprintf('Invoice %s at %s', $number !== '' ? $number : '#' . $invoice->id, self::companyName()),
                'success_url' => (string) ($this->config['return_url'] ?? ''),
                'cancel_url' => (string) ($this->config['cancel_url'] ?? ''),
                'customer_email' => $client ? (string) ($client->email ?? '') : '',
            ],
            [
                'accepted_assets' => (string) ($this->config['accepted_assets'] ?? ''),
                'accepted_chains' => (string) ($this->config['accepted_chains'] ?? ''),
                'expires_in_minutes' => ($this->config['payment_window'] ?? '') ?: 60,
                'plugin_version' => self::VERSION,
            ],
            time()
        );

        if (!$result['ok']) {
            $this->log('error', sprintf('could not open a payment for invoice %d (%s %s): %s', $invoice->id, $amount, $invoice->currency, self::adminHint($result['error'])));
            if ($result['error'] === 'rate_unavailable') {
                return self::message(sprintf('The %s exchange rate is briefly unavailable. Please try again in a minute.', $invoice->currency));
            }
            if ($result['error'] === 'unsupported_currency') {
                return self::message(sprintf('Crypto payments are not available for invoices in %s. Please choose another payment method.', $invoice->currency));
            }

            return self::message('Crypto payments are unavailable right now. Please try again in a moment or choose another payment method.');
        }
        $url = (string) $result['checkout_url'];
        $this->log('info', sprintf('invoice %d → payment %s (%s, %s mode, %s %s)', $invoice->id, $result['payment']['id'], $result['reused'] ? 'reused' : 'attempt ' . $result['attempt'], $mode, $amount, $invoice->currency));

        $notice = $mode === 'test' ? '<p class="text-muted small">Test mode: Cripay\'s simulator pays this payment; no real money moves.</p>' : '';

        return '<div class="cripay-pay">' . $notice
            . '<p>You will complete the payment on Cripay\'s secure checkout.</p>'
            . '<a class="btn btn-primary" id="cripay-pay" href="' . htmlspecialchars($url, ENT_QUOTES) . '">Pay with crypto</a>'
            . '<script>window.location.href = ' . json_encode($url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) . ';</script>'
            . '</div>';
    }

    /**
     * Handles one delivery to ipn.php?gateway_id=N. FOSSBilling has already stored it as a transaction ($id); this
     * verifies the signature on the exact bytes received, decides what the event does and records the outcome on
     * that transaction. A refused signature throws with code 400 (FOSSBilling answers 400), a gateway without key or
     * secret 503, and a failure while applying 500, so Cripay retries.
     *
     * Under PHP-FPM, FOSSBilling answers a JSON webhook with 200 before it processes it, so these codes only reach
     * Cripay under mod_php; a failure is then recorded on the transaction, and Invoices → Transactions → Process
     * runs it again. The five-minute window is measured against the time FOSSBilling received the delivery (the
     * transaction's created_at), so processing it again later is not refused as stale.
     */
    public function processTransaction($api_admin, $id, $data, $gateway_id): void
    {
        $tx = $this->di['db']->getExistingModelById('Transaction', (int) $id);
        [$key, $secret] = $this->credentials();
        $mode = Api::keyMode($key);
        if ($mode === '' || !Api::isWebhookSecret($secret)) {
            throw new Payment_Exception('Cripay webhook refused: the gateway has no API key or webhook secret for the current mode.', [], 503);
        }
        $raw = (string) ($data['http_raw_post_data'] ?? '');
        $server = is_array($data['server'] ?? null) ? $data['server'] : [];
        if (!Signature::verify($raw, Signature::header($server, 'X-CryptoPay-Signature'), Signature::header($server, 'X-CryptoPay-Timestamp'), $secret, self::receivedAt($tx))) {
            $this->log('warning', 'webhook refused: the signature does not match the webhook secret, or the timestamp is more than five minutes off');

            throw new Payment_Exception('Cripay webhook refused: invalid or stale signature.', [], 400);
        }
        $event = json_decode($raw, true);
        if (!is_array($event) || empty($event['type'])) {
            throw new Payment_Exception('Cripay webhook refused: the body is not an event.', [], 400);
        }

        $ref = Events::references($event);
        $tx->txn_id = $ref['payment_id'] !== '' ? $ref['payment_id'] : null;
        $tx->txn_status = $ref['type'];
        $tx->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($tx);

        if ($ref['payment_id'] === '') {
            $this->finish($tx, 'Cripay event ' . $ref['type'] . ': nothing to do.');

            return;
        }
        try {
            $this->withLock((int) $gateway_id, $ref['payment_id'], function () use ($tx, $event, $ref, $mode, $gateway_id): void {
                $this->handle($tx, $event, $ref, $mode, (int) $gateway_id);
            });
        } catch (Payment_Exception $e) {
            throw $e;
        } catch (Throwable $e) {
            // FOSSBilling answers 200 to an exception without an HTTP-range code: 500 makes Cripay retry.
            $this->log('error', sprintf('event %s for payment %s could not be applied: %s', $ref['event_id'], $ref['payment_id'], $e->getMessage()));

            throw new Payment_Exception('Cripay: the event could not be applied; Cripay retries.', [], 500);
        }
    }

    /**
     * When FOSSBilling received the delivery (the transaction's created_at, in the server's time zone), or now.
     */
    private static function receivedAt(Model_Transaction $tx): int
    {
        $created = strtotime((string) ($tx->created_at ?? ''));

        return $created !== false ? $created : time();
    }

    /**
     * Decides and applies one verified event while holding the payment's lock.
     */
    private function handle(Model_Transaction $tx, array $event, array $ref, string $mode, int $gatewayId): void
    {
        $site = self::site();
        $invoice = null;
        if ($ref['panel'] === self::PANEL && $ref['site'] === $site && ctype_digit($ref['invoice_id'])) {
            $found = $this->di['db']->load('Invoice', (int) $ref['invoice_id']);
            $invoice = $found instanceof Model_Invoice && $found->id ? $found : null;
        }
        $decision = Events::decide($event, [
            'panel' => self::PANEL,
            'site' => $site,
            'mode' => $mode,
            'invoice' => $invoice ? [
                'client_id' => (string) $invoice->client_id,
                'currency' => (string) $invoice->currency,
                'paid' => $invoice->status === Model_Invoice::STATUS_PAID,
            ] : null,
            'record' => $this->recordState($gatewayId, $ref['payment_id'], (int) $tx->id),
            'seen' => $this->seen($gatewayId, $ref['payment_id'], $ref['event_id'], (int) $tx->id),
        ]);
        $payment = (array) $ref['payment'];
        $this->log('info', sprintf('event %s (%s) for payment %s, invoice %s: %s (%s)', $ref['event_id'], $ref['type'], $ref['payment_id'], $ref['invoice_id'] ?: '-', $decision['action'], $decision['reason']));
        if ($invoice) {
            $tx->invoice_id = $invoice->id;
        }

        if ($decision['action'] === 'ignore') {
            $this->finish($tx, sprintf('Cripay event %s for payment %s ignored (%s).', $ref['type'], $ref['payment_id'], $decision['reason']));

            return;
        }
        $note = Notes::text($decision['reason'], $payment);
        if ($decision['action'] !== 'pay') {
            $this->finish($tx, $note);

            return;
        }

        // pay: the amount Cripay confirmed, in the invoice's currency, credited to the client and spent on the
        // invoice, as FOSSBilling's own gateways do.
        $transactionService = $this->di['mod_service']('Invoice', 'Transaction');
        if (!$transactionService->claimForProcessing((int) $tx->id)) {
            return;
        }
        $invoiceService = $this->di['mod_service']('Invoice');
        $amount = (string) $payment['amount'];
        $tx->amount = $amount;
        $tx->currency = strtoupper((string) $payment['currency']);
        $tx->type = Payment_Transaction::TXTYPE_PAYMENT;
        $tx->status = Model_Transaction::STATUS_PROCESSING;
        $this->di['db']->store($tx);

        $client = $this->di['db']->getExistingModelById('Client', (int) $invoice->client_id);
        // A delivery that credited the client and then failed (its transaction is an error) must not credit it again.
        if (!$this->credited($gatewayId, $ref['payment_id'])) {
            $this->di['mod_service']('client')->addFunds($client, $amount, 'Cripay payment ' . $ref['payment_id'], ['type' => 'transaction', 'rel_id' => $tx->id]);
        }
        if ($invoice->status === Model_Invoice::STATUS_UNPAID) {
            if ($invoiceService->isInvoiceTypeDeposit($invoice)) {
                $invoiceService->markAsPaid($invoice);
            } else {
                if (!$invoice->approved) {
                    $invoiceService->approveInvoice($invoice, ['use_credits' => false]);
                }
                $invoiceService->payInvoiceWithCredits($invoice);
            }
            $fresh = $this->di['db']->load('Invoice', (int) $invoice->id);
            if ($fresh instanceof Model_Invoice && $fresh->status !== Model_Invoice::STATUS_PAID) {
                $note .= ' The invoice total is more than this payment, so the amount was added to the client\'s credit and the invoice stays unpaid.';
            }
        } else {
            $note .= sprintf(' The invoice is %s, so the amount was added to the client\'s credit instead.', $invoice->status);
        }
        $this->finish($tx, $note);
    }

    /**
     * The state of this payment in FOSSBilling: "paid" once a transaction of this gateway recorded it as a payment,
     * else the outcome of its latest handled event ("pending" or "failed"), or "".
     */
    private function recordState(int $gatewayId, string $paymentId, int $currentId): string
    {
        $paid = $this->di['db']->findOne(
            'Transaction',
            'gateway_id = :gateway_id AND txn_id = :txn_id AND id != :id AND type = :type AND status IN (:s1, :s2)',
            [':gateway_id' => $gatewayId, ':txn_id' => $paymentId, ':id' => $currentId, ':type' => Payment_Transaction::TXTYPE_PAYMENT, ':s1' => Model_Transaction::STATUS_PROCESSING, ':s2' => Model_Transaction::STATUS_PROCESSED]
        );
        if ($paid instanceof Model_Transaction) {
            return 'paid';
        }
        $latest = $this->di['db']->findOne(
            'Transaction',
            'gateway_id = :gateway_id AND txn_id = :txn_id AND id != :id AND status = :status AND txn_status IN (:a, :b, :c, :d) ORDER BY id DESC',
            [':gateway_id' => $gatewayId, ':txn_id' => $paymentId, ':id' => $currentId, ':status' => Model_Transaction::STATUS_PROCESSED, ':a' => 'payment.processing', ':b' => 'payment.underpaid', ':c' => 'payment.expired', ':d' => 'payment.failed']
        );
        if (!$latest instanceof Model_Transaction) {
            return '';
        }

        return in_array($latest->txn_status, ['payment.processing', 'payment.underpaid'], true) ? 'pending' : 'failed';
    }

    /**
     * True when a delivery of this payment already added its amount to the client's balance, whatever happened to
     * that delivery afterwards.
     */
    private function credited(int $gatewayId, string $paymentId): bool
    {
        $count = $this->di['dbal']->fetchOne(
            'SELECT COUNT(*) FROM client_balance cb JOIN `transaction` t ON t.id = cb.rel_id WHERE cb.type = :type AND t.gateway_id = :gateway_id AND t.txn_id = :txn_id',
            ['type' => 'transaction', 'gateway_id' => $gatewayId, 'txn_id' => $paymentId]
        );

        return (int) $count > 0;
    }

    /**
     * True when another delivery of this event (same event id, kept in the stored request body) was handled.
     */
    private function seen(int $gatewayId, string $paymentId, string $eventId, int $currentId): bool
    {
        if ($eventId === '') {
            return false;
        }
        // "!" escapes LIKE's wildcards the same way in MySQL and MariaDB (event ids carry "_").
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $eventId) . '%';
        $other = $this->di['db']->findOne(
            'Transaction',
            "gateway_id = :gateway_id AND txn_id = :txn_id AND id != :id AND status = :status AND ipn LIKE :evt ESCAPE '!'",
            [':gateway_id' => $gatewayId, ':txn_id' => $paymentId, ':id' => $currentId, ':status' => Model_Transaction::STATUS_PROCESSED, ':evt' => $like]
        );

        return $other instanceof Model_Transaction;
    }

    /**
     * Marks the delivery's transaction handled, with the note FOSSBilling shows in Invoices → Transactions.
     */
    private function finish(Model_Transaction $tx, string $note): void
    {
        $tx->status = Model_Transaction::STATUS_PROCESSED;
        $tx->note = mb_substr($note, 0, 1000);
        $tx->error = null;
        $tx->error_code = null;
        $tx->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($tx);
    }

    /**
     * Runs $callback holding a MySQL named lock for the payment, so two deliveries of one payment are never applied
     * at once.
     */
    private function withLock(int $gatewayId, string $paymentId, callable $callback): void
    {
        $name = 'fb:cripay:' . substr(hash('sha256', $gatewayId . ':' . $paymentId), 0, 48);
        $acquired = (int) $this->di['dbal']->fetchOne('SELECT GET_LOCK(:lock_name, 10)', ['lock_name' => $name]);
        if ($acquired !== 1) {
            throw new Payment_Exception('Cripay: another delivery of this payment is being applied; Cripay retries.', [], 503);
        }

        try {
            $callback();
        } finally {
            $this->di['dbal']->fetchOne('SELECT RELEASE_LOCK(:lock_name)', ['lock_name' => $name]);
        }
    }

    /**
     * The key and webhook secret of the mode FOSSBilling's Test mode switch selects.
     *
     * @return array{0: string, 1: string}
     */
    private function credentials(): array
    {
        $test = !empty($this->config['test_mode']);
        $key = trim((string) ($this->config[$test ? 'test_api_key' : 'api_key'] ?? ''));
        $secret = trim((string) ($this->config[$test ? 'test_webhook_secret' : 'webhook_secret'] ?? ''));
        // A live key under Test mode (or a test key with it off) is refused: the switch and the key must agree.
        if (Api::keyMode($key) !== ($test ? 'test' : 'live')) {
            $key = '';
        }

        return [$key, $secret];
    }

    private function api(string $key): Api
    {
        $version = class_exists('FOSSBilling\\Version') ? (string) FOSSBilling\Version::VERSION : 'unknown';

        return new Api($key, (string) ($this->config['api_url'] ?? ''), 'Cripay-FOSSBilling/' . self::VERSION . ' FOSSBilling/' . $version . ' PHP/' . PHP_VERSION);
    }

    /**
     * This installation's host (and port), written in each payment's metadata: two FOSSBilling installations on one
     * Cripay account never act on each other's payments.
     */
    public static function site(): string
    {
        $url = defined('SYSTEM_URL') ? (string) SYSTEM_URL : '';
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $port = parse_url($url, PHP_URL_PORT);

        return $host . ($port ? ':' . $port : '');
    }

    private static function companyName(): string
    {
        $host = parse_url(defined('SYSTEM_URL') ? (string) SYSTEM_URL : '', PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : 'FOSSBilling';
    }

    private static function adminHint(string $code): string
    {
        return match ($code) {
            'fee_credit_exhausted', 'fee_credit_insufficient' => $code . ': top up your fee credit in the Cripay console',
            'no_payout_address', 'evm_network_unavailable' => $code . ': add the wallet where you get paid on that network in the Cripay console (Where you receive; in an older console, Settings → Payout wallets)',
            'network_unavailable' => $code . ': every network you accept is paused right now; accept another one',
            'unsupported_currency' => $code . ': Cripay does not price payments in this currency yet',
            'invalid_api_key', 'unauthorized', 'forbidden' => $code . ': the API key was rejected',
            'api_unreachable' => 'the Cripay API could not be reached',
            default => $code,
        };
    }

    private function log(string $level, string $message): void
    {
        if ($this->di && isset($this->di['logger'])) {
            // FOSSBilling's logger formats with vsprintf: keep the message free of placeholders.
            $this->di['logger']->setChannel('billing')->{$level === 'warning' ? 'warn' : $level}('%s', 'Cripay: ' . $message);
        }
    }

    private static function message(string $text): string
    {
        return '<p class="cripay-pay">' . htmlspecialchars($text, ENT_QUOTES) . '</p>';
    }
}
