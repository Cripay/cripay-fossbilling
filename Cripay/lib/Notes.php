<?php

/**
 * The admin-facing note for each decision.
 *
 * Generated from plugins/billing-core/src (copied into each gateway by scripts/sync.php).
 *
 * @license MIT
 */

namespace Cripay\FOSSBilling\Core;

final class Notes
{
    /**
     * The note for a decision of Events::decide().
     *
     * @param string $reason  Reason returned by decide().
     * @param array  $payment The event's payment.
     */
    public static function text(string $reason, array $payment): string
    {
        $id = (string) ($payment['id'] ?? '');
        $amount = trim((string) ($payment['amount'] ?? '') . ' ' . (string) ($payment['currency'] ?? ''));
        $where = '';
        if (!empty($payment['asset']) && !empty($payment['chain'])) {
            $where = sprintf('%s on %s', (string) $payment['asset'], (string) $payment['chain']);
        }
        $tx = !empty($payment['tx_hash']) ? (string) $payment['tx_hash'] : '';

        switch ($reason) {
            case 'confirmed':
            case 'overpaid':
                $note = sprintf('Cripay payment %s confirmed for %s.', $id, $amount);
                if ($where !== '') {
                    $note .= sprintf(' Paid in %s.', $where);
                }
                if ($tx !== '') {
                    $note .= sprintf(' Transaction: %s.', $tx);
                }
                if ($reason === 'overpaid') {
                    $note .= ' The customer sent more than the price and all of it reached your wallet; refund the difference from your wallet if you want to.';
                }
                if (!empty($payment['paid_late'])) {
                    $note .= ' The transfer arrived after the payment window had closed.';
                }
                if (!empty($payment['simulated'])) {
                    $note .= ' Test mode: completed by the simulator, no real money moved.';
                }

                return $note;
            case 'processing':
                return $where !== ''
                    ? sprintf('Cripay payment %s: the transfer in %s is on the network and waiting for confirmations. The invoice stays unpaid until it is confirmed.', $id, $where)
                    : sprintf('Cripay payment %s: the transfer is on the network and waiting for confirmations. The invoice stays unpaid until it is confirmed.', $id);
            case 'underpaid':
                return sprintf('Cripay payment %s: less than the full amount arrived. The invoice stays unpaid; the checkout shows the customer what is missing, and the invoice is paid when the rest arrives.', $id);
            case 'expired':
                return sprintf('Cripay payment %s expired with nothing received. The invoice stays unpaid; a transfer that still arrives within an hour, or within 24 hours on Bitcoin, pays it.', $id);
            case 'failed':
                return sprintf('Cripay payment %s failed: the transaction did not go through. The invoice stays unpaid; the customer can pay again.', $id);
            case 'ended_partly_paid':
                return sprintf('Cripay payment %s ended with only part of the amount received; that part is in your wallet. The invoice stays unpaid: contact the customer to collect the rest or refund it.', $id);
            case 'second_payment':
                return sprintf('Cripay payment %s was confirmed for %s, but the invoice had already been paid. Nothing was recorded: the money is in your wallet, so refund the customer from it or add the amount as credit.', $id, $amount);
            case 'currency_mismatch':
                return sprintf('Cripay payment %s was confirmed for %s, which is not the invoice\'s currency. Nothing was recorded; check the payment in your Cripay console.', $id, $amount);
            case 'invalid_amount':
                return sprintf('Cripay payment %s was confirmed without a valid amount. Nothing was recorded; check the payment in your Cripay console.', $id);
            case 'held':
            case 'held_after_paid':
                return sprintf('Cripay payment %s is on hold: the money came from an address on a sanctions list. Do not deliver the service or use the funds; contact Cripay support, which reviews the payment.', $id);
        }

        return sprintf('Cripay payment %s: %s.', $id, $reason);
    }
}
