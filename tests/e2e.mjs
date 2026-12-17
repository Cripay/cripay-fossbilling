#!/usr/bin/env node
/**
 * End-to-end test of Cripay for FOSSBilling in a throwaway FOSSBilling (the official image, Docker) against a Cripay
 * API in test mode.
 *
 *   ./plugins/fossbilling/scripts/build-zip.sh
 *   CRIPAY_API_KEY=cpr_test_… CRIPAY_API_URL=http://127.0.0.1:3041 node plugins/fossbilling/tests/e2e.mjs
 *
 * It installs FOSSBilling with its web installer, extracts the zip where the extension directory puts payment
 * gateways (library/Payment/Adapter/Cripay), enables the gateway in test mode, and checks with real signed webhooks
 * from the API's test-mode simulator:
 *  - the payment page opens a payment with the invoice's amount and currency, metadata (panel, invoice, client) and
 *    return URLs, and opening it again reuses it; the Test mode switch and the key must agree;
 *  - unsigned, forged, stale and future-dated webhooks are refused (400) and change nothing; a signed event of
 *    another site or of the other mode is ignored;
 *  - payment.confirmed pays the invoice once (client credited, credit spent on the invoice), even when delivered again;
 *  - payment.underpaid leaves the invoice unpaid with a note, and the later confirmation pays it;
 *  - payment.expired leaves it unpaid and opening the payment page again opens a new payment; payment.overpaid pays it;
 *  - a client lands on Cripay's checkout from the invoice; the admin's gateway page and transactions show the notes.
 * Screenshots go to SHOTS_DIR (default plugins/fossbilling/dist/screenshots).
 *
 * Env: CRIPAY_API_URL (default http://127.0.0.1:3011; the container reaches it through host.docker.internal),
 * CRIPAY_API_KEY (cpr_test_…), FOSSBILLING_IMAGE (default fossbilling/fossbilling:0.8.9), FB_PORT (default 8092),
 * KEEP=1 to leave the containers running. Needs Docker and the Playwright Chromium of apps/web.
 */
import { execFileSync } from "node:child_process";
import { createHmac } from "node:crypto";
import { mkdirSync, writeFileSync } from "node:fs";
import os from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, "../../..");
const API = (process.env.CRIPAY_API_URL ?? "http://127.0.0.1:3011").replace(/\/$/, "");
const KEY = process.env.CRIPAY_API_KEY;
if (!KEY?.startsWith("cpr_test_")) throw new Error("set CRIPAY_API_KEY to a cpr_test_ key");
const IMAGE = process.env.FOSSBILLING_IMAGE ?? "fossbilling/fossbilling:0.8.9";
const PORT = Number(process.env.FB_PORT ?? 8092);
const SITE = `http://127.0.0.1:${PORT}`;
const ZIP = path.join(root, "plugins/fossbilling/dist/cripay-fossbilling.zip");
const SHOTS = path.resolve(process.env.SHOTS_DIR ?? path.join(root, "plugins/fossbilling/dist/screenshots"));
const NET = "cripay-fb-e2e";
const DB = "cripay-fb-e2e-db";
const APP = "cripay-fb-e2e-app";
const EVENTS = ["payment.confirmed", "payment.overpaid", "payment.underpaid", "payment.processing", "payment.expired", "payment.failed", "payment.held"];
// FOSSBilling checks e-mail domains in DNS; the address carries the test-account marker. The container has no mail
// transport, so nothing is ever sent to it.
const CLIENT_EMAIL = "cripay-test-fossbilling-e2e@cripay.app";
const dockerApi = API.replace(/\/\/(127\.0\.0\.1|localhost)/, "//host.docker.internal");
mkdirSync(SHOTS, { recursive: true });

const sh = (cmd, args) => execFileSync(cmd, args, { encoding: "utf8", stdio: ["ignore", "pipe", "pipe"], maxBuffer: 64 * 1024 * 1024 }).trim();
const docker = (...args) => sh("docker", args);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const PRELUDE = "<?php\nrequire '/var/www/html/load.php';\n$di = include '/var/www/html/di.php';\n$di['translate']();\n$api = $di['api_system'];\n";
/** Runs PHP inside FOSSBilling (booted, with the system API as $api) and returns the JSON it echoes last. */
function php(code) {
  const file = path.join(os.tmpdir(), `cripay-fb-${process.pid}.php`);
  writeFileSync(file, PRELUDE + code + "\n");
  docker("cp", file, `${APP}:/tmp/e2e.php`);
  const out = docker("exec", "-u", "www-data", APP, "php", "/tmp/e2e.php");
  const last = out.split("\n").filter(Boolean).at(-1) ?? "";
  try {
    return JSON.parse(last);
  } catch {
    throw new Error(`php: ${out.slice(-2000)}`);
  }
}
const sql = (query) => docker("exec", DB, "mariadb", "-ufossbilling", "-pfossbilling", "-N", "-B", "fossbilling", "-e", query);

