# Ashbi Subscriptions: Plan 3 of 7, Starting subscriptions and admin

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** When a checkout with a subscription is paid (or accepted, for manual gateways), its order becomes the subscription: status, schedule, next payment date and the terms the shopper saw. Store owners find subscriptions in a "Subscriptions" view on the Orders screen and manage each one from a box on the order. Nothing is charged yet (plan 4).

**Architecture:** `Checkout\OrderCapture` copies the cart's choice onto the order at checkout (classic and Store API). `Checkout\Starter` turns a paid order into a `Subscription` (plan 1) exactly once, under the plan 1 `Mutex`. `Admin\OrdersList` adds the view and a column to both order screens (HPOS and posts). `Admin\OrderBox` shows the subscription on its order and applies admin actions through `Subscription::move_to()`.

**Tech Stack:** As before. Local verification on WordPress 7.1.5 + WooCommerce 11.3.1 (SQLite) with `php /home/claude/wplocal/wpeval.php <file>` and `php /home/claude/wplocal/hpos.php yes|no`; then CI.

**Spec:** `docs/superpowers/specs/2026-11-26-ashbi-subscriptions-v1-design.md` — "The subscription is the first order", "Admin".

## Global Constraints

- All earlier constraints hold (new code only, `ashbsb` prefix, `_ashbsb_` meta, order CRUD only, no custom tables or CPTs, forbidden names, UTC storage, sanitize in / escape out, nonce + capability on every admin write).
- A subscription is started at most once per order, only for an order with a customer account, and only when the order reaches `processing` or `completed` (or `payment_complete` fires).
- Terms stored on the subscription are exactly the sentence shown at checkout.
- Admin actions only through `Subscription::move_to()` and its setters; capability `edit_shop_orders`.
- Cancelled and expired can never be restarted from the admin box.

## Review Focus

1. **Started twice.** `payment_complete` and the status change to `processing` fire in the same request, and webhooks can repeat; exactly one start, one note. Pinned in Task 2.
2. **Plan changed between checkout and payment.** A manual-payment order paid days later must start with the frequency, trial and terms the shopper agreed to, not the product's current settings. Pinned in Tasks 1 and 2.
3. **Guest or account-less orders.** An order with no customer (e.g. created in admin) never becomes a subscription; the owner sees why in a note. Pinned in Task 2.
4. **Admin date in the store's time zone.** A store in Toronto typing "Dec 15" gets a next payment of Dec 15 in Toronto, stored as UTC. Pinned in Task 4.
5. **Forged admin requests.** Actions without WooCommerce's order nonce or without `edit_shop_orders` change nothing; an unknown action changes nothing. Pinned in Task 4.

---

## Order data added in this plan

| Where | Key | Value |
| --- | --- | --- |
| Line item | `_ashbsb_frequency` | frequency key of a subscription line |
| Order | `_ashbsb_checkout_terms` | the terms sentence shown at checkout |
| Order | `_ashbsb_checkout_trial` | free trial days agreed at checkout (int) |

After `Starter` runs, the order carries plan 1's `Subscription` meta (`_ashbsb_status`, `_ashbsb_frequency`, …).

---

### Task 1: Capture the choice on the order at checkout

**Files:** Create `src/Checkout/OrderCapture.php`. Modify `src/Cart/CartRules.php` (extract `terms_for_cart( WC_Cart $cart ): string`, used by `print_checkout_terms()`), `src/Plugin.php`. Test `tests/integration/capture.php`.

