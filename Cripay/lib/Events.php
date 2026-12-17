<?php

/**
 * What a verified Cripay payment event does to a billing panel's invoice.
 *
 * Generated from plugins/billing-core/src (copied into each gateway by scripts/sync.php).
 *
 * @license MIT
 */

namespace Cripay\FOSSBilling\Core;

/**
 * decide() is a pure function of the event and the panel's state, so it is tested without any panel. Each gateway
 * carries the decision out with its panel's own API:
 *
 *  - pay:     record a payment of the payment's amount, in the invoice's currency, with the Cripay payment id as the
 *             transaction id. The panel marks the invoice paid when that covers it.
 *  - pending: record (or keep) a payment in progress that does not count toward the invoice, with a note.
 *  - fail:    mark that payment in progress failed, with a note. The invoice stays unpaid.
 *  - note:    change no money; tell the admin (log, transaction note).
 *  - ignore:  nothing to do (answered 200 so Cripay does not retry).
 *
 * Rules:
 *  - Only payments this panel opened count: the payment's metadata names this panel, this site and the invoice, and
 *    the client the invoice belongs to. A payment of another installation on the same Cripay account is ignored.
 *  - Only events of the key's mode count: with a live key a test payment never pays an invoice.
 *  - payment.confirmed and payment.overpaid pay the invoice once: never when this payment is already recorded as
 *    paid, and never for a currency other than the invoice's. A confirmation that arrives after an underpaid,
 *    expired or failed event (a late transfer) still pays it.
 *  - payment.underpaid and payment.processing leave the invoice unpaid with a note: the payment can still complete.
 *  - payment.expired and payment.failed leave the invoice unpaid; a payment in progress is marked failed.
 *  - payment.held (money from an address on a sanctions list) changes no money and warns the admin.
 *  - An event already handled (same event id) does nothing.
 */
final class Events
{
    /**
     * The fields a gateway needs to find the panel's records for an event.
     *
     * @param array $event Decoded event.
     * @return array `type`, `event_id`, `mode`, `payment` (array|null), `payment_id`, `panel`, `site`, `invoice_id`,
     *               `client_id`, `invoices` (strings, "" when absent).
     */
    public static function references(array $event): array
    {
        $payment = $event['data']['payment_intent'] ?? null;
        $payment = is_array($payment) ? $payment : null;
        $meta = $payment && is_array($payment['metadata'] ?? null) ? $payment['metadata'] : [];
        $text = static function ($value): string {
            return is_scalar($value) ? (string) $value : '';
        };

        return [
            'type' => $text($event['type'] ?? ''),
            'event_id' => $text($event['id'] ?? ''),
            'mode' => $text($event['mode'] ?? ($payment['mode'] ?? '')),
            'payment' => $payment,
            'payment_id' => $payment ? $text($payment['id'] ?? '') : '',
            'panel' => $text($meta['panel'] ?? ''),
            'site' => $text($meta['site'] ?? ''),
            'invoice_id' => $text($meta['invoice_id'] ?? ''),
            'client_id' => $text($meta['client_id'] ?? ''),
            'invoices' => $text($meta['invoices'] ?? ''),
        ];
    }

    /**
     * Decides what an event does.
     *
     * @param array $event Decoded, verified event: `id`, `type`, `mode`, `data.payment_intent`.
     * @param array $ctx   The panel's state:
     *                     - `panel`, `site`: this installation (what start() wrote in the metadata);
     *                     - `mode`: mode of the gateway's key;
     *                     - `invoice`: null when not found, else `client_id`, `currency` and `paid` (bool: nothing
     *                       left to pay, by any method);
     *                     - `record`: this payment's record in the panel: "" (none), "pending", "paid" or "failed";
     *                     - `seen`: true when this event id was handled before.
     * @return array `['action' => pay|pending|fail|note|ignore, 'reason' => string]`.
     */
    public static function decide(array $event, array $ctx): array
    {
        $ref = self::references($event);
        $type = $ref['type'];
        $payment = $ref['payment'];
        if (strpos($type, 'payment.') !== 0 || !$payment || $ref['payment_id'] === '') {
            return self::result('ignore', 'not_a_payment_event');
        }
        if ($ref['panel'] !== (string) ($ctx['panel'] ?? '') || $ref['site'] !== (string) ($ctx['site'] ?? '')) {
            return self::result('ignore', 'other_site');
        }
        if ($ref['mode'] === '' || $ref['mode'] !== (string) ($ctx['mode'] ?? '')) {
            return self::result('ignore', 'mode_mismatch');
        }
        $invoice = $ctx['invoice'] ?? null;
        if (!is_array($invoice)) {
            return self::result('ignore', 'unknown_invoice');
        }
        if ($ref['client_id'] === '' || $ref['client_id'] !== (string) ($invoice['client_id'] ?? '')) {
            return self::result('ignore', 'client_mismatch');
        }
        if (!empty($ctx['seen'])) {
            return self::result('ignore', 'duplicate_event');
        }

        $record = (string) ($ctx['record'] ?? '');
        $invoicePaid = !empty($invoice['paid']);
        switch ($type) {
            case 'payment.confirmed':
            case 'payment.overpaid':
                if ($record === 'paid') {
                    return self::result('ignore', 'already_paid');
                }
                if (strtoupper((string) ($payment['currency'] ?? '')) !== strtoupper((string) ($invoice['currency'] ?? ''))) {
                    return self::result('note', 'currency_mismatch');
                }
                if (Money::compare($payment['amount'] ?? null, '0') !== 1) {
                    return self::result('note', 'invalid_amount');
                }
                if ($invoicePaid) {
                    return self::result('note', 'second_payment');
                }

                return self::result('pay', $type === 'payment.overpaid' ? 'overpaid' : 'confirmed');

            case 'payment.processing':
            case 'payment.underpaid':
                if ($record === 'paid' || $invoicePaid) {
                    return self::result('ignore', 'already_paid');
                }

                return self::result('pending', $type === 'payment.underpaid' ? 'underpaid' : 'processing');

            case 'payment.expired':
            case 'payment.failed':
                if ($record === 'paid') {
                    return self::result('ignore', 'already_paid');
                }
                if (Money::unitsPositive($payment['paid_units'] ?? null)) {
                    return self::result('fail', 'ended_partly_paid');
                }
                if ($record === 'pending') {
                    return self::result('fail', $type === 'payment.expired' ? 'expired' : 'failed');
                }

                // Nothing arrived and nothing was recorded: the invoice stays as it is.
                return self::result('ignore', $type === 'payment.expired' ? 'expired_unpaid' : 'failed_unpaid');

            case 'payment.held':
                return self::result('note', $record === 'paid' || $invoicePaid ? 'held_after_paid' : 'held');
        }

        return self::result('ignore', 'unhandled_type');
    }

    /**
     * A decision.
     *
     * @param string $action pay|pending|fail|note|ignore.
     * @param string $reason Why.
     */
    private static function result(string $action, string $reason): array
    {
        return ['action' => $action, 'reason' => $reason];
    }
}
