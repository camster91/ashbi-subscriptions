# Ashbi Subscriptions — Plan 6: My Account page

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A "Subscriptions" page under My Account where customers see their subscriptions and can skip, pause (1–3 periods), resume, cancel (two clicks, optional reason) or undo a cancel, pay a past-due renewal, and change their saved Stripe card.

**Architecture:** One WooCommerce account endpoint (`subscriptions`, optional ID for one subscription). All changes go through `Account\Actions::apply()`, a pure function of (subscription, user, action, input) that checks ownership and returns a problem or `''`; `Account\Handler` only reads the POST, checks the nonce and redirects. Templates are overridable like WooCommerce's (`yourtheme/woocommerce/myaccount/ashbsb-*.php`).

**Tech Stack:** PHP 8.2, WordPress 6.6+, WooCommerce 9.0+ account endpoints and payment tokens; integration tests via `wp eval-file` (HPOS on and off).

**Spec:** `docs/superpowers/specs/2026-11-26-ashbi-subscriptions-v1-design.md` (Customer account).

## Global Constraints

- Namespace `Ashbi\Subscriptions`, prefix `ashbsb`, text domain `ashbi-subscriptions`. No custom tables or post types.
- Only the subscription's own customer can see or change it; every change needs the nonce `ashbsb_account_{id}`.
- No card data: changing the card only points the subscription at one of the customer's existing saved Stripe payment tokens (IDs only). New cards are added on WooCommerce's own "Payment methods" page.
- Cancel ends at period end (`pending_cancel`), takes two clicks, optional reason, receipt email with a reference (existing Cancelled email).
- Pause: 1–3 periods, auto-resume. `pause_until` is set before `move_to( paused )` and equals the first billing date after the paused periods.

## Review Focus

1. Someone else's subscription ID in the URL or the form: nothing shown, nothing changed.
2. A forged or stale form (no/old nonce, logged out): nothing changed.
3. Skip or pause while a renewal for that date already exists or is due now: refused, never double billed or skipped after billing.
4. Ended, past-due or pending-cancel subscriptions only offer actions their status allows.
5. Changing card to a token that isn't the customer's, or isn't a Stripe token: refused.

---

### Task 1: Actions

**Files:**
- Create: `src/Account/Actions.php`
- Modify: `src/Subscription.php` (add `for_customer`)
- Test: `tests/integration/account-actions.php`

**Interfaces:**
- Produces: `Subscription::for_customer( int $user_id ): Subscription[]` (newest first).
- Produces: `Actions::available( Subscription $sub ): string[]` — subset of `skip, pause, resume, cancel, keep, pay, card`.
- Produces: `Actions::apply( Subscription $sub, int $user_id, string $action, array $input ): string` — `''` when applied, else a customer-facing problem. Input keys: `periods` (pause), `reason` (cancel), `token` (card).
- Consumes: `move_to`, `set_pause_until`, `set_next_payment`, `RenewalLock::order_for`, `StripeGateway::available`.

Rules:
- Owner check first: `$sub->order()->get_customer_id() === $user_id` and `$user_id > 0`, else "You can't change this subscription."
- skip (active only): next must be set, in the future, and have no renewal order (`RenewalLock::order_for`); next = `frequency->next( next, anchor )`; note "Customer skipped the order due …".
- pause (active only; periods 1–3): same next checks; until = next advanced `periods` times; `set_pause_until( until )`, then `move_to( paused )`; undo `pause_until` if the move fails.
- resume (paused): clear `pause_until`, move a past date forward like the admin box, `move_to( active )`.
- cancel (trial, active, paused, past_due): save `_ashbsb_cancel_reason` (sanitized, ≤ 500 chars) and move to `pending_cancel` with the reason in the note.
- keep (pending_cancel): `move_to( active )`.
- pay (past_due): not applied here; `available` lists it when an unpaid renewal exists (the page links to its pay URL).
- card (Stripe subscription not ended): token must be a `WC_Payment_Token` of this user with a Stripe gateway ID; copy its token to the parent's Stripe source ID.

- [ ] Step 1: write `account-actions.php` covering every rule above plus Review Focus 1, 3, 4, 5. Run it. Expected: fatal, `Actions` missing.
- [ ] Step 2: implement. Run it. Expected: `OK account-actions`.
- [ ] Step 3: commit `feat: customer subscription actions`.

### Task 2: Account page

**Files:**
- Create: `src/Account/Endpoint.php`, `src/Account/Handler.php`, `templates/myaccount/ashbsb-subscriptions.php`, `templates/myaccount/ashbsb-subscription.php`
- Modify: `src/Plugin.php`, `ashbi-subscriptions.php` (flush rewrite rules once after activation)
- Test: `tests/integration/account-page.php`

**Interfaces:**
- Produces: `Endpoint::SLUG = 'subscriptions'`; `Endpoint::render( string $value ): void` (list when empty, one subscription when an ID the user owns, else a notice).
- Produces: `Handler::handle( array $post, int $user_id ): array{ok: bool, message: string}` — nonce `ashbsb_account_{id}`, then `Actions::apply`. `Handler::maybe_handle()` on `template_redirect` calls it with `$_POST`, adds the WooCommerce notice and redirects back.
- Cancel is two clicks: the first form posts `ashbsb_step=confirm` and the page shows a confirm form with the reason box; only `cancel` with `ashbsb_step=final` applies.

- [ ] Step 1: write `account-page.php`: query var registered; menu has the item after Orders; list shows only the user's own; another user's ID shows nothing of it; detail shows next date, payment method and only the allowed actions; Handler rejects a bad nonce and another user; cancel needs the final step. Run it. Expected: fatal, `Endpoint` missing.
- [ ] Step 2: implement. Run it. Expected: `OK account-page`.
- [ ] Step 3: run the whole suite both modes; commit `feat: Subscriptions page under My Account`.
