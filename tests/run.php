<?php

/**
 * Unit tests of the FOSSBilling adapter that run without FOSSBilling and without an API: its settings form, which key
 * FOSSBilling's Test mode switch selects, the manifest FOSSBilling's extension directory validates, the webhook's
 * signature checks and what each verified event does to an invoice. The adapter runs on the harness's stand-ins
 * (tests/harness/stubs.php) with a throwaway SQLite file. The decision rules themselves are tested once, in
 * plugins/billing-core/tests/run.php; the end to end with a Cripay API in test mode is
 * plugins/billing-core/tests/harness-e2e.mjs, and tests/e2e.mjs runs the adapter in FOSSBilling's official image.
 *
 *   php plugins/fossbilling/tests/run.php
 */

declare(strict_types=1);

require __DIR__ . '/../../billing-core/tests/harness/Store.php';
require __DIR__ . '/../../billing-core/tests/harness/Fixture.php';
require __DIR__ . '/harness/stubs.php';

use CripayHarness\Checks;
use CripayHarness\Fixture;
use CripayHarness\Store;

define('SYSTEM_URL', 'https://billing.example.test/');
require __DIR__ . '/../Cripay/Cripay.php';
Fixture::stateDir('fossbilling');
harness_boot();

{
    function check($name, $actual, $expected)
    {
        Checks::check($name, $actual, $expected);
    }

    $config = Payment_Adapter_Cripay::getConfig();
    $form = $config['form'];
    check('one-time payments, no subscriptions', [$config['supports_one_time_payments'], $config['supports_subscriptions']], [true, false]);
    check('settings fields', array_keys($form), ['api_key', 'webhook_secret', 'test_api_key', 'test_webhook_secret', 'accepted_assets', 'accepted_chains', 'payment_window', 'api_url']);
    $secrets = array_keys(array_filter($form, fn ($field) => !empty($field[1]['secret'])));
    check('keys and webhook secrets are secret fields (hidden by FOSSBilling)', $secrets, ['api_key', 'webhook_secret', 'test_api_key', 'test_webhook_secret']);
    check('live credentials required while Test mode is off', [$form['api_key'][1]['required_when'], $form['webhook_secret'][1]['required_when']], [['enabled' => true, 'test_mode' => false], ['enabled' => true, 'test_mode' => false]]);
    check('test credentials required while Test mode is on', [$form['test_api_key'][1]['required_when'], $form['test_webhook_secret'][1]['required_when']], [['enabled' => true, 'test_mode' => true], ['enabled' => true, 'test_mode' => true]]);
    check('the gateway page explains the webhook URL', strpos($config['description'], 'ipn.php?gateway_id=N') !== false, true);
    check('logo file ships with the adapter', is_file(__DIR__ . '/../Cripay/' . substr($config['logo']['logo'], strlen('Cripay/'))), true);

    $credentials = new ReflectionMethod(Payment_Adapter_Cripay::class, 'credentials');
    $test = 'cpr_test_' . str_repeat('a1', 24);
    $live = 'cpr_live_' . str_repeat('b2', 24);
    $secret = 'whsec_' . str_repeat('c3', 24);
    $base = ['api_key' => $live, 'webhook_secret' => $secret . 'L', 'test_api_key' => $test, 'test_webhook_secret' => $secret . 'T'];
    check('Test mode on: the test key and test secret', $credentials->invoke(new Payment_Adapter_Cripay($base + ['test_mode' => 1])), [$test, $secret . 'T']);
    check('Test mode off: the live key and live secret', $credentials->invoke(new Payment_Adapter_Cripay($base + ['test_mode' => 0])), [$live, $secret . 'L']);
    check('Test mode on with a live key in the test field: refused', $credentials->invoke(new Payment_Adapter_Cripay(['test_api_key' => $live, 'test_webhook_secret' => $secret, 'test_mode' => 1]))[0], '');
    check('Test mode off with a test key in the live field: refused (a test key never takes real payments)', $credentials->invoke(new Payment_Adapter_Cripay(['api_key' => $test, 'webhook_secret' => $secret, 'test_mode' => 0]))[0], '');
    check('no key: refused', $credentials->invoke(new Payment_Adapter_Cripay(['test_mode' => 1]))[0], '');

    // FOSSBilling's extension directory: root manifest.json (schema of FOSSBilling/api extension-packaging).
    $manifestRaw = file_get_contents(__DIR__ . '/../Cripay/manifest.json');
    $manifest = json_decode($manifestRaw, true);
    check('manifest: UTF-8 JSON without a byte order mark', [is_array($manifest), substr($manifestRaw, 0, 3) !== "\xEF\xBB\xBF"], [true, true]);
    check('manifest: only the fields the schema allows', array_values(array_diff(array_keys($manifest), ['manifest_version', 'type', 'id', 'name', 'version', 'description', 'author', 'license', 'homepage_url', 'requires'])), []);
    check('manifest: version 1, payment gateway, id cripay', [$manifest['manifest_version'], $manifest['type'], $manifest['id']], [1, 'payment-gateway', 'cripay']);
    check('manifest: id matches the adapter folder', ucfirst($manifest['id']), 'Cripay');
    check('manifest: semantic version equal to the adapter\'s', [preg_match('/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/', $manifest['version']), $manifest['version']], [1, Payment_Adapter_Cripay::VERSION]);
    check('manifest: description of 1 to 500 characters', strlen($manifest['description']) > 0 && mb_strlen($manifest['description']) <= 500, true);
    check('manifest: author name and URL', [isset($manifest['author']['name']), str_starts_with($manifest['author']['url'] ?? '', 'https://')], [true, true]);
    check('manifest: SPDX licence', preg_match('/^[A-Za-z0-9.\-+_:() |]+$/', $manifest['license']), 1);
    check('manifest: requires FOSSBilling and PHP', [isset($manifest['requires']['fossbilling']), isset($manifest['requires']['php'])], [true, true]);
    check('manifest: one root icon', file_exists(__DIR__ . '/../Cripay/icon.svg'), true);

    // The webhook: deliveries stored by ipn.php, then processTransaction().
    $test = 'cpr_test_' . str_repeat('a1', 24);
    $adapter = new Payment_Adapter_Cripay(['test_mode' => 1, 'test_api_key' => $test, 'test_webhook_secret' => Fixture::SECRET]);
    $adapter->setDi(harness_di());
    $site = Payment_Adapter_Cripay::site();
    Store::rows("INSERT INTO client (id, email, currency) VALUES (7, 'cripay-test-unit@cripay.app', 'USD')");
    $invoice = fn (string $total = '25.00', string $currency = 'USD') => Store::insert('invoice', ['client_id' => 7, 'currency' => $currency, 'total' => $total, 'status' => 'unpaid', 'approved' => 1, 'hash' => bin2hex(random_bytes(4))]);
    $payment = fn (int $id, array $over = []) => Fixture::payment('fossbilling', $site, $id, 7, $over);
    /** ipn.php: store the delivery, process it; the exception's code is what FOSSBilling answers. */
    $deliver = function (array $event, ?int $ts = null, string $secret = Fixture::SECRET, ?string $received = null) use ($adapter): array {
        [$raw, $signature, $timestamp] = Fixture::signed($event, $secret, $ts);
        $ipn = ['http_raw_post_data' => $raw, 'server' => ['HTTP_X_CRYPTOPAY_SIGNATURE' => $signature, 'HTTP_X_CRYPTOPAY_TIMESTAMP' => $timestamp]];
        $id = Store::insert('transaction', ['gateway_id' => 1, 'status' => 'received', 'ipn' => json_encode($ipn), 'created_at' => $received ?? date('Y-m-d H:i:s')]);
        try {
            $adapter->processTransaction(null, $id, $ipn, 1);
        } catch (Payment_Exception $e) {
            Store::update('transaction', $id, ['status' => 'error', 'error' => $e->getMessage()]);

            return [$e->getCode(), null];
        }
        $tx = Store::row('SELECT status, note FROM "transaction" WHERE id = ?', [$id]);

        return [200, $tx['note']];
    };
    $state = function (int $id): array {
        $row = Store::row('SELECT status FROM invoice WHERE id = ?', [$id]);
        $payments = Store::rows("SELECT txn_id, amount FROM \"transaction\" WHERE invoice_id = ? AND type = 'payment' AND status = 'processed' ORDER BY id", [$id]);
        $balance = Store::row('SELECT COALESCE(SUM(amount), 0) AS b FROM client_balance WHERE client_id = 7');

        return [$row['status'], array_map(fn ($t) => $t['txn_id'] . ' ' . $t['amount'], $payments), round((float) $balance['b'], 2)];
    };

    $i1 = $invoice();
    $confirmed1 = Fixture::event('payment.confirmed', $payment($i1, ['status' => 'confirmed']));
    check('unsigned: 400', (function () use ($adapter, $confirmed1) {
        $ipn = ['http_raw_post_data' => json_encode($confirmed1), 'server' => ['HTTP_X_CRYPTOPAY_TIMESTAMP' => (string) time()]];
        $id = Store::insert('transaction', ['gateway_id' => 1, 'status' => 'received', 'ipn' => json_encode($ipn), 'created_at' => date('Y-m-d H:i:s')]);
        try {
            $adapter->processTransaction(null, $id, $ipn, 1);
        } catch (Payment_Exception $e) {
            return $e->getCode();
        }

        return 200;
    })(), 400);
    check('forged: 400', $deliver($confirmed1, null, 'whsec_another_secret_value')[0], 400);
    check('stale (six minutes before it was received): 400', $deliver($confirmed1, time() - 360)[0], 400);
    check('future-dated: 400', $deliver($confirmed1, time() + 360)[0], 400);
    check('refused requests changed nothing', $state($i1), ['unpaid', [], 0.0]);
    check('confirmed: paid', $deliver($confirmed1)[0], 200);
    check('confirmed: one payment of the amount, the client credited and the credit spent', $state($i1), ['paid', ['pay_unit_' . $i1 . ' 25.00'], 0.0]);
    check('the same event again: duplicate, nothing more', [str_contains((string) $deliver($confirmed1)[1], 'duplicate_event'), $state($i1)], [true, ['paid', ['pay_unit_' . $i1 . ' 25.00'], 0.0]]);
    check('another event of the paid payment: already paid', str_contains((string) $deliver(Fixture::event('payment.overpaid', $payment($i1, ['status' => 'overpaid'])))[1], 'already_paid'), true);
    check('a second payment on a paid invoice: a note, no credit', [str_contains((string) $deliver(Fixture::event('payment.confirmed', $payment($i1, ['id' => 'pay_unit_second'])))[1], 'already been paid'), $state($i1)[2]], [true, 0.0]);

    $i2 = $invoice('40.00');
    check('underpaid: a note, invoice unpaid', [str_contains((string) $deliver(Fixture::event('payment.underpaid', $payment($i2, ['amount' => '40.00', 'paid_units' => '36000000'])))[1], 'less than the full amount arrived'), $state($i2)], [true, ['unpaid', [], 0.0]]);
    check('expired after a part arrived: a note, invoice unpaid', [str_contains((string) $deliver(Fixture::event('payment.expired', $payment($i2, ['amount' => '40.00', 'paid_units' => '36000000'])))[1], 'only part of the amount'), $state($i2)[0]], [true, 'unpaid']);
    check('a later confirmation still pays', [$deliver(Fixture::event('payment.confirmed', $payment($i2, ['amount' => '40.00', 'paid_late' => true])))[0], $state($i2)], [200, ['paid', ['pay_unit_' . $i2 . ' 40.00'], 0.0]]);

    $i3 = $invoice();
    check('expired with nothing received: ignored', str_contains((string) $deliver(Fixture::event('payment.expired', $payment($i3)))[1], 'expired_unpaid'), true);
    check('failed with nothing received: ignored', str_contains((string) $deliver(Fixture::event('payment.failed', $payment($i3)))[1], 'failed_unpaid'), true);
    check('expired and failed leave the invoice unpaid', $state($i3), ['unpaid', [], 0.0]);
    check('overpaid pays, with the note', [str_contains((string) $deliver(Fixture::event('payment.overpaid', $payment($i3)))[1], 'sent more than the price'), $state($i3)[0]], [true, 'paid']);

    $i4 = $invoice();
    foreach ([
        'other_site' => Fixture::event('payment.confirmed', $payment($i4, ['metadata' => ['site' => 'other.example.test']])),
        'mode_mismatch' => Fixture::event('payment.confirmed', $payment($i4, ['mode' => 'live']), null, 'live'),
        'client_mismatch' => Fixture::event('payment.confirmed', $payment($i4, ['metadata' => ['client_id' => '8']])),
        'unknown_invoice' => Fixture::event('payment.confirmed', $payment(99999)),
    ] as $reason => $event) {
        check("{$reason}: acknowledged and ignored", str_contains((string) $deliver($event)[1], $reason), true);
    }
    check('another currency: a note', str_contains((string) $deliver(Fixture::event('payment.confirmed', $payment($i4, ['currency' => 'EUR'])))[1], "not the invoice's currency"), true);
    check('held: a note', str_contains((string) $deliver(Fixture::event('payment.held', $payment($i4)))[1], 'sanctions list'), true);
    check('none of them changed the invoice or the balance', $state($i4), ['unpaid', [], 0.0]);

    // A delivery that fails after crediting the client: 500, and the retry does not credit twice.
    $i5 = $invoice('30.00');
    $confirmed5 = Fixture::event('payment.confirmed', $payment($i5, ['amount' => '30.00']));
    Store::setSetting('fail_after_add_funds', true);
    check('fails after crediting: 500 (Cripay retries)', $deliver($confirmed5)[0], 500);
    check('the retry pays the invoice from the credit already given', [$deliver($confirmed5)[0], $state($i5)], [200, ['paid', ['pay_unit_' . $i5 . ' 30.00'], 0.0]]);
    check('one credit for the payment', (int) Store::row("SELECT COUNT(*) AS n FROM client_balance WHERE description = ?", ['Cripay payment pay_unit_' . $i5])['n'], 1);

    // Freshness counts from when FOSSBilling received the delivery.
    $i6 = $invoice();
    check('signed ten minutes ago and received then: accepted when processed now', [$deliver(Fixture::event('payment.confirmed', $payment($i6)), time() - 600, Fixture::SECRET, date('Y-m-d H:i:s', time() - 600))[0], $state($i6)[0]], [200, 'paid']);
    check('no credentials for the current mode: 503', (function () use ($confirmed1) {
        $off = new Payment_Adapter_Cripay(['test_mode' => 0, 'test_api_key' => 'cpr_test_' . str_repeat('a1', 24), 'test_webhook_secret' => Fixture::SECRET]);
        $off->setDi(harness_di());
        $id = Store::insert('transaction', ['gateway_id' => 1, 'status' => 'received', 'ipn' => '{}', 'created_at' => date('Y-m-d H:i:s')]);
        try {
            $off->processTransaction(null, $id, ['http_raw_post_data' => json_encode($confirmed1), 'server' => []], 1);
        } catch (Payment_Exception $e) {
            return $e->getCode();
        }

        return 200;
    })(), 503);
}

Checks::finish();
