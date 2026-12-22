// Draws the demo shop's product pictures (800 x 800 JPEG) with the installed Chrome: `node demo/products/make.mjs`.
// playwright-core comes from the order test: run `npm ci` in tests/e2e once.
import { createRequire } from 'node:module';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const { chromium } = createRequire(join(here, '../../tests/e2e/package.json'))('playwright-core');

const sun = (x, y, s, color) => `<g transform="translate(${x} ${y}) scale(${s})" fill="none" stroke="${color}" stroke-width="5" stroke-linecap="round">
	<path d="M-34 0a34 34 0 0 1 68 0" fill="${color}" stroke="none"/><path d="M-62 0h16M46 0h16M0-62v16M-44-44l11 11M44-44l-11 11M-62 14h124"/></g>`;

const page = (bg, floor, art) => `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 800 800" width="800" height="800">
	<defs>
		<linearGradient id="bg" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="${bg}"/><stop offset="1" stop-color="${floor}"/></linearGradient>
		<radialGradient id="sh"><stop offset="0" stop-color="#000" stop-opacity=".28"/><stop offset="1" stop-color="#000" stop-opacity="0"/></radialGradient>
		<linearGradient id="side" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#000" stop-opacity=".22"/><stop offset=".16" stop-color="#000" stop-opacity="0"/><stop offset=".3" stop-color="#fff" stop-opacity=".12"/><stop offset=".46" stop-color="#fff" stop-opacity="0"/><stop offset=".84" stop-color="#000" stop-opacity="0"/><stop offset="1" stop-color="#000" stop-opacity=".26"/></linearGradient>
	</defs>
	<rect width="800" height="800" fill="url(#bg)"/>${art}</svg>`;

const shadow = (cx, cy, rx, ry) => `<ellipse cx="${cx}" cy="${cy}" rx="${rx}" ry="${ry}" fill="url(#sh)"/>`;

const bag = (body, fold, ink, lines, note, bg, floor) => page(bg, floor, `
	${shadow(400, 690, 250, 34)}
	<path d="M246 196h308l22 456q2 34-32 34H256q-34 0-32-34z" fill="${body}"/>
	<path d="M246 150h308v62H246z" fill="${fold}"/><path d="M236 176h328v18H236z" fill="#e9dcc3"/>
	<path d="M246 150h308v46l22 456q2 34-32 34H256q-34 0-32-34l22-456z" fill="url(#side)"/>
	<circle cx="400" cy="262" r="15" fill="${fold}"/><circle cx="400" cy="262" r="6" fill="${body}"/>
	<rect x="286" y="318" width="228" height="268" rx="8" fill="#f8f1e4"/>
	${sun(400, 398, 0.78, ink)}
	<g fill="${ink}" text-anchor="middle" font-family="Georgia,serif">
		<text x="402" y="448" font-size="25" letter-spacing="7">AURORA</text>
		${lines.map((t, i) => `<text x="400" y="${490 + i * 30}" font-size="26" font-weight="bold">${t}</text>`).join('')}
		<text x="400" y="566" font-size="16" font-family="Segoe UI,sans-serif" letter-spacing="1">${note}</text>
	</g>`);