async function api(method, p, body) {
  const res = await fetch(API + p, { method, headers: { authorization: `Bearer ${KEY}`, "content-type": "application/json" }, body: body && JSON.stringify(body) });
  const json = res.status === 204 ? null : await res.json();
  if (!res.ok) throw new Error(`${method} ${p} → ${res.status} ${JSON.stringify(json)}`);
  return json;
}

/** Cancels the open payments an earlier run left for this throwaway panel's address, so this run starts clean. */
async function cancelLeftovers(site) {
  for (let after = ""; ; ) {
    const page = await api("GET", `/v1/payments?limit=100${after ? `&starting_after=${after}` : ""}`);
    for (const p of page.data) {
      if (p.metadata?.site === site && !p.is_final && p.status === "pending") await api("POST", `/v1/payments/${p.id}/cancel`).catch(() => {});
    }
    if (!page.has_more || !page.data.length) return;
    after = page.data.at(-1).id;
  }
}

const results = [];
const check = (name, ok, detail = "") => {
  results.push({ name, ok: !!ok, detail });
  console.log(`${ok ? "PASS" : "FAIL"} ${name}  ${detail}`);
};

/** Removes this run's containers: always before a run, after it unless KEEP is set. */
function cleanup(atEnd = false) {
  if (atEnd && process.env.KEEP) return;
  for (const c of [APP, DB]) try { docker("rm", "-f", "-v", c); } catch {}
  try { docker("network", "rm", NET); } catch {}
}

async function waitFor(fn, ms = 60_000) {
  const end = Date.now() + ms;
  let last;
  while (Date.now() < end) {
    last = await fn();
    if (last) return last;
    await sleep(1500);
  }
  return last;
}

let gatewayId;
let clientId;
const invoiceState = (id) => php(`$i = $di['db']->load('Invoice', ${Number(id)}); $tx = $di['db']->find('Transaction', 'invoice_id = ? ORDER BY id', [${Number(id)}]); echo json_encode(['status' => $i->status, 'hash' => $i->hash, 'transactions' => array_values(array_map(fn ($t) => ['id' => $t->txn_id, 'event' => $t->txn_status, 'type' => $t->type, 'amount' => $t->amount, 'status' => $t->status, 'note' => $t->note], $tx))]);`);
const newInvoice = (price) => php(`echo json_encode($api->invoice_prepare(['client_id' => ${clientId}, 'items' => [['title' => 'VPS S, December', 'price' => ${Number(price)}, 'quantity' => 1]], 'approve' => true]));`);
/** The payment page of an invoice (what FOSSBilling renders at /invoice/banklink/:hash/:gateway). */
const payPage = (id) => php(`$inv = $di['db']->load('Invoice', ${Number(id)}); $pg = $di['db']->load('PayGateway', ${gatewayId}); $a = $di['mod_service']('Invoice', 'PayGateway')->getPaymentAdapter($pg, $inv); echo json_encode($a->getHtml($api, (int) $inv->id, false));`);
const paymentId = (html) => /\/pay\/(pay_[\w-]+)/.exec(html ?? "")?.[1];
const balance = () => Number(sql(`SELECT COALESCE(SUM(amount), 0) FROM client_balance WHERE client_id = ${clientId}`));

async function post(body, { secret, ts = Math.floor(Date.now() / 1000), url } = {}) {
  const raw = typeof body === "string" ? body : JSON.stringify(body);
  const headers = { "content-type": "application/json", "x-cryptopay-timestamp": String(ts) };
  if (secret) headers["x-cryptopay-signature"] = `v1=${createHmac("sha256", secret).update(`${ts}.${raw}`).digest("hex")}`;
  // Apache can close a kept-alive socket under Node's fetch: retry on a socket error, never on an HTTP answer.
  for (let attempt = 0; ; attempt++) {
    try {
      const res = await fetch(url, { method: "POST", headers, body: raw });
      return { status: res.status, body: await res.text() };
    } catch (err) {
      if (attempt >= 3 || !/UND_ERR_SOCKET|ECONNRESET|other side closed/.test(String(err.cause?.code ?? err.cause?.message ?? err.message))) throw err;
      await sleep(300);
    }
  }
}

