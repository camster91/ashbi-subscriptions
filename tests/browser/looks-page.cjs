#!/usr/bin/env node
/**
 * Every storefront look on the buy box and the My Account subscription, checked in a real browser:
 * axe contrast in light, dark and auto (on light and dark systems), a light and a dark accent, and
 * Corners. The four older looks must keep the buy box they had before kit 1.1.0
 * (tests/browser/old-looks-baseline.json).
 *
 *   node tests/browser/looks-page.cjs            check
 *   node tests/browser/looks-page.cjs --capture  rewrite the baseline from the CSS in --css-dir (default: this checkout)
 *
 * Needs playwright and axe-core (npm i --no-save playwright axe-core, or PLAYWRIGHT_PATH / AXE_PATH).
 */
'use strict';
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const axePath = require.resolve(process.env.AXE_PATH || 'axe-core');

const root = path.resolve(__dirname, '..', '..');
const args = process.argv.slice(2);
const capture = args.includes('--capture');
const cssDirArg = args.indexOf('--css-dir');
const cssDir = cssDirArg >= 0 ? path.resolve(args[cssDirArg + 1]) : null;
const baselineFile = path.join(__dirname, 'old-looks-baseline.json');

const OLD_LOOKS = ['minimal', 'editorial', 'bold', 'glass'];
const LOOKS = [...OLD_LOOKS, 'glow', 'brutal', 'aura'];
const THEMES = ['light', 'dark', 'auto'];
const ACCENTS = { blue: '#2457ff', yellow: '#ffd400' };
const INK = { blue: '#ffffff', yellow: '#000000' }; // What Looks::accent_ink() prints for each.

function css(file) {
	if (cssDir) {
		return fs.readFileSync(path.join(cssDir, path.basename(file)), 'utf8');
	}
	return fs.readFileSync(path.join(root, file), 'utf8');
}

function attrs({ look, theme, corners, shadow, font }) {
	return ` data-ashbsb-look="${look}" data-ashbsb-theme="${theme}"` + (corners ? ` data-ashbsb-corners="${corners}"` : '')
		+ (shadow ? ` data-ashbsb-shadow="${shadow}" data-ashbsb-font="${font}"` : '');
}

function accentStyle(accent) {
	return accent === 'blue' ? '' : ` style="--ashbsb-accent:${ACCENTS[accent]};--ashbsb-accent-ink:${INK[accent]}"`;
}

// Markup as BuyBox::html() and templates/myaccount/ashbsb-subscription.php print it.
function buybox(c, n) {
	return `<fieldset class="ashbsb-ui ashbsb-buybox"${attrs(c)}${accentStyle(c.accent)}>`
		+ '<legend class="screen-reader-text">How would you like to buy?</legend>'
		+ `<label class="ashbsb-buybox__option"><input type="radio" name="p${n}" value="one_time"> <span class="ashbsb-buybox__name">One-time purchase</span> <span class="ashbsb-buybox__price"><span class="woocommerce-Price-amount amount"><bdi>$24.00</bdi></span></span></label>`
		+ `<label class="ashbsb-buybox__option"><input type="radio" name="p${n}" value="subscribe" checked> <span class="ashbsb-buybox__name">Subscribe and save 10%</span> <span class="ashbsb-buybox__price"><span class="woocommerce-Price-amount amount"><bdi>$21.60</bdi></span></span></label>`
		+ `<div class="ashbsb-buybox__frequencies" role="radiogroup" aria-label="How often"><label class="ashbsb-pill"><input type="radio" name="f${n}" value="1_month" checked> <span>Every month</span></label><label class="ashbsb-pill"><input type="radio" name="f${n}" value="2_month"> <span>Every 2 months</span></label></div>`
		+ '<p class="ashbsb-buybox__note">Renews automatically. Skip, pause or cancel any time.</p>'
		+ '</fieldset>';
}

