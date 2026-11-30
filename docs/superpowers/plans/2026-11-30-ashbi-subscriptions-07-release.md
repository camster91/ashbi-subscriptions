# Ashbi Subscriptions — Plan 7: Looks, readme, directory art, sandbox checklist

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make the plugin ready for Cameron to test and submit: storefront look settings, a complete readme at 1.0.0, WordPress.org directory art in the family style, and the Stripe sandbox checklist.

**Architecture:** Three settings (look, theme, accent) read by one `Looks` class that outputs the kit's `data-ashbsb-look` / `data-ashbsb-theme` attributes and an inline `--ashbsb-accent` for the buy box and the My Account page. Art is SVG source rendered to PNG with `rsvg-convert`. Nothing is published, tagged or released.

**Tech Stack:** PHP 8.2, WooCommerce settings API, the Ashbi UI kit (`assets/ashbi-ui/front.css`), SVG + rsvg-convert.

**Spec:** `docs/superpowers/specs/2026-11-26-ashbi-subscriptions-v1-design.md` (build order 7; Settings; Testing).

## Global Constraints

- Prefix `ashbsb`; options `ashbsb_look`, `ashbsb_theme`, `ashbsb_accent`. Looks: `minimal` (default), `editorial`, `bold`, `glass`. Theme: `light` (default), `dark`, `auto`. Accent: hex colour, default `#2457ff`.
- No tracking, upsells or remote calls; no card data. Releasing, tagging and the WordPress.org upload stay with Cameron (AGENTS.md).
- Art matches the Mega Menu family: navy `#0f1a33` banners, blue `#2457ff` rounded icon, orange `#ffb568` highlight, white type.

## Review Focus

1. An invalid saved look/theme/accent (hand-edited option, `#zzz`, CSS injection like `red;}`): falls back to defaults, never printed raw.
2. The account page and buy box both carry the chosen look; other themes' pages get no kit CSS.
3. The readme matches what the code actually does (retries, past due, Stripe only for automatic renewals, what's not included).
4. Uninstall removes the new options.
5. Sandbox checklist covers every money path: first charge, renewal, decline → retries → past due → pay link, 3D Secure, card change, cancel, pause.

---

### Task 1: Looks settings

**Files:** Create `src/Looks.php`; modify `src/Admin/Settings.php`, `src/Product/BuyBox.php`, `src/Account/Endpoint.php`, `src/Plugin.php`; test `tests/integration/looks.php`.

**Interfaces:**
- `Looks::look(): string`, `Looks::theme(): string`, `Looks::accent(): string` (cleaned, defaults on anything invalid).
- `Looks::attributes(): string` — ` data-ashbsb-look="…" data-ashbsb-theme="…"` (escaped).
- `Looks::enqueue(): void` — kit CSS plus `:root{--ashbsb-accent:#xxxxxx}` inline only when not the default.
- Settings save: sanitize filters return the cleaned value.

- [ ] Write `looks.php`: defaults; each valid value round-trips; `#zzz`, `red;}`, `neon` fall back; buy box HTML carries the attributes; account page wrapper carries them; inline accent only for a non-default colour. Run. Expected: fatal, `Looks` missing.
- [ ] Implement. Run. Expected `OK looks`. Commit `feat: storefront look settings`.

### Task 2: Readme, version, checklist

**Files:** `readme.txt`, `ashbi-subscriptions.php` (1.0.0), `uninstall.php` (no change if prefix sweep covers it; test it), `docs/stripe-sandbox-checklist.md`; test `tests/integration/uninstall-options.php`.

- [ ] Test: after setting the three options, running uninstall's option sweep leaves none. Expected PASS if the `ashbsb_` sweep covers them (otherwise fix).
- [ ] Readme: description, features, what it doesn't do, FAQ (Stripe, other gateways, failed payments, HPOS, block checkout, privacy), screenshots list, changelog 1.0.0. Version 1.0.0 in header, constant and Stable tag.
- [ ] Checklist: step-by-step for a Stripe test-mode store with expected results.
- [ ] Commit `docs: readme 1.0.0 and Stripe sandbox checklist`.

### Task 3: Directory art

**Files:** `.wordpress-org/icon.svg`, `icon-128x128.png`, `icon-256x256.png`, `banner-772x250.png`, `banner-1544x500.png` (rendered from `.wordpress-org/src/*.svg`). Excluded from the plugin zip (`.distignore`).

- [ ] Draw icon (a repeat/cycle mark) and banner ("Subscriptions, kept simple." + a subscription card mock). Render with rsvg-convert; check sizes with `identify`; look at each PNG.
- [ ] Commit `chore: WordPress.org directory art`.
