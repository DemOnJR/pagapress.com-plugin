/**
 * Takes the pictures of the WordPress.org page and of pagapress.com from the shop run.sh started, at twice the size, into
 * build/shots/: `node shots.mjs` for all of them, or `node shots.mjs side-cart reports art` for some. publish.py makes the
 * published files from them.
 *
 * A browser on another machine or in a container (a Playwright server) works too: SHOTS_BROWSER is its address, and
 * SHOTS_ART the address of art.html as that browser sees it.
 */
import { mkdirSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const { chromium } = createRequire(join(here, '../../tests/e2e/package.json'))('playwright-core');
const base = `http://127.0.0.1:${process.env.E2E_PORT || 9481}`;
const out = join(here, '../../build/shots');
mkdirSync(out, { recursive: true });

// The demo's own notes, and whatever WordPress shows around a page, are not part of the plugin.
const hide = `#wpadminbar, .pagapress-demo-badge, .pagapress-demo-notice, .woocommerce-layout__header, .notice:not(.pagapress-keep), .update-nag,
	#wpfooter, .woocommerce-store-notice, .pagapress-trace { display: none !important; }
	html.wp-toolbar, html { padding-top: 0 !important; margin-top: 0 !important; }
	.woocommerce-admin-page #wpbody { margin-top: 0 !important; }`;
// WordPress's own menu takes a fifth of the picture and shows nothing of Paga; the overview keeps it, to show where Paga is.
const noMenu = '#adminmenumain { display: none !important; } #wpcontent, #wpfooter { margin-left: 0 !important; }';

const browser = process.env.SHOTS_BROWSER ? await chromium.connect(process.env.SHOTS_BROWSER) : await chromium.launch({ channel: 'chrome' });

/** A page of a new visitor, or of the shop's owner. */
async function visit({ owner = false, menu = false, width = owner && !menu ? 1100 : 1280, height = 860 } = {}) {
	const context = await browser.newContext({ viewport: { width, height }, deviceScaleFactor: 2, reducedMotion: 'reduce' });
	await context.addInitScript((css) => {
		const add = () => document.head.append(Object.assign(document.createElement('style'), { textContent: css }));
		document.head ? add() : document.addEventListener('DOMContentLoaded', add);
	}, owner && !menu ? hide + noMenu : hide);
	const page = await context.newPage();
	page.setDefaultTimeout(20000);
	if (owner) {
		await page.goto(`${base}/wp-login.php`);
		await page.fill('#user_login', 'admin');
		await page.fill('#user_pass', 'admin');
		await page.click('#wp-submit');
		await page.waitForURL(/wp-admin/);
	}
	return page;
}

const admin = async (address, options) => {
	const page = await visit({ owner: true, ...options });
	await page.goto(`${base}/wp-admin/admin.php?page=${address}`);
	await page.waitForTimeout(1500);
	return page;
};

/** Open the first link with this text in the page's own content, for example the name of a promotion. */
const open = async (page, text) => {
	await page.locator('#wpbody-content a', { hasText: text }).first().click();
	await page.waitForTimeout(1500);
	return page;
};

/** Put a product in the cart from its page. */
async function add(page, slug, quantity = 1) {
	await page.goto(`${base}/product/${slug}/`);
	if (quantity > 1) {
		await page.fill('.quantity input.qty', String(quantity));
	}
	await page.click('button.single_add_to_cart_button:not([name*="buy"])');
	await page.waitForTimeout(2500);
}

async function buyer(options) {
	const page = await visit(options);
	await add(page, 'ceramic-v60-dripper');
	await add(page, 'brazil-cerrado', 2);
	return page;
}

/** A shopper who has filled in the first step of the checkout; `last` goes on to the payment step. */
async function checkout(last, options) {
	const page = await buyer(options);
	await page.goto(`${base}/checkout/`);
	for (const [field, value] of Object.entries({ email: 'giulia.ferri@example.com', first_name: 'Giulia', last_name: 'Ferri', address_1: 'Via Savona 18', postcode: '20144', city: 'Milano', phone: '+39 02 5550 1234' })) {
		const input = page.locator(`#billing_${field}`);
		if (await input.isVisible()) {
			await input.fill(value);
		}
	}
	await page.keyboard.press('Tab');
	await page.waitForTimeout(1500);
	await page.locator('.pagapress-step-next:visible').click();
	await page.waitForTimeout(1500);
	if (last) {
		await day(page);
		await page.locator('.pagapress-step-next:visible').click();
		await page.waitForTimeout(1500);
	}
	return page;
}

/** Choose the third free day and its first time. */
async function day(page) {
	await page.locator('.pagapress-delivery__chip:visible').nth(2).click();
	await page.locator('.pagapress-delivery__slot:visible').first().click();
	await page.waitForTimeout(1200);
}

const shots = {
	async 'side-cart'() {
		return buyer();
	},
	async 'side-cart-phone'() {
		return buyer({ width: 390, height: 844 });
	},
	async checkout() {
		return checkout(true, { height: 1300 });
	},
	async 'delivery-picker'() {
		return checkout(false, { height: 980 });
	},
	async 'abandoned-carts'() {
		return admin('pagapress-recovery&tab=carts');
	},
	async 'email-sequence'() {
		return admin('pagapress-recovery&tab=sequence');
	},
	async 'promotion-editor'() {
		return open(await admin('pagapress-promotions'), 'Coffee bundle discount');
	},
	async reports() {
		return admin('pagapress-reports', { height: 1100 });
	},
	async 'bump-editor'() {
		return open(await admin('pagapress-bumps&tab=bumps'), 'Filters at checkout');
	},
	async 'field-editor'() {
		return admin('pagapress-fields');
	},
	async affiliates() {
		return admin('pagapress-affiliates');
	},
	async deliveries() {
		return admin('pagapress-delivery');
	},
	async overview() {
		return admin('pagapress', { menu: true, height: 1000 });
	},
};

/** The icon, the banner and the share image, drawn in art.html around the picture of the checkout. */
async function art() {
	const page = await visit({ width: 1640, height: 1000 });
	await page.goto(process.env.SHOTS_ART || pathToFileURL(join(here, 'art.html')).href);
	await page.evaluate(() => document.fonts.ready);
	for (const id of ['icon', 'banner', 'share']) {
		await page.locator(`#${id}`).screenshot({ path: join(out, `${id}.png`) });
	}
	await page.context().close();
	console.log('icon, banner, share');
}

const names = process.argv.length > 2 ? process.argv.slice(2) : [...Object.keys(shots), 'art'];
for (const name of names) {
	if (name === 'art') {
		await art();
		continue;
	}
	const page = await shots[name]();
	await page.waitForTimeout(700);
	await page.screenshot({ path: join(out, `${name}.png`) });
	await page.context().close();
	console.log(name);
}
await browser.close();