function account(c, n) {
	return `<div class="ashbsb-ui ashbsb-account"${attrs(c)}${accentStyle(c.accent)}><section class="ashbsb-subscription">`
		+ '<table class="shop_table ashbsb-details"><tbody>'
		+ '<tr><th scope="row">Status</th><td>Active</td></tr>'
		+ '<tr><th scope="row">Next order</th><td>January 9, 2027</td></tr>'
		+ '<tr><th scope="row">Items</th><td>Coffee beans × 1</td></tr>'
		+ '</tbody></table>'
		+ '<div class="ashbsb-actions">'
		+ `<form method="post" class="ashbsb-action ashbsb-skip"><button type="submit" class="button ashbsb-button" name="ashbsb_action" value="skip">Skip next order</button></form>`
		+ `<form method="post" class="ashbsb-action ashbsb-pause"><select name="ashbsb_pause_${n}" aria-label="How many orders to pause"><option value="1">1 order</option></select><button type="submit" class="button ashbsb-button" name="ashbsb_action" value="pause">Pause</button></form>`
		+ '<a class="button ashbsb-button is-quiet ashbsb-cancel-link" href="#cancel">Cancel subscription</a>'
		+ '</div></section></div>';
}

function cases() {
	const out = [];
	for (const look of LOOKS) {
		for (const theme of THEMES) {
			for (const accent of Object.keys(ACCENTS)) {
				out.push({ id: `${look}-${theme}-${accent}`, look, theme, accent, corners: '' });
			}
		}
	}
	// Kit 1.2.0: every Shadow and every Font on every look.
	for (const look of LOOKS) {
		for (const theme of ['light', 'dark']) {
			for (const [shadow, font] of Object.entries({ none: 'serif', soft: 'grotesk', hard: 'mono' })) {
				out.push({ id: `${look}-${theme}-blue-${shadow}`, look, theme, accent: 'blue', corners: '', shadow, font });
			}
		}
	}
	out.push({ id: 'brutal-light-blue-round', look: 'brutal', theme: 'light', accent: 'blue', corners: 'round' });
	out.push({ id: 'aura-light-blue-sharp', look: 'aura', theme: 'light', accent: 'blue', corners: 'sharp' });
	out.push({ id: 'minimal-light-blue-round', look: 'minimal', theme: 'light', accent: 'blue', corners: 'round' });
	return out;
}

function page(list) {
	const body = list.map((c, n) => `<div class="case case--${c.theme}" data-case="${c.id}">${buybox(c, n)}${account(c, n)}</div>`).join('');
	return '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Looks</title><style>'
		+ 'body{margin:0;font:16px/1.5 system-ui,sans-serif;background:#fff;color:#1f2937}'
		+ 'h3,button,select,.button,th{font-family:Papyrus}'
		+ '.case{padding:20px;max-width:560px}.case--dark{background:#0f1218;color:#e5e7eb}'
		+ '@media (prefers-color-scheme: dark){.case--auto{background:#0f1218;color:#e5e7eb}}'
		+ '.screen-reader-text{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)}'
		+ 'table{border-collapse:collapse}th,td{padding:6px 8px;text-align:left}'
		+ '</style><style>' + css('assets/ashbi-ui/front.css') + '</style><style>' + css('assets/css/buybox.css') + '</style><style>' + css('assets/css/account.css') + '</style></head><body><main>'
		+ body + '</main></body></html>';
}

function parse(c) {
	const m = c.match(/rgba?\(([^)]+)\)/);
	if (m) {
		const [r, g, b, a = 1] = m[1].split(',').map(Number);
		return { r, g, b, a };
	}
	const n = c.match(/color\(srgb ([\d.]+) ([\d.]+) ([\d.]+)(?: \/ ([\d.]+))?\)/);
	return n ? { r: n[1] * 255, g: n[2] * 255, b: n[3] * 255, a: n[4] === undefined ? 1 : Number(n[4]) } : { r: 0, g: 0, b: 0, a: 0 };
}
function luminance({ r, g, b }) {
	return [r, g, b].map((v) => { v /= 255; return v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; }).reduce((s, v, i) => s + v * [0.2126, 0.7152, 0.0722][i], 0);
}
function contrast(x, y) {
	const [hi, lo] = [luminance(x), luminance(y)].sort((m, n) => n - m);
	return (hi + 0.05) / (lo + 0.05);
}

async function styles(p, sel) {
	return p.$eval(sel, (e) => {
		const s = getComputedStyle(e);
		return { background: s.backgroundColor, border: `${s.borderTopWidth} ${s.borderTopStyle} ${s.borderTopColor}`, radius: s.borderTopLeftRadius, shadow: s.boxShadow };
	});
}

async function oldLookStyles(p) {
	const out = {};
	for (const look of OLD_LOOKS) {
		for (const theme of ['light', 'dark']) {
			const box = `[data-case="${look}-${theme}-blue"] .ashbsb-buybox`;
			out[`${look}-${theme}`] = { box: await styles(p, box), option: await styles(p, `${box} .ashbsb-buybox__option`) };
		}
	}
	return out;
}

