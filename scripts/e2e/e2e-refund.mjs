import { config, launch, shot } from './lib/common.mjs';

const base = config.baseUrl;
const log = (...a) => console.log(...a);
const assert = (c, m) => { if (!c) throw new Error('ASSERT FAILED: ' + m); log('PASS:', m); };
const norm = (s) => String(s).replace(/\s+/g, ' ');

const b = await launch();
const p = await b.newPage({ viewport: { width: 1366, height: 768 } });
p.setDefaultTimeout(120000);
p.on('pageerror', e => log('PAGEERR', e.message.slice(0, 200)));

const api = async (url, options = {}) => p.evaluate(async ({ url, options }) => {
    const token = ns.authentication?.csrf || '';
    const res = await fetch(url, {
        ...options,
        headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-CSRF-TOKEN': token,
            ...(options.headers || {}),
        },
    });
    const text = await res.text();
    let body = {};
    try { body = JSON.parse(text); } catch { body = { raw: text.slice(0, 300) }; }
    return { status: res.status, body };
}, { url, options });

const login = async () => {
    await p.goto(base + '/sign-in', { waitUntil: 'domcontentloaded' });
    await p.fill('#username', config.user);
    await p.fill('#password', config.pass);
    await p.click('button:has-text("登录")');
    await p.waitForURL('**/dashboard**', { waitUntil: 'domcontentloaded' });
};

const waitReady = async () => {
    await p.waitForFunction(() => typeof POS !== 'undefined' && typeof POS.userCan === 'function' && POS.userCan('nexopos.use.registers'), null, { timeout: 180000 });
    await p.waitForFunction(() => POS.get('register')?.id === 8 || !!document.querySelector('#ns-pos-cash-registers-popup'), null, { timeout: 180000 });
};

const clearOverlays = async () => {
    await p.evaluate(() => {
        document.querySelectorAll('.is-popup').forEach(el => el.remove());
        nsState.setState({ popups: [] });
    });
};

const typeAmount = async (popup, digits) => {
    const pad = popup.locator('#register-amount-numpad');
    for (const ch of String(digits)) {
        await pad.locator('.ns-numpad-key').filter({ hasText: new RegExp('^' + (ch === '.' ? '\\.' : ch) + '$') }).first().click();
    }
};

const setAccountAmounts = async (popup, amounts) => {
    await popup.locator('#opening-account-balances').waitFor();
    for (const [id, value] of Object.entries(amounts)) {
        await popup.locator(`#opening-account-${id}`).click();
        await typeAmount(popup, value);
    }
};

const confirmAction = async (popup, description = null) => {
    if (description !== null) {
        const desc = popup.locator('input[placeholder], textarea').first();
        if (await desc.count()) await desc.fill(description);
    }
    await popup.locator('#register-amount-numpad .ns-numpad-key').last().click();
    await p.waitForTimeout(400);
    await p.locator('.is-popup').last().getByText('是', { exact: true }).first().click();
};

const openShiftOptions = async () => {
    await p.getByText('菜单', { exact: true }).first().click();
    await p.getByText('交接班', { exact: true }).first().click();
};

const closeRegisterViaUI = async (description, amounts = null) => {
    await openShiftOptions();
    const options = p.locator('.is-popup:has(#shift-register-summary)');
    await options.waitFor();
    await options.getByText('交接班（关班）', { exact: true }).click();
    const action = p.locator('.is-popup').last();
    await action.locator('#opening-account-balances').waitFor();
    if (amounts) await setAccountAmounts(action, amounts);
    await confirmAction(action, description);
    await p.waitForFunction(async () => {
        const res = await fetch('/api/cash-registers/used');
        return res.status >= 400;
    }, null, { timeout: 30000 });
};

const openRegisterViaUI = async (amounts) => {
    await p.goto(base + '/dashboard/pos', { waitUntil: 'domcontentloaded' });
    await waitReady();
    const guide = p.locator('#ns-pos-cash-registers-popup:visible');
    await guide.waitFor({ timeout: 60000 });
    await guide.getByText('安卓收银机').first().click();
    const action = p.locator('.is-popup').last();
    await action.locator('#opening-account-balances').waitFor();
    await setAccountAmounts(action, amounts);
    await confirmAction(action);
    await p.waitForFunction(() => POS.get('register')?.id === 8, null, { timeout: 60000 });
    await p.waitForTimeout(700);
    await clearOverlays();
};

