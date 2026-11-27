# Ashbi Subscriptions v1: design

Date: 2026-11-26, revised 2026-11-27 (WooCommerce orders instead of custom tables). Status: approved by Cameron.

## Why

Cameron wants a family of free Ashbi plugins on WordPress.org, each one separate and each one Ashbi's own work. The current Ashbi Subscriptions is a fork of WPSubscription and shares its folder, namespace, hooks and data. This design replaces it with a new plugin written from scratch. It should be simple and let WooCommerce do the heavy lifting.

## Goals

- A new plugin, newly written. Nothing is copied from the fork or from WPSubscription. The fork is a reference for behaviour only.
- Built on WooCommerce orders: no custom tables, no custom post types.
- Small enough to test properly: simple products, Stripe saved cards, manual renewal as the fallback.
- Customers can skip, pause or cancel in two clicks.
- Never charge twice. Never charge after a cancel.
- Same looks as the other Ashbi plugins (the Ashbi UI kit, prefix `ashbsb`).
- Passes Plugin Check with zero errors.

## Not in v1

PayPal, variable products, mixing different frequencies in one cart, plan switching, sign-up fees, instalments, recurring coupons, reports, a REST API, and an importer from the fork.

## Must never happen

- A double charge, or a charge after cancellation.
- A cancel button that looks like it worked but didn't.
- Upsells, tracking, outside services or a required account with Ashbi.
- Sharing any name, hook, option or meta key with the fork or with WPSubscription.

## Approaches considered

1. Rename the fork in two steps. Rejected: still a derivative work.
2. Rebuild and match every fork feature. Rejected: months before anything ships.
3. **Rebuild with a small v1 (chosen).**
4. Manual renewals only. Rejected: stores expect saved-card renewals.

Within 3, Cameron chose **WooCommerce orders as the subscription record** over custom tables, so WooCommerce handles storage, admin screens, emails, tax, stock and reports.

## Identity

| Item | Value |
| --- | --- |
| Name | Ashbi Subscriptions |
| Slug, folder, text domain | `ashbi-subscriptions` |
| PHP namespace | `Ashbi\Subscriptions` |
| Prefix (options, hooks, meta, CSS) | `ashbsb` (meta keys start `_ashbsb_`) |
| Requires | WordPress 6.6, PHP 8.2, WooCommerce 9.0 (HPOS declared) |
| License | GPL-2.0-or-later |

## How it works

### The subscription is the first order

- The first (parent) order holds the subscription in order meta:

| Meta key | Value |
| --- | --- |
| `_ashbsb_status` | `trial`, `active`, `paused`, `past_due`, `pending_cancel`, `cancelled`, `expired` |
| `_ashbsb_frequency` | e.g. `2_week`, `1_month`, `1_year` |
| `_ashbsb_anchor_day` | 1–31, so month-end dates don't drift |
| `_ashbsb_next_payment` | UTC `Y-m-d H:i:s`, empty when none |
| `_ashbsb_trial_end` | UTC, optional |
| `_ashbsb_pause_until` | UTC, optional |
| `_ashbsb_terms` | the terms sentence the customer agreed to |
| `_ashbsb_terms_accepted` | UTC time of checkout |

- Each renewal is a normal WooCommerce order copied from the parent (same items, prices, addresses, customer, payment method and saved token), with `_ashbsb_parent_id` pointing at the parent. It shows in Orders, reports, tax and stock like any order.
- History is written as order notes on the parent order.
- All reads and writes go through `wc_get_order()` and order CRUD, so HPOS on and off both work.

### Selling

- A "Subscription" section on simple products: on/off, offered frequencies (every 1–4 weeks, every 1–3 months, yearly), a subscribe-and-save discount (%), optional free trial days.
- Product page buy box: "One-time purchase" or "Subscribe and save", with frequency pills. Styled with the kit looks.
- **One subscription per order.** Every subscription item in a cart must use the same frequency. If a shopper adds one with a different frequency, the cart shows a clear notice and keeps the first. One-time items can be mixed in, but they're left out of renewals.
- Cart and checkout show the terms in plain words ("$19.80 every 2 weeks until you cancel"). Classic and block checkout.
- An account is required at checkout when the cart has a subscription.

### Renewals

- Action Scheduler runs one job per subscription at its next payment time.
- The job: confirm the status allows billing, take the lock for that billing date, create the renewal order, then pay it.
- **Lock:** one `_ashbsb_lock_{$parent_id}_{$date}` row in the options table, created with `INSERT IGNORE` (not `add_option()`, which uses `ON DUPLICATE KEY UPDATE` and can tell two racing jobs they both won). Only the job that inserted the row continues; a second job for the same date stops. Status changes take a short `_ashbsb_mutex_sub-{id}` lock the same way. Locks with an attached order are kept; locks without one can be released after a failure before the order exists.
- **Stripe:** charge the saved card off-session through the official WooCommerce Stripe plugin's own classes, isolated in one adapter with a version check. If the bank asks for approval, the order stays pending and the customer gets the pay link. If the adapter check fails, fall back to manual renewal.
- **Any other gateway:** manual renewal. The order is created pending and WooCommerce's own customer invoice email is sent.
- Failed payment: retry after 1, 3 and 5 days (setting), then `past_due`. No more charges until paid.
- Reminder email three days before each renewal (setting).

### Customer account

A "Subscriptions" page under My Account: next order date, shipping, payment method, and four actions.

- Skip next order, pause for 1–3 periods (auto-resume) or resume, cancel (two clicks, ends at period end, optional reason, receipt email with a reference), and change the saved Stripe card.

### Admin

- Orders screen: a "Subscriptions" view listing parent orders, with a status column.
- On each parent order: a "Subscription" box with status, next payment, frequency, renewal orders, and actions (cancel, pause, resume, change next date).
- Settings under WooCommerce → Settings → Subscriptions: retries, reminder email, storefront look and accent.
- Emails as WooCommerce email classes: renewal reminder, payment failed, action needed, paused, cancelled.
- Privacy: WooCommerce's order exporter and eraser already cover order meta. Uninstall removes our options and scheduled jobs; order data stays (it's the store's order history).

## Testing

- Unit tests for date maths and status rules.
- Integration tests on real WordPress and WooCommerce (wp-env), HPOS on and off, classic and block checkout, with a fake Stripe adapter.
- Tests come before any renewal, cancel or retry code.
- Plugin Check in CI.
- **Cameron runs** a Stripe sandbox checklist on a test store before any release.

## Build order

1. Skeleton, date maths, status rules, subscription on an order, lock, CI.
2. Product section, buy box, cart rules, checkout terms.
3. Creating the subscription from checkout, admin view and order box.
4. Renewal engine with locks, manual renewal, emails.
5. Stripe adapter, retries, action-needed flow.
6. Customer account page.
7. Looks settings, readme, directory art, sandbox checklist.

## Calls I made (correct any)

- Account required at checkout for subscriptions.
- Cancel defaults to end of period.
- Reminder email three days before renewal, on by default.
- Mixed frequencies in one cart are refused with a notice, not split.

## Open decisions for Cameron

1. **Repo:** `camster91/ashbi-subscriptions` is taken by the fork. Rename the fork's repo to `ashbi-subscriptions-classic` and create a fresh `ashbi-subscriptions`, or keep the fork and create `ashbi-subscriptions-next`.
2. **Test store** for the Stripe sandbox checklist.
