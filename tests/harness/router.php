<?php

/**
 * A fake FOSSBilling for plugins/billing-core/tests/harness-e2e.mjs: `php -S 127.0.0.1:PORT router.php` with
 * HARNESS_STATE (a directory for its SQLite file) and HARNESS_URL (its own base URL). It loads the adapter exactly as
 * shipped (plugins/fossbilling/Cripay/Cripay.php) on top of the stand-ins in stubs.php, and serves:
 *
 *  - POST /ipn.php?gateway_id=1   FOSSBilling's IPN endpoint as under mod_php: the delivery is stored as a received
 *                                 transaction, processTransaction() runs, an exception answers its HTTP-range code
 *  - /_harness/*                  what the test drives: settings, invoices, the payment page, state
 *
 * Test code, never shipped.
 */

declare(strict_types=1);

require __DIR__ . '/../../../billing-core/tests/harness/Store.php';
require __DIR__ . '/stubs.php';

use CripayHarness\Store;

define('SYSTEM_URL', rtrim((string) getenv('HARNESS_URL'), '/') . '/');
require __DIR__ . '/../../Cripay/Cripay.php';

harness_boot();

const GATEWAY_ID = 1;
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$di = harness_di();
$adapter = static function () use ($di): Payment_Adapter_Cripay {
    $config = (array) Store::setting('config', []);
    $invoiceUrl = SYSTEM_URL . 'invoice/' . (Store::setting('current_hash') ?? '');
    // FOSSBilling's PayGateway service adds its URLs to the gateway's settings.
    $adapter = new Payment_Adapter_Cripay($config + ['return_url' => $invoiceUrl, 'cancel_url' => $invoiceUrl, 'notify_url' => SYSTEM_URL . 'ipn.php?gateway_id=' . GATEWAY_ID]);
    $adapter->setDi($di);

    return $adapter;
};

switch ($path) {
    case '/ipn.php':
        $server = [];
        foreach ($_SERVER as $key => $value) {
            if (is_string($value)) {
                $server[$key] = $value;
            }
        }
        $raw = (string) file_get_contents('php://input');
        $ipn = ['source' => 'ipn', 'get' => $_GET, 'post' => [], 'http_raw_post_data' => $raw, 'server' => $server];
        $id = Store::insert('transaction', ['gateway_id' => (int) ($_GET['gateway_id'] ?? 0), 'status' => Model_Transaction::STATUS_RECEIVED, 'ipn' => json_encode($ipn), 'created_at' => Store::setting('clock') ?? date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);

        try {
            $adapter()->processTransaction(null, $id, $ipn, (int) $_GET['gateway_id']);
        } catch (Exception $e) {
            // ServiceTransaction::markTransactionError(), then ApiResponseFactory::error().
            $tx = Store::row('SELECT status FROM "transaction" WHERE id = ?', [$id]);
            if ($tx['status'] !== Model_Transaction::STATUS_PROCESSED) {
                Store::update('transaction', $id, ['status' => Model_Transaction::STATUS_ERROR, 'error' => $e->getMessage(), 'error_code' => (string) $e->getCode()]);
            }
            $code = (int) $e->getCode();
            Store::json(['result' => null, 'error' => ['message' => $e->getMessage(), 'code' => $code]], $code >= 400 && $code <= 599 ? $code : 200);
        }
        Store::json(['result' => $id, 'error' => null]);
        // no break: json() exits.

    case '/_harness/reprocess':
        // Invoices → Transactions → Process: the stored delivery runs again.
        $in = Store::input();
        $tx = Store::row('SELECT * FROM "transaction" WHERE id = ?', [(int) $in['id']]);
        try {
            $adapter()->processTransaction(null, (int) $tx['id'], json_decode($tx['ipn'], true), (int) $tx['gateway_id']);
            Store::json(['ok' => true]);
        } catch (Exception $e) {
            Store::update('transaction', (int) $tx['id'], ['status' => Model_Transaction::STATUS_ERROR, 'error' => $e->getMessage(), 'error_code' => (string) $e->getCode()]);
            Store::json(['ok' => false, 'code' => $e->getCode(), 'error' => $e->getMessage()]);
        }
        // no break: json() exits.

    case '/_harness/configure':
        Store::setSetting('config', Store::input());
        Store::json(['ok' => true]);

    case '/_harness/set':
        foreach (Store::input() as $key => $value) {
            Store::setSetting($key, $value);
        }
        Store::json(['ok' => true]);

    case '/_harness/config-form':
        Store::json(Payment_Adapter_Cripay::getConfig());

    case '/_harness/invoice':
        $in = Store::input();
        $client = Store::row('SELECT id FROM client WHERE id = ?', [(int) ($in['client_id'] ?? 7)]);
        if (!$client) {
            Store::rows('INSERT INTO client (id, email, currency) VALUES (?, ?, ?)', [(int) ($in['client_id'] ?? 7), (string) ($in['email'] ?? 'cripay-test-harness@cripay.app'), (string) ($in['currency'] ?? 'USD')]);
        }
        $id = Store::insert('invoice', ['client_id' => (int) ($in['client_id'] ?? 7), 'currency' => (string) ($in['currency'] ?? 'USD'), 'total' => (string) $in['total'], 'status' => Model_Invoice::STATUS_UNPAID, 'approved' => 1, 'serie' => 'FOSS', 'nr' => (string) random_int(1000, 9999), 'hash' => bin2hex(random_bytes(8))]);
        Store::json(['id' => $id]);

    case '/_harness/pay':
        $in = Store::input();
        $row = Store::row('SELECT hash FROM invoice WHERE id = ?', [(int) $in['invoice_id']]);
        Store::setSetting('current_hash', $row['hash']);
        Store::json(['html' => $adapter()->getHtml(null, (int) $in['invoice_id'], false)]);

    case '/_harness/state':
        $id = (int) ($_GET['invoice_id'] ?? 0);
        $row = Store::row('SELECT * FROM invoice WHERE id = ?', [$id]);
        Store::json([
            'status' => $row['status'] ?? null,
            'hash' => $row['hash'] ?? null,
            'balance' => (float) (Store::row('SELECT COALESCE(SUM(amount), 0) AS b FROM client_balance WHERE client_id = ?', [(int) ($row['client_id'] ?? 0)])['b'] ?? 0),
            'credits' => array_column(Store::rows("SELECT description FROM client_balance WHERE client_id = ? AND type = 'transaction' ORDER BY id", [(int) ($row['client_id'] ?? 0)]), 'description'),
            'transactions' => Store::rows('SELECT id, invoice_id, txn_id, txn_status, type, amount, currency, status, note, error FROM "transaction" ORDER BY id'),
            'log' => array_column(Store::rows('SELECT message FROM harness_log ORDER BY id'), 'message'),
        ]);
}

Store::json(['error' => 'not_found'], 404);
