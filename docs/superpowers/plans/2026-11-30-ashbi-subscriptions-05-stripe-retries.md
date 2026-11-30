# Ashbi Subscriptions: Plan 5 of 7, Stripe, retries, past due

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Renewals paid by card are charged automatically through the official WooCommerce Stripe plugin. Failed charges are retried after 1, 3 and 5 days (setting); then the subscription is past due and nothing more is charged until the customer pays. When the bank asks for approval, the customer gets a pay link. Manual renewals left unpaid also stop at past due.

**Architecture:** `Stripe\StripeGateway` is the only code that touches the Stripe plugin: it checks the plugin is active and new enough, forces card saving on subscription checkouts, copies the saved card onto renewal orders, and calls the plugin's own `process_subscription_payment()`. `Renewal\AutoPayer` (a `Payer`) charges through a `Stripe\Charger` interface (`StripeGateway` in production, a fake in tests) and reads the outcome; `Renewal\Retries` schedules and runs retries; `Renewal\PaymentEvents` reacts to renewal orders being paid. `Runner` stops renewing while an earlier renewal is unpaid.

**Tech Stack:** As before, plus WooCommerce Stripe Gateway 11.2 locally and in CI (`.wp-env.json`). No Stripe network calls in tests.

**Spec:** "Renewals" (Stripe, failed payment, retries), "Admin" (emails: payment failed, action needed).

## Global Constraints

- All earlier constraints hold. No card data is ever stored or read by this plugin; only the Stripe plugin's own customer and payment-method IDs are copied between orders through its order helper.
- `past_due` is **not** billable: no renewal orders and no charges while past due. A subscription with an unpaid renewal (pending, failed, on-hold) is never renewed again; at its next date it becomes past due.
- Paying the outstanding renewal (any way: retry, pay link, admin) moves past due back to active and rolls the next date forward to the future (no catch-up charges).
- Retries only for automatic payments; at most the configured count (default `1,3,5` days after the first failure, each 1–14, max 5 retries); never after a cancel, pause, or once paid.
- Falls back to manual renewal when the Stripe plugin is missing, too old (< 9.0), or its gateway lacks the methods used.

## Review Focus

1. **Charged twice.** A retry and a customer paying the pay link at the same moment; a retry job running after the order was paid: never a second charge. Pinned in Task 3.
2. **Charged after cancel or pause.** A retry queued before a cancel/pause does nothing. Pinned in Task 3.
3. **Stacked renewals.** A weekly plan with 5-day retries or an unpaid manual invoice never gets a second unpaid renewal. Pinned in Task 1.
4. **Stripe plugin missing or changed.** Deactivated, too old, or methods renamed: manual renewal, no fatal. Pinned in Task 2.
5. **Back to active.** Paying a past-due renewal reactivates with a future next date and exactly one renewal job. Pinned in Task 1.

---

### Task 1: Past due and unpaid renewals

**Files:** Modify `src/Domain/Status.php` (`is_billable`: trial and active only), `tests/unit/StatusTest.php`, `src/Renewal/Runner.php`, `src/Subscription.php` (`unpaid_renewal_id(): int`). Create `src/Renewal/PaymentEvents.php`, `src/Emails/PaymentFailed.php` + templates. Tests `tests/integration/past-due.php`, update `runner.php`.

- `Subscription::unpaid_renewal_id(): int` — newest renewal with status pending, failed or on-hold, else 0.
- `Runner::run`: billable and due but `unpaid_renewal_id() > 0` → `move_to( past_due, 'renewal #N is unpaid' )`, no new order.
- `PaymentEvents::register()` — on `woocommerce_payment_complete`, `woocommerce_order_status_processing`, `woocommerce_order_status_completed` for a renewal order: unschedule its retries; if the subscription is past due → `move_to( active, 'renewal #N paid' )`; if its next date is not in the future, roll it forward from the due date (`Runner::roll_forward()`).
- `PaymentFailed` email (`ashbsb_payment_failed`): sent on `→ past_due`, with the unpaid order's pay link.

### Task 2: Stripe gateway adapter

**Files:** Create `src/Stripe/Charger.php` (interface `charge( WC_Order $renewal ): string` returning `paid|failed|action_needed|pending`), `src/Stripe/StripeGateway.php`, `src/Renewal/AutoPayer.php`, `src/Emails/ActionNeeded.php` + templates. Modify `src/Plugin.php`, `.wp-env.json` (add the Stripe plugin). Test `tests/integration/stripe.php`.

- `StripeGateway::available(): bool` — `WC_STRIPE_VERSION` ≥ 9.0, the gateway for the order's method is registered, and has `process_subscription_payment` and `prepare_order_source`.
- `StripeGateway::is_stripe( string $method ): bool` — `stripe` or `stripe_*`.
- `StripeGateway::force_save( bool $save, $order_id ): bool` on `wc_stripe_force_save_payment_method` — true when the order (or, with no order, the cart) has a subscription.
- `StripeGateway::copy_card( WC_Order $parent, WC_Order $renewal ): void` — customer and source IDs through `WC_Stripe_Order_Helper`.
- `StripeGateway::charge()` — copies the card, calls `process_subscription_payment( total, renewal )`, reads the result: order paid → `paid`; the plugin's authentication-required action fired → `action_needed`; order pending → `pending`; else `failed`.
- `AutoPayer` (selected by `Runner::payer()` through `ashbsb_payer` when the renewal uses Stripe and `available()`; charger filterable via `ashbsb_charger` for tests): `paid` → nothing more; `action_needed` → `ActionNeeded` email with pay link; `failed` → `Retries::after_failure()`; `pending` → note.

### Task 3: Retries

**Files:** Create `src/Renewal/Retries.php`. Modify `src/Admin/Settings.php` (`ashbsb_retry_days`, default `1,3,5`), `src/Renewal/Schedule.php` (register `ashbsb_retry`). Test `tests/integration/retries.php`.

- `Settings::retry_days(): int[]` — parsed, each 1–14, ascending, at most 5.
- `Retries::after_failure( WC_Order $renewal ): void` — attempt count in `_ashbsb_retry_count`; if a retry is left, schedule `ashbsb_retry` `[ renewal id ]` at first-failure + days[count]; otherwise `move_to( past_due )`.
- `Retries::run( int $renewal_id ): void` — under `Mutex` `pay-{id}`: fresh renewal; stop if paid, cancelled, or its subscription isn't active/trial; else charge again through the payer's charger and handle the outcome the same way.

## Done when

Stripe renewals charge once, failures retry then stop at past due, approval requests reach the customer, unpaid manual renewals stop at past due, paying reactivates; all tests pass locally (both modes) and in CI.
