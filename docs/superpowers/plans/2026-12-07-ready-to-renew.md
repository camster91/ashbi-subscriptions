# Ready to Renew Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Show store owners whether renewals will charge cards, explain each subscription's payment path, warn when a store-wide problem turns renewals into invoices, and note it on invoiced renewals.

**Architecture:**
- `StripeGateway::renewal_reason()` mirrors the payer's own checks and returns a reason code.
- `Admin\Readiness` gathers local facts and turns them into checklist states. A pure `evaluate()` is unit-tested; copy and URLs are added on the WordPress side.
- `Admin\Notice` counts affected live subscriptions one by one (cached for 10 minutes) and prints the banner.
- `OrderBox` gets a "Payment" row.
- `ManualPayer` asks the `ashbsb_invoice_reason` filter for an extra note.

**Tech Stack:** PHP 8.2, WordPress 6.6+, WooCommerce 9.0+, Action Scheduler, PHPUnit (unit), wp-env `wp eval-file` scripts (integration, HPOS on/off).

**Spec:** `docs/superpowers/specs/2026-12-07-ready-to-renew-design.md`

## Global Constraints

- Minimum versions: WordPress 6.6, PHP 8.2, WooCommerce 9.0. Must work with HPOS on and off.
- Prefix `ashbsb`, text domain `ashbi-subscriptions`, namespace `Ashbi\Subscriptions`.
- No remote calls. Read local state only.
- Strict Plugin Check stays clean. Escape every output.
- `StripeGateway` is the only code that touches the Stripe plugin.
- The payer decision is unchanged.
- British spelling. Plain copy at about grade 8.
- Version stays 1.0.0. Changelog lines go under 1.0.0.
- "Live subscription" means status `trial`, `active`, `paused` or `past_due`.
- Store-wide reason codes: `stripe_plugin`, `gateway_missing`, `saved_cards`.

## Review Focus

1. **A subscription's own gateway was removed after sign-up** (for example, the stand-in id is no longer registered). It should give the reason `gateway_missing`, show "Invoice email" in the box, and count towards the banner. *(Task 1 test.)*
2. **A store with hundreds of live subscriptions.** The banner must not run the per-subscription check on every admin page load. The cached count is reused, and only the first load computes it. *(Task 3 test: second call does no recount.)*
3. **A paused subscription.** It still shows the Payment row, and it is counted, because it will renew later. *(Task 2/3 tests.)*
4. **A subscription first paid with Stripe that later paid a renewal with a different card.** `remember_card` copies the IDs to the parent, so the reason should still be `''` and the box should say "Card". *(Covered by the truth-rule loop in Task 2.)*
5. **The Action Scheduler is missing functions** (very old WooCommerce, or loaded late). `hourly_check` must not fatal. It reports a problem. *(Task 1 unit test: facts with `sweep_scheduled=false`.)*

---

### Task 1: Reason codes and readiness checks

**Files:**
- Modify: `src/Stripe/StripeGateway.php`. Add `renewal_reason()`, `can_renew()` (the public form of `any_available()`), `saved_cards_problem()` and `test_mode()`. Hook `ashbsb_invoice_reason`.
- Create: `src/Admin/Readiness.php`
- Test: `tests/unit/ReadinessTest.php`, `tests/integration/readiness.php`

**Interfaces (produces):**
- `StripeGateway::renewal_reason( Subscription $sub ): string`. Returns `''`, `not_stripe`, `stripe_plugin`, `gateway_missing`, `saved_cards` or `one_off`. It follows the spec's order, and must equal `''` exactly when `available($m) && reusable($m, $order)`.
- `StripeGateway::plugin_ok(): bool`. True when the version is supported and the helper class exists.
- `StripeGateway::can_renew(): bool`. Was `any_available()`. The existing callers keep using it.
- `StripeGateway::saved_cards_problem( array $methods ): bool`. True if any gateway that is turned on, or any of `$methods` (gateway ids used by live subscriptions), is a Stripe gateway with `is_saved_cards_enabled()` returning false.
- `StripeGateway::test_mode(): ?bool`. Reads the main `stripe` gateway's `testmode` setting. Returns null when there is no gateway.
- `Readiness::STORE_WIDE = array( 'stripe_plugin', 'gateway_missing', 'saved_cards' )`.
- `Readiness::evaluate( array $facts ): array<string,string>` (pure).
  - Facts keys: `plugin_ok` (bool), `stripe_present` (bool: `WC_STRIPE_VERSION` defined), `stripe_subs` (bool: some live subscription was paid with Stripe), `can_renew` (bool), `saved_cards_problem` (bool), `sweep_scheduled` (bool), `oldest_overdue` (?int timestamp), `now` (int), `has_products` (bool), `test_mode` (?bool).
  - Returns id → state for the ids `stripe_plugin`, `stripe_enabled`, `saved_cards`, `hourly_check`, `products`, `stripe_mode` (`stripe_mode` only when `stripe_present`), each `ok`, `problem` or `info`.
  - Manual-only rule: when `!stripe_present && !stripe_subs`, return `stripe_plugin => info` and omit `stripe_enabled` and `saved_cards`.
  - `hourly_check` is a problem when `!sweep_scheduled`, or when `oldest_overdue !== null && now - oldest_overdue > 3600`.