const pictures = {
	'aurora-espresso-blend': bag('#4b2a1a', '#38200f', '#4b2a1a', ['Espresso', 'Blend'], 'WHOLE BEANS', '#efe3d3', '#dcc8ae'),
	'ethiopia-yirgacheffe': bag('#c8763b', '#a85d28', '#9a4f1d', ['Ethiopia', 'Yirgacheffe'], '250 G', '#f7e8d8', '#ecd0b2'),
	'colombia-huila-decaf': bag('#66794f', '#4f6039', '#4a5a35', ['Colombia', 'Huila Decaf'], '250 G', '#e9eddf', '#ced8bc'),
	'brazil-cerrado': bag('#a35f2f', '#834a20', '#7a4520', ['Brazil', 'Cerrado'], '250 G', '#f4e6d4', '#e4cba9'),
	'ceramic-v60-dripper': page('#e3e9ee', '#c5d0d9', `
		${shadow(400, 640, 230, 32)}
		<path d="M530 318c128-26 142 118-26 128" fill="none" stroke="#dfe5ea" stroke-width="30" stroke-linecap="round"/>
		<path d="M530 318c128-26 142 118-26 128" fill="none" stroke="#fff" stroke-width="16" stroke-linecap="round"/>
		<path d="M226 262h348L454 560H346z" fill="#fdfefe"/><path d="M226 262h348L454 560H346z" fill="url(#side)" opacity=".55"/>
		<ellipse cx="400" cy="262" rx="174" ry="40" fill="#f4f7f9"/><ellipse cx="400" cy="265" rx="156" ry="31" fill="#b9c4cd"/>
		<path d="M262 280q138 40 276 0-40 24-138 24t-138-24z" fill="#9aa8b3"/>
		<g stroke="#dfe5ea" stroke-width="5" stroke-linecap="round" fill="none"><path d="M300 330l58 200M352 340l24 190M400 342v190M448 340l-24 190M500 330l-58 200"/></g>
		<ellipse cx="400" cy="580" rx="168" ry="34" fill="#d5dde4"/><ellipse cx="400" cy="570" rx="168" ry="34" fill="#fdfefe"/><path d="M340 548h120l-6 24H346z" fill="#eef2f5"/>`),
	'gooseneck-kettle': page('#dde3ea', '#b9c4d1', `
		${shadow(400, 672, 250, 32)}
		<path d="M292 590C170 590 236 372 132 330" fill="none" stroke="#2b3441" stroke-width="30" stroke-linecap="round"/>
		<path d="M288 584C186 580 244 376 140 332" fill="none" stroke="#4a586b" stroke-width="8" stroke-linecap="round"/>
		<path d="M532 372c150-34 168 214 24 226" fill="none" stroke="#8a5a33" stroke-width="34" stroke-linecap="round"/>
		<path d="M300 350h224l42 286q4 30-28 30H286q-32 0-28-30z" fill="#364152"/><path d="M300 350h224l42 286q4 30-28 30H286q-32 0-28-30z" fill="url(#side)"/>
		<ellipse cx="412" cy="350" rx="112" ry="22" fill="#4a586b"/><path d="M322 344q90-54 180 0z" fill="#2b3441"/>
		<rect x="396" y="288" width="32" height="26" rx="6" fill="#8a5a33"/><circle cx="412" cy="272" r="24" fill="#f5f7fa" stroke="#2b3441" stroke-width="6"/><path d="M412 272l9-11" stroke="#c0392b" stroke-width="4" stroke-linecap="round"/>
		${sun(412, 520, 0.72, '#dfe6ee')}`),
	'paper-filters-100': page('#f3e9d8', '#e0cfb2', `
		${shadow(400, 668, 220, 30)}
		${[[-15, '#d8bd8f'], [-5, '#e3cba2'], [6, '#ecd8b5']].map(([a, c]) => `<g transform="rotate(${a} 400 640)"><path d="M222 214q178 34 356 0L446 626q-46 40-92 0z" fill="${c}"/><path d="M354 626L222 214" stroke="#c6a871" stroke-width="3" stroke-dasharray="7 7"/></g>`).join('')}
		<g transform="rotate(6 400 640)"><path d="M259 330q141 26 282 0l-37 116q-104 20-208 0z" fill="#fbf4e6"/>
		<g fill="#7a4520" text-anchor="middle" font-family="Georgia,serif"><text x="402" y="386" font-size="25" letter-spacing="7">AURORA</text><text x="400" y="422" font-size="22" font-weight="bold">100 paper filters</text></g></g>`),
	'aurora-enamel-mug': page('#f6e4da', '#e9c6b4', `
		${shadow(390, 660, 220, 30)}
		<path d="M536 352c132-30 140 208-12 196" fill="none" stroke="#b5533c" stroke-width="42" stroke-linecap="round"/><path d="M536 352c132-30 140 208-12 196" fill="none" stroke="#fbf3e6" stroke-width="30" stroke-linecap="round"/>
		<path d="M226 270h328l-16 350q-2 34-36 34H278q-34 0-36-34z" fill="#fbf3e6"/><path d="M226 270h328l-16 350q-2 34-36 34H278q-34 0-36-34z" fill="url(#side)" opacity=".7"/>
		<ellipse cx="390" cy="270" rx="168" ry="34" fill="#b5533c"/><ellipse cx="390" cy="272" rx="152" ry="26" fill="#6d3a26"/>
		${sun(390, 452, 1.15, '#b5533c')}<text x="393" y="528" font-size="34" letter-spacing="9" fill="#b5533c" text-anchor="middle" font-family="Georgia,serif">AURORA</text>`),
};

const browser = await chromium.launch({ channel: 'chrome' });
const tab = await browser.newPage({ viewport: { width: 800, height: 800 } });
for (const [name, svg] of Object.entries(pictures)) {
	await tab.setContent(`<body style="margin:0">${svg}</body>`);
	await tab.screenshot({ path: join(here, `${name}.jpg`), type: 'jpeg', quality: 84 });
}
await browser.close();