**Interfaces:**
- `CartRules::terms_for_cart( WC_Cart $cart ): string` — '' without a subscription; otherwise the same sentence `print_checkout_terms()` prints.
- `OrderCapture::register(): void` — `woocommerce_checkout_create_order_line_item` (line meta), `woocommerce_checkout_create_order` and `woocommerce_store_api_checkout_update_order_meta` (order meta).
- `OrderCapture::line_item( WC_Order_Item_Product $item, string $key, array $values ): void` — adds `_ashbsb_frequency` when `$values['ashbsb']['frequency']` is set.
- `OrderCapture::order( WC_Order $order ): void` — when the cart has a subscription: `_ashbsb_checkout_terms` = `terms_for_cart()`, `_ashbsb_checkout_trial` = `CartRules::trial_of()`.
- `OrderCapture::frequency_of( WC_Order $order ): ?string` — the first line's `_ashbsb_frequency`.

- [ ] Test (logged-in customer, real cart): classic `WC()->checkout()->create_order()` and a Store API checkout each produce an order whose subscription line has `_ashbsb_frequency = 2_week`, whose one-time line has none, and whose `_ashbsb_checkout_terms` equals the sentence shown in the cart; trial cart stores `_ashbsb_checkout_trial = 14`; a cart without a subscription stores nothing.
- [ ] Run → fail; implement; run (HPOS yes/no); commit `feat: save the subscription choice on the order at checkout`.

### Task 2: Start the subscription when the order is paid

**Files:** Create `src/Checkout/Starter.php`. Modify `src/Plugin.php`. Test `tests/integration/start.php`.

**Interfaces:**
- `Starter::register(): void` — `woocommerce_payment_complete`, `woocommerce_order_status_processing`, `woocommerce_order_status_completed` → `Starter::maybe_start( int $order_id )`.
- `Starter::maybe_start( int $order_id, ?DateTimeImmutable $now = null ): ?Subscription` — under `Mutex` key `start-{id}`, re-reads the order; returns the existing subscription if already started; returns `null` (no change) when the order has no subscription line or is a renewal; returns `null` and adds the note "Not started as a subscription: the order has no customer account." when `get_customer_id()` is 0 (once). Otherwise `Subscription::start()` with: frequency from `OrderCapture::frequency_of()`, anchor = day of month of `$now` in UTC, terms = `_ashbsb_checkout_terms`, and
  - trial > 0 → status `trial`, `trial_end` = `$now + trial days`, next payment = `trial_end`;
  - else status `active`, next payment = `Frequency::next( $now, anchor )`.
- Shows the terms on the order-received page and in My Account → order view: `woocommerce_order_details_after_order_table` prints `<p class="ashbsb-terms">` with the escaped terms when the order is a subscription.

- [ ] Test: paid 2-week order (`$now` fixed at 2027-01-31 10:00 UTC) → active, anchor 31, next 2027-02-14 10:00; monthly order at the same time → next 2027-02-28 10:00; trial 14 → status trial, next and trial_end 2027-02-14; `payment_complete()` followed by `update_status( 'processing' )` and a second `maybe_start()` → one subscription, one "Subscription started" note (Review Focus 1); product plan changed to 1_month and 0 % after checkout, order paid later → still 2_week with the original terms (Review Focus 2); customer 0 → null, one explanatory note after two calls (Review Focus 3); order without subscription lines → null, no notes; a renewal order (has `_ashbsb_parent_id`) → null; pending and on-hold orders don't start; order details output contains the escaped terms.
- [ ] Run → fail; implement; run (HPOS yes/no); commit `feat: start the subscription when its first order is paid`.

### Task 3: "Subscriptions" view and status column on the Orders screen

**Files:** Create `src/Admin/OrdersList.php`. Modify `src/Plugin.php`. Test `tests/integration/orders-list.php`.

