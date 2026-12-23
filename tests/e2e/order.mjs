/**
 * Full order test: a real browser buys on the classic checkout and on the Checkout block, then the shop is asked what
 * it stored. Coffee costs 100 with an automatic 10% off, the order bump adds filters at half price (5), VAT is 20%:
 * every order must come to 114.00. On the way, axe-core looks at what Paga shows for the accessibility problems a
 * program can find (WCAG 2.2, levels A and AA). Run it with tests/e2e/run.sh.
 */
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const here = dirname(fileURLToPath(import.meta.url));
const base = `http://127.0.0.1:${process.env.E2E_PORT || 9480}`;
const out = join(here, '..', '..', 'build', 'e2e');
mkdirSync(out, { recursive: true });

/** Ask the shop (shop.php through WP-CLI). */
function shop(...args) {
	const text = execFileSync(
		'docker',
		['compose', 'exec', '-T', 'cli', 'php', '-d', 'memory_limit=1G', '/usr/local/bin/wp', 'eval-file', '/e2e/shop.php', ...args.map(String)],
		{ cwd: here, encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'], env: { ...process.env, MSYS_NO_PATHCONV: '1' } }
	);
	return JSON.parse(text.trim().split('\n').pop());
}

const axe = readFileSync(createRequire(import.meta.url).resolve('axe-core/axe.min.js'), 'utf8');

/** No accessibility problems in this part of the page. */
async function accessible(page, part) {
	await page.evaluate(axe);
	const problems = await page.evaluate(async (selector) => {
		const { violations } = await window.axe.run(selector, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] });
		// Older WooCommerce versions write autocomplete="email username" on the email field, which is theirs to fix.
		const theirs = (v, n) => v.id === 'autocomplete-valid' && n.html.includes('autocomplete="email username"');
		return violations.flatMap((v) => v.nodes.filter((n) => !theirs(v, n)).map((n) => `${v.id}: ${n.target.join(' ')} (${n.failureSummary.split('\n').pop().trim()})`));
	}, part);
	assert.deepEqual(problems, []);
}

const buyer = { first: 'Ada', last: 'Lovelace', street: '12 High Street', city: 'London', postcode: 'SW1A 1AA', phone: '02079460000' };
const errors = [];
let failed = 0;

async function step(name, run) {
	const start = Date.now();
	try {
		await run();
		console.log(`  ok    ${name} (${((Date.now() - start) / 1000).toFixed(1)}s)`);
	} catch (error) {
		failed++;
		console.log(`  FAIL  ${name}\n        ${String(error.message || error).split('\n').slice(0, 12).join('\n        ')}`);
		throw error;
	}
}

const browser = await chromium.launch({ channel: process.env.E2E_BROWSER || 'chrome' });

/** One purchase in a fresh browser session. Returns the order number. */
async function buy(name, checkout) {
	console.log(name);
	const { url } = shop('use', name);
	const context = await browser.newContext({ viewport: { width: 1280, height: 900 }, reducedMotion: 'reduce' });
	const page = await context.newPage();
	page.setDefaultTimeout(30000);
	page.on('pageerror', (error) => errors.push(`${name}: ${error.message}`));
	let id = 0;
	try {
		await step('the product page shows the discounted price', async () => {
			await page.goto(`${base}/product/coffee/`);
			await page.locator('.price ins, .wc-block-components-product-price ins').filter({ hasText: '90.00' }).first().waitFor();
		});
		await step('adding to the cart opens the side cart', async () => {
			await page.locator('button.single_add_to_cart_button').click();
			const panel = page.locator('.pagapress-sc.is-open .pagapress-sc__panel');
			await panel.locator('.pagapress-sc__checkout').waitFor();
			await panel.getByText('90.00').first().waitFor();
			// Measured in one go: the side cart is drawn again once after it opened, and a button can be gone in between.
			await page.waitForFunction(() => {
				const [box, button] = ['.pagapress-sc.is-open .pagapress-sc__panel', '.pagapress-sc.is-open .pagapress-sc__checkout'].map((s) => document.querySelector(s)?.getBoundingClientRect());
				return box && button && button.width > 0 && button.left >= box.left && button.right <= box.right;
			}, null, { timeout: 15000 }).catch(() => assert.fail('the Checkout button runs past the side cart'));
		});
		await step('everybody can use the side cart', () => accessible(page, '.pagapress-sc'));
		await step('the checkout takes the order', async () => {
			await page.goto(url);
			await checkout(page);
			await page.waitForURL(/order-received\/\d+/, { timeout: 60000 });
			id = Number(page.url().match(/order-received\/(\d+)/)[1]);
		});
		await step('the thank-you page shows the total', async () => {
			await page.getByText('114.00').first().waitFor();
		});
	} catch (error) {
		await page.screenshot({ path: join(out, `${name}.png`), fullPage: true }).catch(() => {});
		console.log(`        at ${page.url()} (screenshot: build/e2e/${name}.png)`);
	}
	await context.close();
	return id;
}