- `Readiness::facts(): array`. Gathers the facts on the WordPress side.
- `Readiness::checks(): array<int,array{id:string,state:string,label:string,fix_url:string}>`. Adds the copy from the spec and the URLs.
- `Readiness::live_ids(): int[]`. Live subscription IDs, via `wc_get_orders` with `meta_key Subscription::STATUS`, `meta_compare IN`.

- [ ] **Step 1: Write the failing unit test `tests/unit/ReadinessTest.php`.** It covers:
  - the all-good facts → every id `ok`, plus `stripe_mode` `info`
  - plugin missing with Stripe subscriptions → `stripe_plugin` problem, and `stripe_enabled`/`saved_cards` problem
  - the manual-only rule (keys absent, `stripe_plugin` info)
  - `can_renew=false` → only `stripe_enabled` is a problem
  - `saved_cards_problem` → `saved_cards` problem
  - not scheduled → `hourly_check` problem
  - overdue by 3601 s → problem, by 3599 s → ok
  - `has_products=false` → `products` problem
  - also asserts `Readiness::STORE_WIDE`
- [ ] **Step 2: Write the failing integration test `tests/integration/readiness.php`.** It uses `ashbsb_use_test_stripe()` and `ashbsb_use_test_bnpl()` and checks:
  - `renewal_reason` is `''` for a stand-in subscription, `one_off` for bnpl and `not_stripe` for `cheque`
  - `saved_cards` when `Ashbsb_Test_Stripe_Gateway::$saved_cards=false`
  - `gateway_missing` for a `stripe_gone` method
  - a loop over those cases asserting `('' === reason) === (Runner::payer($sub) instanceof AutoPayer)`
  - `Readiness::checks()` contains the ids in order, every label is non-empty, and every problem has a `fix_url`
  - unschedule `Schedule::SWEEP` → `hourly_check` problem, then reschedule
- [ ] **Step 3: Push to a `tmp/red-readiness` branch. CI is red:** the unit test fails because the class is missing, and integration fails on `renewal_reason`.
- [ ] **Step 4: Implement.** Use `as_get_scheduled_actions( array( 'group' => Schedule::GROUP, 'status' => 'pending', 'date' => gmdate( 'Y-m-d H:i:s', $now - 3600 ), 'date_compare' => '<=', 'per_page' => 1, 'orderby' => 'date', 'order' => 'ASC' ), 'ids' )`, guarded by `function_exists`.
- [ ] **Step 5: Push to the feature branch. CI is green.** Commit "Ready to renew: reason codes and checks". Delete the tmp branch.

### Task 2: Checklist on the settings tab and "Payment" row in the box

**Files:**
- Modify: `src/Admin/Settings.php`. `output()` prints `Readiness::render()` before the fields.
- Modify: `src/Admin/Readiness.php`. Add `render(): string`.
- Modify: `src/Admin/OrderBox.php`. Add the Payment row and the reason line.
- Modify: `assets/css/` admin stylesheet if one is enqueued on that screen. Otherwise use inline WordPress classes (`notice-inline`, dashicons).
- Test: `tests/integration/readiness-screens.php`

**Interfaces:**
- Consumes: Task 1.
- Produces:
  - `Readiness::render(): string`. A `<div class="ashbsb-ready">` with heading "Ready to renew" and a `<ul>` with one `<li data-check="{id}" data-state="{state}">` per check. Each item shows its state as text ("Ready", "Needs attention", "Info"), its label, and a "Fix it" link when there is a `fix_url`.
  - `Readiness::reason_text( string $code, WC_Order $order ): string`. Gives the copy from the spec. `not_stripe` uses `get_payment_method_title()`, with "a manual payment method" when that is empty. An unknown code or `''` with a manual payer gives "Another plugin chose invoice payments."
  - `Readiness::settings_url(): string` → `admin.php?page=wc-settings&tab=ashbsb`.

