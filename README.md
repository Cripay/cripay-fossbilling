# Cripay for FOSSBilling

A crypto payment gateway for the [FOSSBilling](https://fossbilling.org) billing panel: clients pay invoices with USDT, USDC or Bitcoin on Cripay's hosted checkout, and the invoice is paid only from Cripay's signed webhook, the way FOSSBilling's own gateways pay invoices. Free, MIT licence, packaged for FOSSBilling's extension directory. Merchant docs: [docs.cripay.app/docs/plugins/fossbilling](https://docs.cripay.app/docs/plugins/fossbilling) (source `apps/docs/content/docs/plugins/fossbilling.mdx`); directory steps: [SUBMISSION.md](SUBMISSION.md).

## Install (merchant)

1. Get a test key in the Cripay console: **Developers → Keys → New test key**, mode **Test**.
2. Extract `cripay-fossbilling.zip` into `library/Payment/Adapter/Cripay/`.
3. **System → Payment gateways → New payment gateway → Cripay**: install it; the number at the end of its page's address is the gateway id.
4. In Cripay: open **Developers → Webhooks** and add the address `https://your-site/ipn.php?gateway_id=N` with the payment events.
5. Paste the test key and the endpoint's `whsec_…` secret, turn on **Test mode** and **Enabled**, allow one-time payments. Pay an invoice as a test client and use the checkout's simulator. For real payments: the wallet where you receive in Cripay, the live key and secret, Test mode off.

## Screenshots

| Gateway settings | Invoice with Cripay | Transactions with notes |
| --- | --- | --- |
| ![Settings](assets/screenshot-1-settings.png) | ![Invoice](assets/screenshot-2-invoice.png) | ![Transactions](assets/screenshot-3-transactions.png) |

Taken by `tests/e2e.mjs` in FOSSBilling 0.8.9 against a Cripay API in test mode.

## Layout

| Path | What |
| --- | --- |
| `Cripay/Cripay.php` | `Payment_Adapter_Cripay`: settings form (secret fields, test and live credentials picked by FOSSBilling's Test mode switch), `getHtml()` (opens or reuses the invoice's payment and redirects), `processTransaction()` (the webhook). |
| `Cripay/lib/` | The shared core, generated from `plugins/billing-core/src` in the `Cripay\FOSSBilling\Core` namespace. Do not edit here. |
| `Cripay/manifest.json`, `Cripay/icon.svg` | What FOSSBilling's extension directory validates (root of the zip). |
| `Cripay/cripay.png` | The logo FOSSBilling shows on invoices. |
| `scripts/build-zip.sh` | `dist/cripay-fossbilling.zip`, copied to `apps/web/public/downloads/`. |
| `tests/run.php` | Unit tests without FOSSBilling or an API: settings form, key selection, manifest rules, the webhook's signature checks and what each event does to an invoice (on the harness's stand-ins). |
| `tests/harness/` | A fake FOSSBilling for the end-to-end test: `ipn.php` and the services the adapter calls, on SQLite, with FOSSBilling's table names. Test code, not in the zip. |
| `tests/e2e.mjs` | End to end in Docker with FOSSBilling's official image. |

How the webhook maps to FOSSBilling: every delivery to `ipn.php` is a transaction; a confirmed (or overpaid) payment credits the client's balance with the payment's amount and pays the invoice with it (`payInvoiceWithCredits`, or `markAsPaid` for a deposit invoice), and the transaction becomes a *payment* with the Cripay payment id. Other events only leave a note. Deliveries of one payment are applied under a MySQL named lock; a payment already recorded as paid, or an event id already handled, changes nothing, and a delivery that failed after crediting the client never credits it again. Under PHP-FPM, FOSSBilling answers 200 before processing a JSON webhook, so a failed delivery is not retried by Cripay: it shows as an error in Invoices → Transactions and **Process** runs it again (the five minutes are counted from when FOSSBilling received it).

## Commands

```bash
php plugins/fossbilling/tests/run.php                 # unit tests (pnpm --filter @cripay/fossbilling-gateway test)
php plugins/billing-core/tests/run.php                # the shared core
./plugins/fossbilling/scripts/build-zip.sh            # rebuild the zip (apps/web/lib/integrations/plugin-zip.test.ts checks it)
pnpm --filter @cripay/fossbilling-gateway e2e         # end to end on the harness against a private API, no Docker
CRIPAY_API_KEY=cpr_test_… CRIPAY_API_URL=http://127.0.0.1:3041 node plugins/fossbilling/tests/e2e.mjs   # in Docker
```

`e2e` starts a private Cripay API in test mode on a throwaway Postgres (`plugins/billing-core/tests/with-local-api.mjs`, no Docker; build the workspace packages first with `pnpm -r --filter "./packages/*" build`) and runs `plugins/billing-core/tests/harness-e2e.mjs fossbilling`: the adapter as shipped, real payments, the simulator and the signed webhooks it delivers. The Docker e2e needs Docker, a Cripay API in test mode that can reach `127.0.0.1:8092`, and the Playwright Chromium of `apps/web`. The test client's address carries the test-account marker; the container has no mail transport, so FOSSBilling sends nothing. It removes its containers and its webhook endpoint at the end (`KEEP=1` leaves them).