**Interfaces:**
- `OrdersList::register(): void` — HPOS: `views_woocommerce_page_wc-orders`, `woocommerce_order_list_table_prepare_items_query_args`, `manage_woocommerce_page_wc-orders_columns`, `manage_woocommerce_page_wc-orders_custom_column`. Posts: `views_edit-shop_order`, `request`, `manage_edit-shop_order_columns`, `manage_shop_order_posts_custom_column`.
- `OrdersList::is_filtering(): bool` — `$_GET['ashbsb'] === 'subscriptions'` (read-only screen filter; sanitized).
- `OrdersList::filter_args( array $args ): array` / `OrdersList::filter_request( array $vars ): array` — when filtering, add `meta_key => _ashbsb_status` with `meta_compare => EXISTS` (posts: `meta_key` + `meta_compare`).
- `OrdersList::views( array $views ): array` — adds a "Subscriptions (N)" link (`N` from a capped count query), marked current when filtering.
- `OrdersList::column_html( WC_Order $order ): string` — a status badge (`Active`, `Free trial`, `Paused`, `Payment failed`, `Cancels at period end`, `Cancelled`, `Ended`) plus "Next: <date in store time zone>", or "Renewal of #123" linking to the parent for renewal orders, or '' otherwise. `OrdersList::label( string $status ): string` gives the badge text.

- [ ] Test: two subscriptions, one renewal and one plain order; `filter_args()` with the filter on returns args that, passed to `wc_get_orders`, list exactly the two parents (HPOS yes and no); off → args unchanged; `views()` contains `Subscriptions <span class="count">(2)</span>`; `column_html()` shows the badge and next date, the renewal link, and '' for the plain order; `label()` covers all seven statuses.
- [ ] Run → fail; implement; run; commit `feat: subscriptions view and status column on the orders screen`.

### Task 4: Subscription box on the order

**Files:** Create `src/Admin/OrderBox.php`. Modify `src/Plugin.php`. Test `tests/integration/order-box.php`.

**Interfaces:**
- `OrderBox::register(): void` — `add_meta_boxes` on `wc_get_page_screen_id( 'shop-order' )` (box `ashbsb-subscription`, side), and `woocommerce_process_shop_order_meta` (WooCommerce has checked its order nonce there) → `OrderBox::save( int $order_id )` when `current_user_can( 'edit_shop_orders' )`.
- `OrderBox::html( WC_Order $order ): string` — for a subscription: status badge, frequency (`Terms::label`), next payment (store time zone), trial end / pause until when set, terms, renewal order links, and controls: a select `ashbsb_action` with only the moves `Status::can_move()` allows from the current status (`pause` → paused, `resume` → active, `cancel_end` → pending_cancel, `cancel_now` → cancelled) and a date input `ashbsb_next_date` (`Y-m-d`, store time zone). For a renewal: "Renewal of #N". Otherwise ''.
- `OrderBox::apply( Subscription $sub, string $action, string $next_date ): array` — the testable core; returns a list of plain-text results. Unknown actions are ignored. `resume` sets next payment to `Frequency::next( now, anchor )` when the stored one is in the past. A valid `next_date` (today or later in the store time zone) sets the next payment to that date at the current next payment's local time of day (or 09:00 local when none), converted to UTC; invalid or past dates are refused with a message. Every change adds an order note naming the user.

- [ ] Test: html for an active subscription lists `pause`, `cancel_end`, `cancel_now` and not `resume`; cancelled lists no actions and no date input; `apply( pause )` → paused; `apply( resume )` with a past next payment → active and next in the future; `apply( cancel_end )` → pending_cancel; `apply( 'bogus' )` → no change; with `timezone_string = America/Toronto`, next payment 2027-01-31 15:00 UTC (10:00 Toronto) and `next_date = 2027-02-15` → stored `2027-02-15 15:00:00` (Review Focus 4); `next_date = yesterday` → refused, unchanged; `save()` as a user without `edit_shop_orders` → no change, and `save()` as a shop manager with `$_POST` values → applied (Review Focus 5); cancelled subscription + `resume` → refused.
- [ ] Run → fail; implement; run (HPOS yes/no); commit `feat: subscription box on the order`.

## Done when

Paid checkouts become subscriptions exactly once with the agreed terms; the Orders screen lists them in both storage modes; the order box shows and safely changes them; all tests pass locally (HPOS on and off) and in CI; Plugin Check zero errors.