(async () => {
	const browser = await chromium.launch();
	const failures = [];
	try {
		for (const scheme of ['light', 'dark']) {
			const p = await browser.newPage({ viewport: { width: 900, height: 900 }, colorScheme: scheme });
			await p.setContent(page(cases()), { waitUntil: 'load' });
			if (scheme === 'light') {
				const old = await oldLookStyles(p);
				if (capture) {
					fs.writeFileSync(baselineFile, JSON.stringify(old, null, '\t') + '\n');
					console.log(`Baseline written: ${path.relative(root, baselineFile)}`);
					break;
				}
				const baseline = JSON.parse(fs.readFileSync(baselineFile, 'utf8'));
				try {
					assert.deepEqual(old, baseline);
				} catch (e) {
					failures.push('The four older looks changed on the buy box:\n' + e.message);
				}
				const minimal = await styles(p, '[data-case="minimal-light-blue"] .ashbsb-buybox');
				for (const look of ['glow', 'brutal', 'aura']) {
					const s = await styles(p, `[data-case="${look}-light-blue"] .ashbsb-buybox`);
					if (s.shadow === minimal.shadow && s.border === minimal.border && s.background === minimal.background) {
						failures.push(`${look}: the buy box looks the same as Minimal (the card tokens do not reach it)`);
					}
				}
				const radius = async (id, sel) => (await styles(p, `[data-case="${id}"] ${sel}`)).radius;
				const expect = [
					['brutal-light-blue-round', '.ashbsb-buybox', '24px'],
					['brutal-light-blue-round', '.ashbsb-subscription', '24px'],
					['aura-light-blue-sharp', '.ashbsb-buybox', '0px'],
					['aura-light-blue-sharp', '.ashbsb-subscription', '0px'],
					['aura-light-blue', '.ashbsb-buybox', '24px'],
					['minimal-light-blue-round', '.ashbsb-buybox__option', '16px'],
				];
				for (const [id, sel, want] of expect) {
					const got = await radius(id, sel);
					if (got !== want) {
						failures.push(`${id} ${sel}: corner radius ${got}, expected ${want}`);
					}
				}
			}
			for (const c of cases().filter((x) => x.shadow)) {
				for (const sel of ['.ashbsb-buybox', '.ashbsb-subscription']) {
					const { shadow } = await styles(p, `[data-case="${c.id}"] ${sel}`);
					const visible = shadow !== 'none' && !/^rgba\(0, 0, 0, 0\) 0px 0px 0px 0px$/.test(shadow);
					if (visible !== (c.shadow !== 'none') || (c.shadow === 'hard' && !/4px 4px 0px 0px/.test(shadow))) {
						failures.push(`[${scheme} system] ${c.id} ${sel}: shadow is ${shadow}`);
					}
				}
				if (c.look === 'brutal' && c.shadow !== 'hard') {
					const option = await styles(p, `[data-case="${c.id}"] .ashbsb-buybox__option:has(input:checked)`);
					if (option.shadow !== 'none') {
						failures.push(`[${scheme} system] ${c.id}: Brutal's chosen option keeps its hard shadow (${option.shadow})`);
					}
				}
			}
			for (const [id, want] of [['minimal-light-blue-hard', /^ui-monospace/], ['minimal-light-blue', /^"?Papyrus/]]) {
				for (const sel of ['button', 'a.button', 'th']) {
					const font = await p.$eval(`[data-case="${id}"] ${sel}`, (e) => getComputedStyle(e).fontFamily);
					if (!want.test(font)) {
						failures.push(`${id}: the font on ${sel} is ${font}`);
					}
				}
			}
			for (const c of cases()) {
				// The chosen frequency, focused from the keyboard: the ring must read against the pill's own fill.
				const radio = p.locator(`[data-case="${c.id}"] .ashbsb-pill input:checked`);
				await radio.evaluate((el) => el.focus({ focusVisible: true }));
				const f = await radio.evaluate((el) => {
					const s = getComputedStyle(el.nextElementSibling);
					return { style: s.outlineStyle, color: s.outlineColor, offset: parseFloat(s.outlineOffset), bg: s.backgroundColor, weight: s.fontWeight, shadow: s.boxShadow };
				});
				if (f.style === 'none' || f.offset >= 0) {
					failures.push(`[${scheme} system] ${c.id}: the focused chosen pill's ring must sit inside the pill (${JSON.stringify(f)})`);
				} else if (contrast(parse(f.color), parse(f.bg)) < 3) {
					failures.push(`[${scheme} system] ${c.id}: focus ring on the chosen pill is under 3:1 (${JSON.stringify(f)})`);
				}
				// On the new looks the chosen pill is marked by more than colour (a light accent is close to the pill).
				if (['glow', 'brutal', 'aura'].includes(c.look) && f.shadow === 'none' && Number(f.weight) < 600) {
					failures.push(`[${scheme} system] ${c.id}: the chosen pill needs a cue besides colour (${JSON.stringify(f)})`);
				}
			}
			await p.addScriptTag({ path: axePath });
			for (const c of cases()) {
				const v = await p.evaluate(async (id) => {
					const opts = { runOnly: ['color-contrast', 'label', 'button-name', 'select-name'] };
					const ctx = { include: [[`[data-case="${id}"]`]] };
					const out = [];
					const r = await window.axe.run(ctx, opts);
					r.violations.forEach((x) => out.push(`${x.id}: ${x.nodes.map((n) => n.target.join(' ') + ' ' + (n.any[0] ? n.any[0].message : '')).join(' | ')}`));
					if (r.incomplete.some((x) => x.id === 'color-contrast')) {
						// Aura paints a gradient axe cannot read: check again on the card's solid colour (the gradient's midpoint).
						const uis = document.querySelectorAll(`[data-case="${id}"] .ashbsb-ui`);
						uis.forEach((u) => u.style.setProperty('--ashbsb-card-image', 'none'));
						const again = await window.axe.run(ctx, { runOnly: ['color-contrast'] });
						uis.forEach((u) => u.style.removeProperty('--ashbsb-card-image'));
						again.violations.forEach((x) => out.push(`${x.id} (solid card): ${x.nodes.map((n) => n.target.join(' ')).join(' | ')}`));
						again.incomplete.filter((x) => x.id === 'color-contrast').forEach((x) => out.push(`color-contrast not checked: ${x.nodes.map((n) => n.target.join(' ') + ' ' + (n.any[0] ? n.any[0].message : '')).join(' | ')}`));
					}
					return out;
				}, c.id);
				v.forEach((line) => failures.push(`[${scheme} system] ${c.id}: ${line}`));
			}
			await p.close();
		}
		if (!capture) {
			// Match my site: a click fills the fields, says so and submits nothing.
			const p = await browser.newPage();
			await p.setContent('<form id="f"><input id="ashbsb_accent" value="#2457ff"><select id="ashbsb_corners"><option value=""></option><option value="round">R</option></select>'
				+ '<select id="ashbsb_font"><option value=""></option><option value="mono" selected>M</option></select><button type="button" id="ashbsb-match">Match</button><span id="ashbsb-match-note"></span></form>'
				+ '<script>window.sent=0;window.changed=[];f.addEventListener("submit",function(e){e.preventDefault();sent++});f.addEventListener("change",function(e){changed.push(e.target.id)});'
				+ 'window.ashbsbMatch={values:{ashbsb_accent:"#c0392b",ashbsb_corners:"round",ashbsb_font:"",ashbsb_gone:"x"},notice:"Filled in."};</script>');
			await p.addScriptTag({ path: path.join(root, 'assets/js/match-site.js') });
			await p.click('#ashbsb-match');
			const got = await p.evaluate(() => ({ accent: document.getElementById('ashbsb_accent').value, corners: document.getElementById('ashbsb_corners').value, font: document.getElementById('ashbsb_font').value, note: document.getElementById('ashbsb-match-note').textContent, sent: window.sent, changed: window.changed }));
			try {
				assert.deepEqual(got, { accent: '#c0392b', corners: 'round', font: '', note: 'Filled in.', sent: 0, changed: ['ashbsb_accent', 'ashbsb_corners', 'ashbsb_font'] });
			} catch (e) {
				failures.push('Match my site:\n' + e.message);
			}
			await p.close();
		}
	} finally {
		await browser.close();
	}
	if (capture) {
		return;
	}
	if (failures.length) {
		console.error(failures.join('\n'));
		console.error(`\n${failures.length} problem(s).`);
		process.exit(1);
	}
	console.log(`OK: ${cases().length} cases on light and dark systems; the four older looks match the baseline.`);
})().catch((e) => {
	console.error(e);
	process.exit(1);
});