const createOrder = async (paymentIdentifier, value) => {
    const result = await api('/api/orders', {
        method: 'POST',
        body: JSON.stringify({
            customer_id: 80,
            type: { identifier: 'takeaway' },
            discount_type: 'flat',
            discount_percentage: 0,
            discount: 0,
            register_id: 8,
            products: [ {
                name: 'Refund E2E Product', unit_name: 'pcs', quantity: 1,
                unit_price: value, total_price: value, tax_type: 'inclusive',
                tax_value: 0, discount: 0,
            } ],
            payments: [ { identifier: paymentIdentifier, value } ],
        }),
    });
    assert(result.status === 200 && result.body.status === 'success', 'order created with ' + paymentIdentifier + ': ' + JSON.stringify(result.body).slice(0, 200));
    return result.body.data.order.id;
};

const refundOrder = async (orderId, paymentIdentifier, quantity, unitPrice) => {
    const order = await api(`/api/orders/${orderId}`);
    assert(order.status === 200, 'order fetched for refund ' + orderId);
    const product = (order.body.data?.products || order.body.products || [])[0];
    assert(!!product, 'order product fetched for refund ' + orderId + ': ' + JSON.stringify(order.body).slice(0, 200));
    const result = await api(`/api/orders/${orderId}/refund`, {
        method: 'POST',
        body: JSON.stringify({
            products: [ {
                id: product.id,
                quantity,
                unit_price: unitPrice,
                condition: 'unspoiled',
                description: 'Refund E2E',
            } ],
            total: quantity * unitPrice,
            payment: { identifier: paymentIdentifier },
            refund_shipping: false,
        }),
    });
    assert(result.status === 200 && result.body.status === 'success', 'refund posted for order ' + orderId + ': ' + JSON.stringify(result.body).slice(0, 200));
    return result.body.data.orderRefund;
};

const waitForRow = async (orderId, action) => {
    for (let i = 0; i < 90; i++) {
        const res = await api('/api/cash-registers/session-history/8');
        const rows = (res.body.history || []).filter(row => Number(row.order_id) === Number(orderId) && row.action === action);
        if (rows.length >= 1) return rows[0];
        await p.waitForTimeout(1000);
    }
    throw new Error('TIMEOUT waiting for ' + action + ' row for order ' + orderId);
};

await login();
await p.goto(base + '/dashboard/pos', { waitUntil: 'domcontentloaded' });
await waitReady();
await clearOverlays();

const used = await api('/api/cash-registers/used');
if (used.status === 200 && used.body?.data?.register?.id === 8) {
    await closeRegisterViaUI('退款 E2E 前清理');
}
await p.goto(base + '/dashboard/pos', { waitUntil: 'domcontentloaded' });
await waitReady();
log('SETUP: register 8 closed');

// Fresh session with three accounts: cash 200, wechat 200, alipay 200.
await openRegisterViaUI({ 4: '200', 25: '200', 26: '200' });
log('SETUP: register 8 opened with cash=200, wechat=200, alipay=200');

const cashOrder = await createOrder('cash-payment', 20);
const wechatOrder = await createOrder('wechat-payment', 30);
const alipayOrder = await createOrder('alipay-payment', 40);

const cashRefund = await refundOrder(cashOrder, 'cash-payment', 1, 20);
const wechatRefund = await refundOrder(wechatOrder, 'wechat-payment', 1, 10);
const alipayRefund = await refundOrder(alipayOrder, 'alipay-payment', 1, 40);

await waitForRow(cashOrder, 'register-order-payment');
await waitForRow(wechatOrder, 'register-order-payment');
await waitForRow(alipayOrder, 'register-order-payment');

const cashRow = await waitForRow(cashOrder, 'register-refund');
const wechatRow = await waitForRow(wechatOrder, 'register-refund');
const alipayRow = await waitForRow(alipayOrder, 'register-refund');
assert(cashRow.value === 20 && cashRow.account_name === '现金', 'cash refund row recorded: 20 / 现金');
assert(wechatRow.value === 10 && wechatRow.account_name === '微信', 'partial wechat refund row recorded: 10 / 微信');
assert(alipayRow.value === 40 && alipayRow.account_name === '支付宝', 'alipay refund row recorded: 40 / 支付宝');
assert(cashRow.description.includes('订单退款') && cashRow.description.includes('现金'), 'refund description readable: ' + cashRow.description);