async function classic(page) {
	const next = page.locator('.pagapress-step-next:visible');
	await next.click();
	await page.locator('#billing_first_name[aria-invalid="true"]').waitFor();
	await accessible(page, 'form.checkout');
	await page.locator('#billing_first_name').fill(buyer.first);
	await page.locator('#billing_last_name').fill(buyer.last);
	await page.locator('#billing_address_1').fill(buyer.street);
	await page.locator('#billing_city').fill(buyer.city);
	await page.locator('#billing_postcode').fill(buyer.postcode);
	await page.locator('#billing_phone').fill(buyer.phone);
	await page.locator('#billing_email').fill('classic@example.com');
	await next.click();
	await next.click();
	await page.locator('.pagapress-bump__input:visible').check();
	await page.locator('.order-total').filter({ hasText: '114.00' }).first().waitFor();
	await page.locator('#payment_method_cod').check();
	await page.locator('#place_order').click();
}

async function block(page) {
	await page.locator('#email').fill('block@example.com');
	const field = (name) => page.locator(`#shipping-${name}`);
	await field('first_name').fill(buyer.first);
	await field('last_name').fill(buyer.last);
	await field('address_1').fill(buyer.street);
	await field('city').fill(buyer.city);
	// WooCommerce saves the address about a second after the last key. WooCommerce 8.2 switches Place Order off meanwhile
	// and loses a click that is just under way (without Paga too), so the order is placed after that save.
	const saved = page.waitForResponse((r) => r.url().includes('/wc/store/') && (r.request().postData() || '').includes(buyer.postcode), { timeout: 10000 }).catch(() => {});
	await field('postcode').fill(buyer.postcode);
	// The block has two order summaries, one per screen size: the offer must be in the one the shopper sees.
	const offer = page.locator('.pagapress-bump__input:visible');
	await page.setViewportSize({ width: 390, height: 844 });
	await offer.waitFor();
	await accessible(page, '.pagapress-bump');
	await page.setViewportSize({ width: 1280, height: 900 });
	await offer.check();
	await page.locator('.wc-block-components-totals-footer-item').filter({ hasText: '114.00' }).first().waitFor();
	await saved;
	await page.locator('.wc-block-components-checkout-place-order-button').click();
}

/** What every order must look like in the shop. */
function check(order, email) {
	assert.equal(order.status, 'processing');
	assert.equal(order.total, 114);
	assert.equal(order.tax, 19);
	assert.equal(order.method, 'cod');
	assert.equal(order.email, email);
	assert.deepEqual(order.items, { Coffee: { qty: 1, total: 90, bump: 0 }, Filters: { qty: 1, total: 5, bump: order.bump_id } });
}
const figures = (order) => ({
	bumpOrders: order.bump_stats[order.bump_id].orders,
	bumpRevenue: order.bump_stats[order.bump_id].revenue,
	promoOrders: order.promo[order.rule_id]?.orders ?? 0,
	promoDiscount: order.promo[order.rule_id]?.discount ?? 0,
});

const first = await buy('classic', classic);
const second = await buy('block', block);
await browser.close();

try {
	console.log('what the shop stored');
	if (first) await step('the classic order', () => check(shop('order', first), 'classic@example.com'));
	if (second) await step('the Checkout block order', () => check(shop('order', second), 'block@example.com'));
	if (first && second) {
		await step('statistics count both orders', () =>
			assert.deepEqual(figures(shop('order', second)), { bumpOrders: 2, bumpRevenue: 10, promoOrders: 2, promoDiscount: 20 }));
		await step('refunding the bump takes its revenue back', () => {
			const order = shop('refund-bump', first);
			assert.equal(order.refunded, 6);
			assert.deepEqual(figures(order), { bumpOrders: 1, bumpRevenue: 5, promoOrders: 2, promoDiscount: 20 });
		});
		await step('a cancelled order no longer counts', () =>
			assert.deepEqual(figures(shop('cancel', second)), { bumpOrders: 0, bumpRevenue: 0, promoOrders: 1, promoDiscount: 10 }));
	}
	await step('no script errors in the browser', () => assert.deepEqual(errors, []));
	await step('no PHP errors from Paga', () => assert.deepEqual(shop('log'), []));
} catch {
	// Reported by step().
}
console.log(failed ? `\n${failed} failed` : '\nThe full order test passed');
process.exit(failed ? 1 : 0);
