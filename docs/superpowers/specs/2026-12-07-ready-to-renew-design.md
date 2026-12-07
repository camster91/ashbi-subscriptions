# Ready to renew: setup checklist and invoice-fallback warnings

Status: approved by Cameron on 2026-12-07 ("Yes, go ahead"). It is part of the family-wide "elevate and simplify, easy setup first" work. Testimonials and Portfolio Grid are done; this is the third plugin.

## Intent

Renewals charge the customer's saved card only when four things are true:

- the WooCommerce Stripe plugin (10.0 or newer) is active
- a Stripe payment method is turned on
- Stripe's "saved cards" setting is on
- the customer paid with a method that can be charged again

If any one of these is false, `Runner::payer()` quietly picks `ManualPayer`, and the customer gets WooCommerce's invoice email instead of being charged. Nothing tells the store owner this happened. Market research named this as the most costly silent failure in the plugin.

The goal: a store owner can see at a glance that renewals will work, and is told plainly when they won't, why, and where to fix it.

## Goals

1. **"Ready to renew" checklist.** It sits at the top of WooCommerce → Settings → Subscriptions. Each line shows its result as text ("Ready" / "Needs attention" / "Info"), not by colour alone. Each failing line has a "Fix it" link.
2. **"Payment" row in the Subscription box** on a subscription's first order:
   - "Card, charged automatically", or
   - "Invoice email", followed by the reason.
3. **Warning banner** on WooCommerce admin screens. It shows when a store-wide problem would turn renewals into invoices (or stop them), and at least one subscription is affected. It says how many and links to the checklist.
4. **Order note on the renewal** whenever a renewal for a subscription first paid with Stripe is invoiced instead of charged. The note gives the reason.

## Non-goals

- No calls to Stripe or any other service. That rules out key checks, webhook checks and "test connection". Every check reads local state only (family rule: no remote calls).
- No change to how renewals are paid. The payer decision stays exactly as it is. This work only explains and reports it.
- No emails to the store owner, no automatic fixes, no new settings.
- No PayPal or other gateways. They stay manual, and the checklist says so where it matters.

## Anti-goals

- **A store that uses only manual payments must not be nagged.** Example: a shop using cheques or bank transfer with no Stripe at all. Invoices are what it wants.
- **A Klarna or Afterpay subscription must not trigger the banner.** It renews by invoice by design. Its box explains why; that's all.
- **The box must never disagree with what will actually happen.** "Card, charged automatically" must only appear when the renewal really would be charged.

## Constraints

- Minimum versions: WordPress 6.6, PHP 8.2, WooCommerce 9.0. HPOS on and off are both tested in CI.
- Prefix `ashbsb`, text domain `ashbi-subscriptions`, namespace `Ashbi\Subscriptions`.
- Plugin Check must stay clean (strict).
- Everything stays escaped.
- Capabilities:
  - The banner shows only to users with `manage_woocommerce`.
  - The checklist sits behind WooCommerce's settings capability.
  - The Subscription box keeps the order screen's capability.
- `StripeGateway` stays the only code that touches the Stripe plugin.
- Plain-English copy, British spelling as the plugin already uses ("organise", "licence").
- Version stays 1.0.0 (unreleased, no tags). Changelog lines go under 1.0.0.

## Approaches considered

1. **Checklist, per-subscription reason, banner and note, all computed locally on page load (chosen).** It is cheap and always current, and it has no stored state to go stale.
2. **Hourly "health" record saved by the sweep, read by the screens.** Rejected. It is stale by up to an hour, it is extra stored state, and it would hide a fix the owner just made.
3. **Dashboard widget only.** Rejected. It is easy to miss, and it doesn't explain individual subscriptions.

## Design

### Readiness checks (`src/Admin/Readiness.php`, new)

`Readiness::checks(): array`. Each item has:

- `id`
- `state`: `ok`, `problem` or `info`
- `label`: one plain sentence
- `fix_url`: an admin URL, or empty

The checks, in display order:

