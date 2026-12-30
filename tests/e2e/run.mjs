// End-to-end tests against a real FOSSBilling and a real Turmite server in demo mode.
//
//   node run.mjs [regular expression for the names]
//
// Start both first: turmite-testbed up, shop.sh up, build.sh, shop.sh deploy. The first test makes the gateway, so it must run one time
// before the others. Use the same TESTBED_NAME, TESTBED_PORT, SHOP_NAME and SHOP_PORT for each command.
// Screenshots go to SCREENSHOTS (default: no screenshots).
import { execFileSync } from 'node:child_process';
import { createHmac } from 'node:crypto';
import { mkdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

const filter = new RegExp(process.argv[2] ?? '');
const here = dirname(fileURLToPath(import.meta.url));
const name = process.env.SHOP_NAME ?? 'tm-fossbilling';
const port = Number(process.env.SHOP_PORT ?? 18520);
const shop = `http://localhost:${port}`;
const shots = process.env.SCREENSHOTS;
if (shots) mkdirSync(shots, { recursive: true });

const run = (file, ...args) => execFileSync(file, args, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'] }).trim();
const testbed = (...args) => run(join(here, 'turmite-testbed'), ...args);
const shopctl = (...args) => run(join(here, 'shop.sh'), ...args);
const sql = (query) => run('docker', 'exec', `${name}-db`, 'mariadb', '-h127.0.0.1', `-P${port + 1}`, '-uroot', '-pshop', '-N', 'fossbilling', '-e', query);
/** Makes each change of an invoice to paid fail, or lets it work again. */
const breakPayments = (broken) => {
  sql('drop trigger if exists fail_paid');
  if (broken) {
    run('docker', 'exec', `${name}-db`, 'mariadb', '-h127.0.0.1', `-P${port + 1}`, '-uroot', '-pshop', '--delimiter=//', 'fossbilling', '-e',
      "create trigger fail_paid before update on invoice for each row begin if new.status = 'paid' then signal sqlstate '45000'; end if; end//");
  }
};
const env = Object.fromEntries(testbed('env').split('\n').map((line) => line.split(/=(.*)/s).slice(0, 2)));

const sleep = (ms) => new Promise((done) => setTimeout(done, ms));
const assert = (ok, message) => {
  if (!ok) throw new Error(message);
};
const equal = (got, want, what) => assert(String(got) === String(want), `${what}: want ${want}, got ${got}`);
async function until(read, want, what) {
  let got;
  for (let i = 0; i < 60; i++) {
    got = await read();
    if (String(got) === String(want)) return;
    await sleep(500);
  }
  equal(got, want, what);
}

const browser = await chromium.launch();
let page;
async function open(width) {
  const context = await browser.newContext({ viewport: { width, height: 1000 }, locale: 'en-US' });
  await context.route((url) => url.hostname !== 'localhost', (route) => route.abort());
  page = await context.newPage();
  page.setDefaultTimeout(60000);
}
const shot = (file) => shots && page.screenshot({ path: join(shots, `${file}.png`), fullPage: true });

async function signIn(path, email, width) {
  await open(width);
  await page.goto(`${shop}${path}`);
  await page.fill('input[name=email]', email);
  await page.fill('input[name=password]', 'Turmite-testbed-only-1');
  await page.click('button[type=submit]');
  await page.waitForURL((url) => !url.pathname.includes('login'));
}
const signInAdmin = () => signIn('/admin/staff/login', 'admin@example.com', 1440);
const signInClient = () => signIn('/login', 'ada@turmite.com', 1280);

const status = (id) => sql(`select status from invoice where id=${id}`);
const hash = (id) => sql(`select hash from invoice where id=${id}`);
const transactions = (id) => sql(`select group_concat(txn_id,':',txn_status,':',status,':',amount,':',type order by id) from transaction where invoice_id=${id}`);
const credits = (id) => sql(`select group_concat(b.amount order by b.id) from client_balance b join transaction t on b.rel_id=t.id and b.type='transaction' where t.invoice_id=${id}`);
const balance = () => Number(sql('select coalesce(sum(amount),0) from client_balance'));
const invoiceNotes = (id) => sql(`select coalesce(notes,'') from invoice where id=${id}`);
const turmiteInvoices = (id) => sql(`select group_concat(meta_key order by id) from extension_meta where extension='turmite' and rel_id=${id}`);
const service = (id) => sql(`select o.status from client_order o join invoice_item i on i.rel_id=o.id and i.type='order' where i.invoice_id=${id}`);
const gateway = () => sql("select id from pay_gateway where gateway='Turmite'");

/** Orders a product with the order form of FOSSBilling. The form goes to the payment page by itself. */
async function checkout(product = 'vps-s') {
  await signInClient();
  await page.goto(`${shop}/order/${product}`);
  await page.waitForLoadState('networkidle');
  await page.getByRole('button', { name: 'Next' }).click();
  await page.locator('#checkoutButton').waitFor();
  await page.waitForLoadState('networkidle');
  await page.locator(`label[for="order-gateway-${gateway()}"]`).click();
  await sleep(400);
  await shot('checkout');
  await page.locator('#checkoutButton').click();
}
/** Orders a product and goes to the Turmite invoice. */
async function order(product) {
  await checkout(product);
  await page.waitForURL(`${env.TURMITE_URL}/i/**`);
  const id = sql('select max(id) from invoice');
  equal(status(id), 'unpaid', 'status of the new invoice');
  return { id, total: product === 'vps-l' ? 24 : 6.5, invoice: turmiteInvoices(id), url: page.url() };
}
/** Pays on the page of an invoice. */
async function pay() {
  await page.locator(`label[for="${gateway()}"]`).click();
  await page.locator('#paymentPrompt.show').waitFor();
  await sleep(400);
  await shot('invoice-pay');
  await page.locator('#paymentPrompt .modal-body a.btn:visible').click();
}
async function openInvoice(id) {
  await page.goto(`${shop}/invoice/${hash(id)}`);
  await page.waitForLoadState('networkidle');
}

const ipnUrl = () => `${shop}/ipn.php?gateway_id=${gateway()}`;
function ipn(body, { secret = env.TURMITE_IPN_SECRET, time = Math.floor(Date.now() / 1000), headers } = {}) {
  const raw = typeof body === 'string' ? body : JSON.stringify(body);
  // FOSSBilling puts the invoice ID in this URL, but only the signed body counts.
  return fetch(`${ipnUrl()}&invoice_id=1`, {
    method: 'POST',
    redirect: 'manual',
    body: raw,
    headers: headers ?? {
      'content-type': 'application/json',
      'x-turmite-timestamp': String(time),
      'x-turmite-signature': `v1=${createHmac('sha256', secret).update(`${time}.${raw}`).digest('hex')}`,
    },
  }).then(async (r) => {
    // A PHP notice in the answer is an error too.
    JSON.parse(await r.text());
    return r.status;
  });
}
let nextPayment = Date.now() * 1000;
const payment = (o, state, change = {}) => ({
  payment_id: nextPayment++, payment_status: state, order_id: o.id, invoice_id: Number(o.invoice), price_amount: o.total, price_currency: 'usd',
  pay_amount: 0.001, actually_paid: 0.001, pay_currency: 'btc', network: 'btc', payin_hash: null, updated_at: new Date().toISOString(), ...change,
});
const now = () => new Date().toISOString();
const setConfig = (change) => {
  const config = { ...JSON.parse(sql(`select config from pay_gateway where id=${gateway()}`)), ...change };
  sql(`update pay_gateway set config='${JSON.stringify(config)}' where id=${gateway()}`);
};
const setTotal = (id, price) => sql(`update invoice_item set price=${price} where invoice_id=${id}`);

const tests = {
  async 'install and settings'() {
    await signInAdmin();
    await page.goto(`${shop}/admin/invoice/gateways`);
    await page.getByRole('button', { name: 'New Payment Gateway' }).click();
    await page.locator('a[href*="gateway_install?code=Turmite"]').click();
    await until(() => sql("select count(*) from pay_gateway where gateway='Turmite'"), 1, 'gateways');
    await page.goto(`${shop}/admin/invoice/gateway/${gateway()}`);
    await page.fill('#gateway_title', 'Crypto');
    await page.fill('#gateway-config-turmite_url', 'ftp://nope');
    await page.fill('#gateway-config-api_key', env.TURMITE_API_KEY);
    await page.fill('#gateway-config-ipn_secret', env.TURMITE_IPN_SECRET);
    await page.locator('input[type=checkbox][name=enabled]').check();
    const save = page.getByRole('button', { name: 'Update Gateway' });
    await save.click();
    await page.getByText('The Turmite URL must look like').first().waitFor();
    equal(sql(`select enabled from pay_gateway where id=${gateway()}`), 0, 'a wrong URL is refused');
    await page.fill('#gateway-config-turmite_url', `${env.TURMITE_URL}/`);
    await save.click();
    await until(() => sql(`select enabled from pay_gateway where id=${gateway()}`), 1, 'enabled');
    equal(sql(`select allow_recurrent from pay_gateway where id=${gateway()}`), 0, 'subscriptions');
    await page.goto(`${shop}/admin/invoice/gateway/${gateway()}`);
    const html = await page.content();
    assert(!html.includes(env.TURMITE_API_KEY) && !html.includes(env.TURMITE_IPN_SECRET), 'the page shows no secret');
    await shot('settings');
    await page.getByRole('button', { name: 'Update Gateway' }).click();
    await sleep(1500);
    equal(JSON.parse(sql(`select config from pay_gateway where id=${gateway()}`)).api_key, env.TURMITE_API_KEY, 'an empty field keeps the key');
  },

  async 'paid, and the same IPN again'() {
    const o = await order();
    const before = balance();
    const paid = JSON.parse(testbed('pay', o.id));
    await until(() => status(o.id), 'paid', 'status');
    await until(() => transactions(o.id), `${paid.payment_id}:finished:processed:6.50:payment`, 'transactions');
    equal(service(o.id), 'active', 'service');
    equal(balance(), before, 'balance of the client');
    await openInvoice(o.id);
    await shot('paid');
    equal(await ipn(payment(o, 'finished', { payment_id: Number(paid.payment_id), actually_paid: paid.actually_paid, updated_at: paid.updated_at })), 200, 'repeat');
    equal(transactions(o.id), `${paid.payment_id}:finished:processed:6.50:payment`, 'transactions after the repeat');
    equal(credits(o.id), '6.50', 'credits after the repeat');
  },

  async 'return to the shop before the payment'() {
    const o = await order();
    equal(sql(`select json_value(meta_value,'$.url') from extension_meta where extension='turmite' and rel_id=${o.id}`), o.url, 'saved URL');
    await page.goto(`${shop}/invoice/payment-return?status=thankyou&hash=${hash(o.id)}`);
    await page.getByText('It may take some time for your invoice to be marked as paid.').waitFor();
    await shot('return');
    equal(status(o.id), 'unpaid', 'status after the success page');
  },

  async 'two IPNs at the same moment'() {
    const o = await order();
    const before = balance();
    const body = payment(o, 'finished');
    equal(await Promise.all([1, 2, 3, 4].map(() => ipn(body))), '200,200,200,200', 'answers');
    equal(transactions(o.id), `${body.payment_id}:finished:processed:6.50:payment`, 'transactions');
    equal(credits(o.id), '6.50', 'credits');
    equal(balance(), before, 'balance');
    equal(await ipn(payment(o, 'finished')), 200, 'a second payment');
    equal(credits(o.id), '6.50,6.50', 'credits after the second payment');
    assert(invoiceNotes(o.id).includes('The invoice was already paid.'), 'the second payment has a note');
    sql('delete from client_balance order by id desc limit 1');
  },

  async 'half paid, then the rest'() {
    const o = await order('vps-l');
    testbed('pay', o.id, 'btc', '0.5');
    await until(() => invoiceNotes(o.id).includes('Only a part arrived.'), true, 'note after half');
    equal(status(o.id), 'unpaid', 'status after half');
    await openInvoice(o.id);
    await pay();
    await page.waitForURL(`${env.TURMITE_URL}/**`);
    equal(turmiteInvoices(o.id), o.invoice, 'the client returns to the same Turmite invoice');
    testbed('pay', o.id, 'btc', '0.5');
    await until(() => status(o.id), 'paid', 'status after the rest');
  },

  async 'refunded'() {
    sql("update setting set value='credit_note' where param='invoice_refund_logic'");
    sql("insert into setting (param, value) select 'invoice_refund_logic', 'credit_note' from dual where not exists (select 1 from setting where param='invoice_refund_logic')");
    const o = await order();
    const paid = JSON.parse(testbed('pay', o.id));
    await until(() => status(o.id), 'paid', 'status');
    testbed('action', o.id, 'refunded');
    await until(() => transactions(o.id), `${paid.payment_id}:finished:processed:6.50:payment,${paid.payment_id}:refunded:processed:6.50:refund`, 'transactions after the refund');
    equal(sql(`select concat(i.status,':',t.price) from invoice i join invoice_item t on t.invoice_id=i.id where i.id=(select max(id) from invoice)`), 'refunded:-6.50', 'credit note');
    assert(invoiceNotes(o.id).includes('The payment was refunded.'), 'note');
  },

  async 'expired, then a late payment'() {
    const o = await order();
    const old = payment(o, 'waiting', { actually_paid: 0 });
    equal(await ipn(old), 200, 'waiting');
    equal(await ipn({ ...old, payment_status: 'confirming', actually_paid: 0.001 }), 200, 'confirming');
    equal(transactions(o.id), 'NULL', 'payments in progress make no transaction');
    equal(await ipn({ ...old, payment_status: 'expired', updated_at: now() }), 200, 'expired');
    equal(status(o.id), 'unpaid', 'the client can still pay');
    equal(await ipn({ ...old, payment_status: 'finished', actually_paid: 0.001, updated_at: now() }), 200, 'late payment');
    equal(status(o.id), 'paid', 'status after the late payment');
    equal(await ipn({ ...old, payment_status: 'partially_paid', actually_paid: 0.0005, updated_at: '2020-01-01T00:00:00.000Z' }), 200, 'an old update');
    equal(status(o.id), 'paid', 'status after an old update');
  },

  async 'a payment for a canceled invoice'() {
    const o = await order();
    sql(`update invoice set status='canceled' where id=${o.id}`);
    const before = balance();
    equal(await ipn(payment(o, 'finished')), 200, 'answer');
    equal(status(o.id), 'canceled', 'status');
    equal(balance(), before + 6.5, 'balance');
    assert(invoiceNotes(o.id).includes('The invoice was not open.'), 'note');
    sql('delete from client_balance order by id desc limit 1');
  },

  async 'the invoice became more expensive'() {
    const o = await order();
    setTotal(o.id, 9);
    const before = balance();
    const body = payment(o, 'finished');
    equal(await ipn(body), 200, 'answer');
    equal(status(o.id), 'unpaid', 'the invoice is not paid');
    equal(balance(), before + 6.5, 'balance');
    assert(invoiceNotes(o.id).includes('does not cover the invoice'), 'note');
    equal(await ipn({ ...body, payment_status: 'refunded', updated_at: now() }), 200, 'refund');
    assert(invoiceNotes(o.id).includes('Correct the balance of the client.'), 'note of the refund');
    sql('delete from client_balance order by id desc limit 1');
  },

  async 'add funds'() {
    await signInClient();
    const before = balance();
    await page.goto(`${shop}/client/balance`);
    await page.locator('form[action*="invoice/funds_invoice"] input[name=amount]').fill('15');
    await page.locator('form[action*="invoice/funds_invoice"] button[type=submit]').click();
    await page.waitForURL(/\/invoice\//);
    const id = sql('select max(id) from invoice');
    await openInvoice(id);
    await pay();
    await page.waitForURL(`${env.TURMITE_URL}/i/**`);
    testbed('pay', id);
    await until(() => status(id), 'paid', 'status');
    equal(balance(), before + 15, 'balance');
    sql(`delete from client_balance where description='Turmite payment ${sql(`select txn_id from transaction where invoice_id=${id}`)}'`);
  },

  async 'an error between the credit and the invoice'() {
    const o = await order();
    const before = balance();
    const body = payment(o, 'finished');
    breakPayments(true);
    try {
      equal(await ipn(body), 500, 'answer with an error');
    } finally {
      breakPayments(false);
    }
    equal(credits(o.id), '6.50', 'credits after the error');
    equal(status(o.id), 'unpaid', 'status after the error');
    equal(await ipn(body), 200, 'Turmite sends the IPN again');
    equal(status(o.id), 'paid', 'status');
    equal(credits(o.id), '6.50', 'credits');
    equal(balance(), before, 'balance');
  },

  async 'process button of FOSSBilling'() {
    const o = await order();
    const body = payment(o, 'finished');
    breakPayments(true);
    try {
      equal(await ipn(body, { time: Math.floor(Date.now() / 1000) - 290 }), 500, 'answer with an error');
    } finally {
      breakPayments(false);
    }
    await page.context().close();
    // The signature is now older than 300 seconds, but it was not when the IPN arrived.
    await sleep(15000);
    await signInAdmin();
    await page.goto(`${shop}/admin/invoice/transactions`);
    await page.locator(`a[href*="transaction_process?id=${sql(`select id from transaction where txn_id='${body.payment_id}'`)}"]`).click();
    await until(() => status(o.id), 'paid', 'status');
    equal(transactions(o.id), `${body.payment_id}:finished:processed:6.50:payment`, 'transactions');
    equal(credits(o.id), '6.50', 'credits');
  },

  async 'payment page opened two times'() {
    const o = await order();
    await openInvoice(o.id);
    await pay();
    await page.waitForURL(`${env.TURMITE_URL}/i/**`);
    equal(page.url(), o.url, 'Turmite invoice of the second click');
    equal(turmiteInvoices(o.id), o.invoice, 'Turmite invoices');
  },

  async 'refused IPNs'() {
    const o = await order();
    const body = payment(o, 'finished');
    equal(await ipn(body, { secret: 'wrong' }), 401, 'wrong signature');
    equal(await ipn(body, { headers: { 'content-type': 'application/json' } }), 401, 'no signature');
    equal(await ipn(body, { time: Math.floor(Date.now() / 1000) - 310 }), 401, 'old timestamp');
    equal(await ipn('nope'), 400, 'not JSON');
    equal(await ipn({ message: 'Test event from Turmite.' }), 200, 'test event');
    equal(await ipn({ ...body, order_id: '99999999' }), 404, 'unknown invoice');
    equal(await ipn({ ...body, order_id: 'x' }), 404, 'invoice ID that is not a number');
    equal(status(o.id), 'unpaid', 'status');
    equal(credits(o.id), 'NULL', 'credits');
  },

  async 'wrong amount, currency and invoice'() {
    for (const [change, field] of [[{ price_amount: 1 }, 'price_amount'], [{ price_currency: 'xau' }, 'price_currency'], [{ invoice_id: 1 }, 'invoice_id']]) {
      const o = await order();
      const body = payment(o, 'finished', change);
      equal(await ipn(body), 200, field);
      equal(await ipn(body), 200, `${field} again`);
      equal(status(o.id), 'unpaid', `status with a wrong ${field}`);
      equal(transactions(o.id), `${body.payment_id}:finished:error:0:payment`, 'transactions');
      assert(invoiceNotes(o.id).includes(`does not agree with the invoice: ${field}.`), 'note');
      equal(credits(o.id), 'NULL', 'credits');
    }
  },

  async 'transactions in the admin area'() {
    await signInAdmin();
    const id = sql("select max(invoice_id) from transaction where status='processed' and amount=24");
    await page.goto(`${shop}/admin/invoice/transactions`);
    await page.locator('table').getByText('Crypto').first().waitFor();
    await shot('transactions');
    await page.goto(`${shop}/admin/invoice/transaction/${sql(`select max(id) from transaction where invoice_id=${id}`)}`);
    await shot('transaction');
    await page.goto(`${shop}/admin/invoice/manage/${id}`);
    await page.getByText('Only a part arrived.').first().waitFor();
    await shot('invoice');
  },

  async 'Turmite refuses the invoice'() {
    setConfig({ api_key: 'tm_wrong' });
    try {
      await checkout();
      await page.getByText('The crypto payment could not start.').waitFor();
      equal(await page.getByRole('link', { name: 'Back to the invoice' }).getAttribute('href'), `${shop}/invoice/${hash(sql('select max(id) from invoice'))}`, 'link to the invoice');
      await shot('error');
      const log = run('docker', 'exec', name, 'sh', '-c', 'cat data/log/*.log data/log/*/*.log 2>/dev/null | grep "Turmite made no invoice" | tail -1');
      assert(log.includes('HTTP 401') && !log.includes('tm_wrong'), `the log has the reason and no key: ${log}`);
    } finally {
      setConfig({ api_key: env.TURMITE_API_KEY });
    }
  },

  async 'PHP-FPM: ipn.php answers first'() {
    const o = await order();
    const second = await order();
    shopctl('fpm', 'on');
    try {
      const body = payment(o, 'finished');
      equal(await Promise.all([1, 2].map(() => ipn(body))), '200,200', 'answers');
      await until(() => status(o.id), 'paid', 'status');
      equal(credits(o.id), '6.50', 'credits');
      equal(await ipn(payment(second, 'finished'), { secret: 'wrong' }), 200, 'answer for a wrong signature');
      equal(status(second.id), 'unpaid', 'status after a wrong signature');
      breakPayments(true);
      const failed = ipn(payment(second, 'finished'));
      await until(() => credits(second.id), '6.50', 'credits of the first try');
      await sleep(1000);
      equal(status(second.id), 'unpaid', 'status after the first try');
      breakPayments(false);
      await until(() => status(second.id), 'paid', 'status after the second try');
      equal(await failed, 200, 'answer');
      equal(credits(second.id), '6.50', 'credits');
    } finally {
      breakPayments(false);
      shopctl('fpm', 'off');
    }
  },
};

let failed = 0;
for (const [title, test] of Object.entries(tests)) {
  if (!filter.test(title)) continue;
  const start = Date.now();
  try {
    await test();
    console.log(`ok    ${title} (${((Date.now() - start) / 1000).toFixed(1)} s)`);
  } catch (e) {
    failed++;
    console.log(`FAIL  ${title}: ${e.message}\n      at ${page?.url()}`);
    await Promise.resolve(shot(`failed-${title.replace(/\W+/g, '-')}`)).catch(() => {});
  }
  await page?.context().close();
  page = undefined;
}
await browser.close();
process.exit(failed ? 1 : 0);