let browser;
let endpointId;
try {
  cleanup();
  await cancelLeftovers(`127.0.0.1:${PORT}`);
  docker("network", "create", NET);
  docker("run", "-d", "--name", DB, "--network", NET, "-e", "MARIADB_ROOT_PASSWORD=root", "-e", "MARIADB_DATABASE=fossbilling", "-e", "MARIADB_USER=fossbilling", "-e", "MARIADB_PASSWORD=fossbilling", "mariadb:11.4");
  docker("run", "-d", "--name", APP, "--network", NET, "-p", `127.0.0.1:${PORT}:80`, "--add-host", "host.docker.internal:host-gateway", IMAGE);
  await waitFor(async () => (await fetch(`${SITE}/install/install.php`).catch(() => null))?.status === 200, 180_000);
  await waitFor(() => { try { sql("SELECT 1"); return true; } catch { return false; } }, 120_000);

  // FOSSBilling's own web installer.
  const form = new URLSearchParams({ database_hostname: DB, database_port: "3306", database_name: "fossbilling", database_username: "fossbilling", database_password: "fossbilling", admin_name: "Ana Admin", admin_email: "admin@example.com", admin_password: "Admin-password-1", currency_code: "USD", system_url: `${SITE}/` });
  const install = await fetch(`${SITE}/install/install.php?a=install`, { method: "POST", body: form });
  if (install.status !== 200) throw new Error(`install → ${install.status} ${(await install.text()).slice(0, 500)}`);
  const version = php(`echo json_encode(FOSSBilling\\Version::VERSION);`);
  console.log(`FOSSBilling ${version} (${IMAGE})`);

  // 1. Install the gateway where the extension directory puts it, from the release zip.
  docker("cp", ZIP, `${APP}:/tmp/cripay.zip`);
  docker("exec", APP, "sh", "-c", 'mkdir -p /var/www/html/library/Payment/Adapter/Cripay && cd /var/www/html/library/Payment/Adapter/Cripay && php -r \'$z = new ZipArchive; $z->open("/tmp/cripay.zip"); $z->extractTo("."); $z->close();\' && chown -R www-data:www-data .');
  const manifest = JSON.parse(docker("exec", APP, "cat", "/var/www/html/library/Payment/Adapter/Cripay/manifest.json"));
  const available = php(`echo json_encode($di['mod_service']('Invoice', 'PayGateway')->getAvailable());`);
  check("install: the zip's adapter is offered in System → Payment gateways, with a directory manifest", available.includes("Cripay") && manifest.manifest_version === 1 && manifest.type === "payment-gateway" && manifest.id === "cripay" && /^\d+\.\d+\.\d+$/.test(manifest.version) && manifest.license === "MIT", `${available.join(", ")}; ${manifest.type} ${manifest.id} ${manifest.version}`);

  // 2. Webhook endpoint in Cripay (URL with this gateway's id), then the gateway in test mode.
  gatewayId = php(`$api->invoice_gateway_install(['code' => 'Cripay']); foreach ($api->invoice_gateway_get_list(['per_page' => 100])['list'] as $g) { if ($g['code'] === 'Cripay') { echo json_encode($g['id']); } }`);
  const webhookUrl = `${SITE}/ipn.php?gateway_id=${gatewayId}`;
  // An endpoint left by an earlier run with KEEP=1 points at this same URL: remove it first.
  for (const e of (await api("GET", "/v1/webhook-endpoints")).data.filter((e) => e.url === webhookUrl)) await api("DELETE", `/v1/webhook-endpoints/${e.id}`);
  const endpoint = await api("POST", "/v1/webhook-endpoints", { url: webhookUrl, enabled_events: EVENTS, description: "FOSSBilling e2e" });
  endpointId = endpoint.id;
  const secret = endpoint.secret;
  const config = { test_api_key: KEY, test_webhook_secret: secret, api_url: dockerApi, payment_window: "60" };
  php(`$api->invoice_gateway_update(['id' => ${gatewayId}, 'title' => 'Crypto (Cripay)', 'enabled' => 1, 'test_mode' => 1, 'allow_single' => 1, 'allow_recurrent' => 0, 'config' => json_decode(base64_decode('${Buffer.from(JSON.stringify(config)).toString("base64")}'), true)]); echo json_encode(true);`);
  const shown = php(`echo json_encode($api->invoice_gateway_get(['id' => ${gatewayId}]));`);
  check("settings: the admin API hides the key and webhook secret (secret fields)", shown.config?.test_api_key == null && shown.config?.test_api_key_set === true && shown.config?.test_webhook_secret_set === true && shown.test_mode, JSON.stringify(shown.secret_fields));
  clientId = php(`echo json_encode($api->client_create(['email' => '${CLIENT_EMAIL}', 'first_name' => 'Ada', 'last_name' => 'Client', 'password' => 'Client-password-1', 'currency' => 'USD']));`);

  // 3. The payment page opens a payment that carries the invoice.
  const inv1 = newInvoice(25);
  const page1 = payPage(inv1);
  const pay1 = paymentId(page1);
  const p1 = pay1 && (await api("GET", `/v1/payments/${pay1}`));
  const hash1 = invoiceState(inv1).hash;
  check(
    "pay: opens a payment with the invoice's amount, currency, metadata and return URLs",
    p1 && p1.amount === "25.00" && p1.currency === "USD" && p1.merchant_order_id === `fossbilling-${inv1}` && p1.metadata.panel === "fossbilling" && p1.metadata.invoice_id === String(inv1) && p1.metadata.client_id === String(clientId) && p1.metadata.site === `127.0.0.1:${PORT}` && (p1.success_url ?? "").includes(hash1) && (p1.cancel_url ?? "").includes(hash1) && p1.customer_email === CLIENT_EMAIL,
    p1 ? `${p1.amount} ${p1.currency} ${JSON.stringify(p1.metadata)} ${p1.success_url}` : page1,
  );
  check("pay: the page says test mode and opening it again reuses the open payment", /Test mode/.test(page1) && paymentId(payPage(inv1)) === pay1, pay1);
  php(`$api->invoice_gateway_update(['id' => ${gatewayId}, 'test_mode' => 0]); echo json_encode(true);`);
  const liveSwitch = payPage(inv1);
  php(`$api->invoice_gateway_update(['id' => ${gatewayId}, 'test_mode' => 1]); echo json_encode(true);`);
  check("settings: with Test mode off and no live key, no payment is opened", !paymentId(liveSwitch) && /unavailable/.test(liveSwitch), liveSwitch);

  // 4. Webhook security: nothing changes before the signature passes.
  const confirmedBody = { id: "evt_e2e_forged", object: "event", type: "payment.confirmed", mode: "test", created_at: new Date().toISOString(), data: { payment_intent: { ...p1, status: "confirmed" } } };
  const bad = [
    await post(confirmedBody, { url: webhookUrl }),
    await post(confirmedBody, { secret: "whsec_wrong_secret_value", url: webhookUrl }),
    await post(confirmedBody, { secret, ts: Math.floor(Date.now() / 1000) - 600, url: webhookUrl }),
    await post(confirmedBody, { secret, ts: Math.floor(Date.now() / 1000) + 600, url: webhookUrl }),
  ];
  const afterBad = invoiceState(inv1);
  check("webhook: unsigned, forged, stale and future-dated requests are refused", bad.every((r) => r.status === 400) && afterBad.status === "unpaid" && balance() === 0, bad.map((r) => r.status).join(","));
  const otherSite = await post({ ...confirmedBody, id: "evt_e2e_other_site", data: { payment_intent: { ...p1, status: "confirmed", metadata: { ...p1.metadata, site: "other.example.com" } } } }, { secret, url: webhookUrl });
  const liveMode = await post({ ...confirmedBody, id: "evt_e2e_live", mode: "live", data: { payment_intent: { ...p1, status: "confirmed", mode: "live" } } }, { secret, url: webhookUrl });
  const ignoredNotes = sql(`SELECT note FROM transaction WHERE gateway_id = ${gatewayId} AND status = 'processed' ORDER BY id`);
  check("webhook: a signed event of another site or of live mode is acknowledged and ignored", otherSite.status === 200 && liveMode.status === 200 && /other_site/.test(ignoredNotes) && /mode_mismatch/.test(ignoredNotes) && invoiceState(inv1).status === "unpaid" && balance() === 0, ignoredNotes.replace(/\n/g, " | "));

  // 5. Confirmed → paid once.
  await api("POST", `/v1/test/payments/${pay1}/simulate`, { outcome: "success" });
  const paid1 = await waitFor(() => (invoiceState(inv1).status === "paid" ? invoiceState(inv1) : null));
  const payments1 = paid1?.transactions.filter((t) => t.type === "payment") ?? [];
  check("webhook: payment.confirmed pays the invoice (client credited, credit spent), the payment id as the transaction", paid1 && payments1.length === 1 && payments1[0].id === pay1 && payments1[0].amount === "25.00" && /confirmed for 25.00 USD/.test(payments1[0].note) && balance() === 0 && sql(`SELECT COUNT(*) FROM client_balance WHERE client_id = ${clientId}`) === "2", JSON.stringify(payments1));
  const deliveries = await api("GET", "/v1/webhook-deliveries?limit=50");
  const delivered = deliveries.data.find((d) => d.event_type === "payment.confirmed" && (d.request_body ?? "").includes(pay1) && d.status === "delivered");
  if (delivered) await api("POST", `/v1/webhook-deliveries/${delivered.id}/retry`);
  await sleep(8000);
  const replay = delivered ? await post(delivered.request_body, { secret, url: webhookUrl }) : { status: 0 };
  const after1 = invoiceState(inv1);
  check("webhook: the same event delivered again changes nothing", !!delivered && replay.status === 200 && after1.status === "paid" && after1.transactions.filter((t) => t.type === "payment").length === 1 && sql(`SELECT COUNT(*) FROM client_balance WHERE client_id = ${clientId}`) === "2" && after1.transactions.some((t) => /duplicate_event/.test(t.note ?? "")), `delivery ${delivered?.id}, replay ${replay.status}`);

  // 6. Underpaid → unpaid with a note; the later confirmation pays it.
  const inv2 = newInvoice(40);
  const pay2 = paymentId(payPage(inv2));
  await api("POST", `/v1/test/payments/${pay2}/simulate`, { outcome: "underpaid" });
  const under = await waitFor(() => { const s = invoiceState(inv2); return s.transactions.some((t) => t.event === "payment.underpaid") ? s : null; });
  check("webhook: payment.underpaid leaves the invoice unpaid with a note", under && under.status === "unpaid" && under.transactions.some((t) => /less than the full amount arrived/.test(t.note ?? "")) && balance() === 0, JSON.stringify(under?.transactions.map((t) => t.note)));
  check("pay: the short payment is reused so the rest goes to it", paymentId(payPage(inv2)) === pay2, pay2);
  await api("POST", `/v1/test/payments/${pay2}/simulate`, { outcome: "success" });
  const paid2 = await waitFor(() => (invoiceState(inv2).status === "paid" ? invoiceState(inv2) : null));
  check("webhook: a later confirmation still pays the invoice", paid2 && paid2.transactions.filter((t) => t.type === "payment").length === 1 && balance() === 0, JSON.stringify(paid2?.transactions.map((t) => t.event)));

  // 7. Expired → unpaid; the payment page then opens a new payment.
  const inv3 = newInvoice(25);
  const pay3 = paymentId(payPage(inv3));
  await api("POST", `/v1/test/payments/${pay3}/simulate`, { outcome: "expired" });
  await waitFor(() => invoiceState(inv3).transactions.some((t) => t.event === "payment.expired"));
  const expired = invoiceState(inv3);
  check("webhook: payment.expired leaves the invoice unpaid", expired.status === "unpaid" && !expired.transactions.some((t) => t.type === "payment"), JSON.stringify(expired.transactions.map((t) => t.note)));
  const again3 = paymentId(payPage(inv3));
  check("pay: after the expiry a new payment (attempt 2) is opened", again3 && again3 !== pay3, `${pay3} → ${again3}`);

  // 8. Overpaid → paid.
  const inv4 = newInvoice(25);
  const pay4 = paymentId(payPage(inv4));
  await api("POST", `/v1/test/payments/${pay4}/simulate`, { outcome: "overpaid" });
  const paid4 = await waitFor(() => (invoiceState(inv4).status === "paid" ? invoiceState(inv4) : null));
  check("webhook: payment.overpaid pays the invoice", paid4 && paid4.transactions.some((t) => t.type === "payment" && t.id === pay4 && /sent more than the price/.test(t.note)), JSON.stringify(paid4?.transactions.map((t) => t.note)));

  // 9. In the browser: the admin's gateway page, a client paying from the invoice, the admin's transactions.
  const playwright = await import(path.join(root, "apps/web/node_modules/@playwright/test/index.js"));
  const chromium = playwright.chromium ?? playwright.default.chromium;
  browser = await chromium.launch();
  const admin = await browser.newPage({ viewport: { width: 1280, height: 1000 } });
  await admin.goto(`${SITE}/admin`);
  await admin.fill("input[name=email]", "admin@example.com");
  await admin.fill("input[name=password]", "Admin-password-1");
  await Promise.all([admin.waitForURL((u) => !/login/.test(u.toString()), { timeout: 60_000 }).catch(() => {}), admin.keyboard.press("Enter")]);
  await admin.goto(`${SITE}/admin/invoice/gateway/${gatewayId}`);
  await admin.waitForLoadState("networkidle").catch(() => {});
  const adminText = await admin.locator("body").innerText();
  check("admin: the gateway page explains the webhook URL and test mode", /ipn\.php\?gateway_id=N/.test(adminText) && /Test mode/.test(adminText) && /Test API key/.test(adminText), "");
  await admin.screenshot({ path: path.join(SHOTS, "fossbilling-settings.png"), fullPage: true });

  const client = await browser.newPage({ viewport: { width: 1280, height: 900 } });
  await client.goto(`${SITE}/login`);
  await client.fill("input[name=email]", CLIENT_EMAIL);
  await client.fill("input[name=password]", "Client-password-1");
  await Promise.all([client.waitForURL((u) => !/login/.test(u.toString()), { timeout: 60_000 }).catch(() => {}), client.keyboard.press("Enter")]);
  const inv5 = newInvoice(25);
  const hash5 = invoiceState(inv5).hash;
  await client.goto(`${SITE}/invoice/${hash5}`);
  await client.waitForLoadState("networkidle").catch(() => {});
  await client.screenshot({ path: path.join(SHOTS, "fossbilling-invoice.png") });
  // The invoice lists each gateway as a logo; choosing Cripay asks to confirm, and the confirmation opens its page.
  const logo = client.locator(`label[for="${gatewayId}"]`);
  const listed = (await logo.getAttribute("data-bs-title").catch(() => null)) === "Crypto (Cripay)";
  await logo.click().catch(() => {});
  await client.locator("#single:visible, #pay-nondescript:visible").first().click({ timeout: 15_000 }).catch(() => {});
  const landed = await client.waitForURL(/\/pay\/pay_/, { timeout: 60_000, waitUntil: "commit" }).then(() => true).catch(() => false);
  check("client: the invoice lists Cripay and its payment page lands on Cripay's checkout", listed && landed, client.url());
  const pay5 = paymentId(client.url());
  if (pay5) {
    await api("POST", `/v1/test/payments/${pay5}/simulate`, { outcome: "success" });
    await waitFor(() => invoiceState(inv5).status === "paid");
    await client.goto(`${SITE}/invoice/${hash5}`);
    await client.waitForLoadState("networkidle").catch(() => {});
    await client.screenshot({ path: path.join(SHOTS, "fossbilling-invoice-paid.png") });
    check("client: the invoice shows as paid after the webhook", invoiceState(inv5).status === "paid" && /paid/i.test(await client.locator("body").innerText()), "");
  }
  await admin.goto(`${SITE}/admin/invoice/transactions`);
  await admin.waitForLoadState("networkidle").catch(() => {});
  await admin.screenshot({ path: path.join(SHOTS, "fossbilling-transactions.png"), fullPage: true });

  writeFileSync(path.join(SHOTS, "..", "e2e-results.json"), JSON.stringify({ fossbilling: version, image: IMAGE, results }, null, 2));
} catch (err) {
  console.error(err);
  check("run", false, String(err.message ?? err).slice(0, 800));
} finally {
  await browser?.close().catch(() => {});
  if (!process.env.KEEP && endpointId) await api("DELETE", `/v1/webhook-endpoints/${endpointId}`).catch(() => {});
  cleanup(true);
}
const failed = results.filter((r) => !r.ok);
console.log(`\n${results.length - failed.length}/${results.length} passed`);
process.exit(failed.length ? 1 : 0);