| id | Ready when | Problem text (gist) | Fix link |
|---|---|---|---|
| `stripe_plugin` | `WC_STRIPE_VERSION` is defined and ≥ `StripeGateway::MIN_VERSION`, and `WC_Stripe_Order_Helper` exists | "Install and activate WooCommerce Stripe Gateway 10.0 or newer. Until then, renewals are sent as invoice emails." (Says "update" if the plugin is too old.) | `plugins.php` |
| `stripe_enabled` | some Stripe gateway is turned on and can renew (today's private `any_available()`, made public as `StripeGateway::can_renew()`) | "Turn on Stripe card payments, so new customers can subscribe with a card. (Existing card subscriptions keep renewing.)" | `admin.php?page=wc-settings&tab=checkout&section=stripe` |
| `saved_cards` | every Stripe gateway that is turned on, or that a live subscription uses, has saved cards on (or no such setting) | "Turn on Saved cards in the Stripe settings. Without it no card is kept, so renewals are invoiced." | same Stripe settings URL |
| `hourly_check` | `Schedule::SWEEP` is scheduled and no pending `ashbsb` action is more than 1 hour overdue | "The hourly renewal check isn't running. WordPress background tasks may be off (WP-Cron)." | `admin.php?page=wc-status&tab=action-scheduler&s=ashbsb&status=pending` |
| `products` | at least one product has `Plan::ENABLED` = `yes` | "No product offers Subscribe and save yet." | `edit.php?post_type=product` |
| `stripe_mode` (info) | always `info` when the Stripe plugin is present | "Stripe is in test mode: no real cards are charged." / "Stripe is in live mode." | Stripe settings URL |

Notes:
- `stripe_enabled` and `saved_cards` run only when `stripe_plugin` passes; otherwise they show as `problem` with "Needs the Stripe plugin first".
- **Gateway on/off does not stop renewals.** The payer reads the subscription's own gateway with `available()` and `reusable()`, and never its on/off switch. So `stripe_enabled` is about new sign-ups only: it can be a checklist problem, but it never counts towards the banner and never appears as a renewal reason. *(Settled from the truth rule; see the builder check.)*
- **Manual-only stores.** If the Stripe plugin is not active and no live subscription was paid with a Stripe method, `stripe_plugin`, `stripe_enabled` and `saved_cards` collapse into one `info` line: "Automatic card renewals need the WooCommerce Stripe Gateway plugin. Without it, every renewal is sent as an invoice email." *(Builder's call, from the anti-goal.)*
- "Live subscription" means status `trial`, `active`, `paused` or `past_due`, here and below.
- `stripe_mode` comes from the gateway's own `testmode` setting. No keys are read or shown.

`products` is a setup step, not a renewal risk, so it never counts towards the banner.

### Why a subscription renews by invoice (`StripeGateway::renewal_reason( Subscription ): string`, new)

It returns a reason code. `''` means it would be charged automatically. It mirrors `payer()` exactly, in this order:

1. The first order's method isn't Stripe → `not_stripe`.
2. The plugin is missing or too old (or `WC_Stripe_Order_Helper` is missing) → `stripe_plugin`.
3. The subscription's own gateway is not registered, or lacks the renewal methods → `gateway_missing` ("The Stripe payment method this subscription used is no longer available.").
4. The method is not reusable and no saved method is on the order → `one_off` (before saved cards, so a Klarna subscription is never blamed on a store setting).
5. That gateway's saved cards are off → `saved_cards`.

These are the same checks `available()` and `reusable()` make, so the code is `''` exactly when the payer charges automatically. Store-wide codes are `stripe_plugin`, `gateway_missing` and `saved_cards`.

**Truth rule.** The box decides "card vs invoice" from `Runner::payer( $sub ) instanceof AutoPayer`, which is the real decision, and uses `renewal_reason()` only for the explanation. If the payer is manual but the reason is `''` (another plugin changed the `ashbsb_payer` filter), the reason reads "Another plugin chose invoice payments."

Copy:

| Code | Shown text |
|---|---|
| `not_stripe` | "Paid with %s, which renews by invoice." (%s is the order's payment method title) |
| `one_off` | "Paid with a method that can't be charged again (such as Klarna or Afterpay)." |
| others | the matching checklist problem text, plus a link to the checklist |

### Subscription box

`OrderBox::html()` gets a new row, **Payment**, after "Renews". It is shown for subscriptions that aren't ended. Its value is one of:

- "Card, charged automatically"
- "Invoice email" plus a line with the reason

The reason line links to the checklist when the reason is store-wide.

### Banner (`src/Admin/Notice.php`, new)

It shows on `admin_notices` only when all of these are true:

- the current user has `manage_woocommerce`
- the screen is a WooCommerce screen: an id starting with `woocommerce_page_`, `edit-shop_order`, `shop_order`, `product` or `edit-product`, or the Dashboard
- the screen is not the Subscriptions settings tab itself, where the checklist already shows
- `affected() > 0`

`affected()` works out which subscriptions are at risk. It goes subscription by subscription, so it agrees with the box:
- If `hourly_check` fails: every live subscription.
- Otherwise: live subscriptions whose payer is manual and whose `renewal_reason()` is a store-wide code. Klarna/Afterpay (`one_off`), non-Stripe (`not_stripe`) and the `stripe_enabled` switch never count.

The count is cached in a transient for 10 minutes. It is cleared on `Subscription::CHANGED` and when the Subscriptions, Stripe or plugin settings are saved (`woocommerce_update_options`, `activated_plugin`, `deactivated_plugin`). The banner names the most common store-wide reason.

Copy: "Ashbi Subscriptions: %d subscriptions will be sent invoice emails instead of being charged, because %s. [See what to fix]". Pluralised. For the hourly check: "…%d subscriptions won't renew on time, because the hourly renewal check isn't running."

The banner is not dismissible. It goes away as soon as the problem is fixed, and it never shows for manual-only stores or one-off methods. *(Builder's call — revisit if Cameron wants a dismiss button.)*

### Order note on invoiced renewals

`ManualPayer::pay()` asks a new filter `ashbsb_invoice_reason` (default `''`). `StripeGateway` answers it with the text for `renewal_reason()`, but only when the first order was paid with Stripe, so it is never `not_stripe`. When the answer is non-empty, the renewal gets an extra note: "Sent as an invoice instead of charging the card: %s". The existing "payment requested" note stays.

### Copy

All new strings are plain, at about grade 8, and translatable. "Stripe" means the WooCommerce Stripe Gateway plugin.

## Testing (test-first; every test fails before its code exists)

- **Unit (phpunit, stubs):**
  - the check order and states for each combination of Stripe present/old/missing, gateway on/off and saved cards on/off
  - the overdue logic of the hourly check, given a fixed "now"
  - the reason-to-copy mapping
- **Integration (wp-env, stand-in Stripe gateway from `helpers.php`, HPOS on and off):**
  - checklist output on the settings tab
  - the box shows "Card…" exactly when `Runner::payer()` is `AutoPayer`, across every reason
  - the box text for each reason
  - the banner shows / doesn't show for: admin vs shop manager without `manage_woocommerce`, a manual-only store, a one-off-only store, saved cards off on the subscription's own (stand-in) gateway with one Stripe subscription, Stripe gateway switched off (box still says "Card…", no banner), the hourly check unscheduled, and the settings tab itself
  - the count is right, and the cache is cleared when a subscription changes
  - the invoiced renewal note appears for a Stripe subscription with saved cards off, and not for a cheque subscription
- CI stays four-green: lint and unit, integration with HPOS on/off, WooCommerce missing, and strict Plugin Check.

## Builder check (2026-12-07)

A fresh reviewer found that turning a Stripe gateway off doesn't stop renewals, that saved cards are read per gateway, and that a count by first-order method would include Klarna. It also asked about manual-only stores. All four were settled from the truth rule and the anti-goals, and are reflected above.

## Left to the builder

- Exact markup and CSS for the checklist. Use the shared UI kit's admin styles where they fit, and WordPress dashicons for the marks.
- How to find overdue actions (`as_get_scheduled_actions` with `date` and `date_compare`).
- Making `any_available()` public under a clear name.

## Changes after the fresh review (2026-12-07)

These replace the matching parts above.

- **New checklist line, `payment_methods`.** It sits after `saved_cards`. It shows a problem when a live subscription uses a Stripe method whose gateway is gone, and it names that method. Every banner reason now has a checklist line to fix.
- **The hourly check waits for Action Scheduler's own past-due time** (`action_scheduler_pastdue_actions_seconds`, a day by default) before calling a job late. Quiet stores only run background tasks when someone visits, so a job a few hours late overnight is normal. A "won't renew on time" count is trusted for one minute only.
- **The count is kept in the option `ashbsb_affected`, not a transient.** The option holds the count, the reason, the payment methods live subscriptions use, and when it was made.
  - A subscription change marks the count stale. The banner keeps showing the last count, and one background `ashbsb_recount` job counts again.
  - Saving WooCommerce settings or the Stripe plugin's settings (the `woocommerce_stripe_settings` option), switching a plugin on or off, or updating a plugin clears the count. The next page then counts again.
  - Counts older than 10 minutes are counted again.
  - The checklist always uses an up-to-date count.
- **Klarna and Afterpay renewals don't get the "instead of charging the card" note.**
- **The "Install Stripe" link** falls back to the Plugins screen for users who can't install plugins.