// Expected: cash 200, wechat 220, alipay 200 (total 620).
const beforeClose = await api('/api/cash-registers/session-history/8');
const beforeAccounts = Object.fromEntries((beforeClose.body.account_summary || []).map(e => [e.name, e]));
assert(beforeAccounts['现金'].refund === 20 && beforeAccounts['现金'].on_hand === 200, 'cash session refund 20, on_hand 200');
assert(beforeAccounts['微信'].refund === 10 && beforeAccounts['微信'].on_hand === 220, 'wechat session refund 10, on_hand 220');
assert(beforeAccounts['支付宝'].refund === 40 && beforeAccounts['支付宝'].on_hand === 200, 'alipay session refund 40, on_hand 200');
await shot( p, '180-refund-session-history.png' );

await closeRegisterViaUI('退款班次 A 结束', { 4: '200', 25: '220', 26: '200' });
log('SESSION A: closed with exact counted balances');

let detail = null;
const handoverStart = Date.now();
while ( Date.now() - handoverStart < 90000 ) {
    const res = await api('/api/cash-registers/account-handovers/8');
    const list = Array.isArray(res.body) ? res.body : (res.body?.data || []);
    detail = list.find(h => h.description === '退款班次 A 结束');
    if (detail && detail.order_count === 3 && detail.sales_amount === 0) break;
    await p.waitForTimeout(1000);
}
log('HANDOVER SETTLED after ms=' + (Date.now() - handoverStart), JSON.stringify(detail ? { id: detail.id, order_count: detail.order_count, sales_amount: detail.sales_amount } : null));
assert(!!detail, 'handover detail found');
assert(detail.difference_total === 0, 'handover difference_total = 0 (got ' + detail.difference_total + ')');
log('HANDOVER STATS', JSON.stringify({ order_count: detail.order_count, sales_amount: detail.sales_amount, expected_total: detail.expected_total, counted_total: detail.counted_total, difference_total: detail.difference_total }));
assert(detail.order_count === 3 && detail.sales_amount === 0, 'handover order_count 3, sales 0 (fully refunded lines zero totals)');
const byAccount = Object.fromEntries(detail.account_summary.map(e => [e.name, e]));
assert(byAccount['现金'].refund === 20 && byAccount['现金'].expected === 200 && byAccount['现金'].difference === 0, 'handover cash refund 20, expected 200, diff 0');
assert(byAccount['微信'].refund === 10 && byAccount['微信'].expected === 220 && byAccount['微信'].difference === 0, 'handover wechat refund 10, expected 220, diff 0');
assert(byAccount['支付宝'].refund === 40 && byAccount['支付宝'].expected === 200 && byAccount['支付宝'].difference === 0, 'handover alipay refund 40, expected 200, diff 0');
log('DB/API RECONCILIATION', JSON.stringify({
    refunds: [cashRefund.id, wechatRefund.id, alipayRefund.id],
    expected: detail.expected_total,
    counted: detail.counted_total,
    difference: detail.difference_total,
    refundsByAccount: Object.fromEntries(Object.entries(byAccount).map(([k, v]) => [k, v.refund])),
}));

// Reopen register with the reconciled balances, then open history popup.
await p.goto(base + '/dashboard/pos', { waitUntil: 'domcontentloaded' });
await waitReady();
await openRegisterViaUI({ 4: '200', 25: '220', 26: '200' });
await openShiftOptions();
await p.locator('.is-popup:has(#shift-register-summary)').getByText('历史', { exact: true }).click();
const history = p.locator('.is-popup:has(#history-details)');
await history.waitFor();
await history.locator('#handover-account-history').waitFor();
const row = history.locator('#handover-row-' + detail.id);
await row.locator('> div').first().click();
const det = history.locator('#handover-details-' + detail.id);
await det.waitFor();
const text = norm(await det.innerText());
assert(text.includes('退款班次 A 结束'), 'history detail shows handover description');
assert(text.includes('按账户明细') && text.includes('退款'), 'history detail shows refund column');
assert((await det.locator('.text-success-secondary').count()) > 0, 'balanced refund handover uses green class');
await shot( p, '181-refund-handover-detail.png' );

await b.close();
log('REFUND E2E ASSERTIONS PASSED');