- [ ] **Step 1: Write the failing test.** It checks:
  - `Settings::output()` (buffered) contains `Ready to renew` and the `data-check` items
  - the box for an AutoPayer subscription contains `Card, charged automatically`
  - the box for saved cards off contains `Invoice email` and the saved-cards copy, with the settings URL
  - the box for bnpl contains "can't be charged again" and no settings link
  - the box for cheque contains `Paid with`
  - the box for a cancelled subscription has no Payment row
  - the box for a paused subscription has the row
  - a filter on `ashbsb_payer` that forces `ManualPayer` gives "Another plugin chose invoice payments."
  - the HTML is escaped: a payment method title `<b>X</b>` appears as `&lt;b&gt;`
- [ ] **Step 2: Red on the tmp branch. Step 3: implement. Step 4: green, commit "Ready to renew: checklist and Payment row".**

### Task 3: Banner

**Files:**
- Create: `src/Admin/Notice.php`
- Modify: `src/Plugin.php`. Call `Admin\Notice::register()` inside the admin block.
- Test: `tests/integration/readiness-notice.php`

**Interfaces:**
- `Notice::CACHE = 'ashbsb_affected'` (transient).
- `Notice::affected(): array{count:int, reason:string}`.
  - If `hourly_check` is a problem: count all live subscriptions, with reason `hourly_check`.
  - Otherwise: count live subscriptions where `! Runner::payer($sub) instanceof AutoPayer` and `renewal_reason()` is in `STORE_WIDE`. The reason is the most frequent code.
  - Cached for `10 * MINUTE_IN_SECONDS`.
- `Notice::flush(): void`. Hooked to `Subscription::CHANGED`, `woocommerce_update_options`, `activated_plugin` and `deactivated_plugin`.
- `Notice::should_show( ?WP_Screen $screen ): bool`.
- `Notice::html(): string`. Prints `<div class="notice notice-warning ashbsb-notice"><p>`. The copy uses `_n()`, the reason sentence and a "See what to fix" link to the settings URL.

- [ ] **Step 1: Write the failing test.** It checks:
  - shop manager plus a stand-in subscription with saved cards off → `affected()['count'] === 1`, `saved_cards` reason, and `html()` says "1 subscription" with the link
  - a cheque-only store → count 0
  - bnpl only → count 0
  - gateway `enabled='no'` but still registered → count 0
  - SWEEP unscheduled → count of all live subscriptions, with the hourly copy
  - `should_show` is false for a user without `manage_woocommerce`, false on screen id `woocommerce_page_wc-settings` when `$_GET['tab']==='ashbsb'`, true on `woocommerce_page_wc-orders`, and false on `edit-post`
  - cache: after `affected()`, a new affected subscription isn't counted until `Subscription::CHANGED` fires, and then it is
  - a cancelled subscription is never counted
  - a paused one is counted
- [ ] **Step 2: Red. Step 3: implement. Step 4: green, commit "Ready to renew: warning banner".**

### Task 4: Invoice note and docs

**Files:**
- Modify: `src/Renewal/ManualPayer.php`. After the existing note, `$why = (string) apply_filters( 'ashbsb_invoice_reason', '', $sub );` If it isn't empty, add the note `Sent as an invoice instead of charging the card: %s`.
- Modify: `src/Stripe/StripeGateway.php`. The `invoice_reason( $why, $sub )` filter callback returns `Readiness::reason_text()` only when the parent was paid with Stripe and the reason is not `''`/`not_stripe`.
- Modify: `readme.txt` and `README.md`. Mention the checklist and banner under Description/FAQ, and add changelog lines under 1.0.0.
- Modify: `docs/stripe-sandbox-checklist.md`. Add a row: "The checklist is all Ready on a configured sandbox."
- Test: `tests/integration/readiness-note.php`. Also update `tests/unit/ReadmeTest.php` if it pins the readme sections.

- [ ] **Step 1: Write the failing test.** It checks:
  - a stand-in subscription with saved cards off runs `Runner::request_payment` on a renewal → the renewal notes include "Sent as an invoice instead of charging the card" and the saved-cards text
  - a cheque subscription → no such note, but the existing "payment requested" note is still there
- [ ] **Step 2: Red. Step 3: implement plus docs. Step 4: green, including the readme unit test. Commit "Ready to renew: invoice note and docs".**

### Final

- Fresh whole-branch review on the most capable model (spec, plan and this Review Focus). Fix Critical/Important findings test-first, and list the Minor ones.
- Open a draft PR. CI must be green on the final commit.
