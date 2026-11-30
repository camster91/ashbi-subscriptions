# Ashbi Subscriptions: Plan 4 of 7, Renewal engine

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** At each subscription's next payment time, exactly one renewal order is created from what the shopper agreed to, the schedule moves forward, and the customer is asked to pay through WooCommerce's own invoice email (manual renewal). A reminder email goes out before each renewal; cancel and pause emails confirm changes. Ends-at-period-end cancels and timed pauses resolve on schedule. Stripe off-session charging and retries are plan 5.

**Architecture:** `Renewal\RenewalFactory` builds a renewal order from the parent. `Renewal\Runner` is the only place a renewal happens: fresh read, status rules, `RenewalLock`, factory, schedule advance, then a `Renewal\Payer` (plan 4 ships `ManualPayer`; plan 5 adds Stripe). `Renewal\Schedule` keeps one Action Scheduler job per subscription in step with its status and next payment, through an `ashbsb_subscription_changed` action fired by `Subscription`. `Emails\*` are WooCommerce email classes. `Admin\Settings` adds WooCommerce → Settings → Subscriptions.

**Tech Stack:** As before, plus Action Scheduler (bundled with WooCommerce). Local: WordPress 7.1.5 + WooCommerce 11.3.1 (SQLite), `/home/claude/tools/run-int` (both storage modes), then CI.

**Spec:** `docs/superpowers/specs/2026-11-26-ashbi-subscriptions-v1-design.md` — "Renewals", "Admin" (settings, emails).

## Global Constraints

- All earlier constraints hold. Order data only through CRUD; locks only through `RenewalLock` / `Mutex`; subscription reads inside locks through `Subscription::get_fresh()`.
- **Never two renewal orders for one billing date. Never a renewal for a cancelled, expired, paused, or pending-cancel subscription.**
- A renewal charges what the shopper agreed to at checkout (the subscribe unit price captured on the line), not the product's current price. Tax is recalculated for the customer's address as WooCommerce does for any order. One-time lines are never renewed.
- The next billing date advances from the due date (`Frequency::next( $due, anchor )`), never from "now", so a late job doesn't shift the schedule.
- Action Scheduler group `ashbsb`; hooks `ashbsb_renew`, `ashbsb_remind`, `ashbsb_sweep`. Uninstall already unschedules the group.
- Emails: plain WooCommerce email classes, ids prefixed `ashbsb_`, templates in `templates/emails/` (HTML and plain), overridable by themes. No remote calls.

## Review Focus

1. **Two jobs for one date.** The scheduled job and the hourly sweep (or two queue runners) fire together: one renewal order. Pinned in Task 3 with two real processes.
2. **Late or repeated jobs.** A job that runs three days late renews once and the next date is one period after the due date, not after "now"; a job re-run after success does nothing. Pinned in Task 3.
3. **Cancelled between scheduling and running.** A subscription cancelled (or paused) after its job was queued gets no renewal. Pinned in Task 3.
4. **Price changed after checkout.** Product price raised after checkout: the renewal uses the captured subscribe price. Free-trial parents (line total 0) still renew at the subscribe price. Pinned in Tasks 1 and 3.
5. **Schedule drift.** Every status or next-date change leaves exactly one pending `ashbsb_renew` job at the right time (or none when not billable). Pinned in Task 2.

---

### Task 1: Renewal orders built from the parent

**Files:** Create `src/Renewal/RenewalFactory.php`. Modify `src/Checkout/OrderCapture.php` (capture `_ashbsb_unit_price`). Test `tests/integration/renewal-order.php`.

**Interfaces:**
- `OrderCapture::UNIT_PRICE = '_ashbsb_unit_price'` — on each subscription line at checkout: the subscribe unit price before tax (`Plan::price( product price, decimals )`, regardless of trial).
- `RenewalFactory::create( Subscription $sub, DateTimeImmutable $due ): WC_Order` — new order (status `pending`, `created_via` `ashbsb_renewal`) with: customer, billing and shipping addresses, currency, payment method and title, customer note none; one product line per parent subscription line (same product, quantity, `_ashbsb_frequency`), priced at `UNIT_PRICE` × qty (fallback: parent line subtotal ÷ qty); parent shipping lines copied (method id, title, cost, instance id); `_ashbsb_parent_id` = parent id; `_ashbsb_renewal_due` = due UTC; `calculate_totals()`; parent note "Renewal order #N created for <date>." Throws `RuntimeException` if the parent has no subscription lines.

- [ ] Test: parent from a real checkout (2-week, $22 at 10 %, one one-time $5 line, shipped product with flat-rate shipping $7) → renewal has one line at 19.80, the shipping line at 7, same addresses/customer/payment method, `_ashbsb_parent_id`, pending; product price raised to $30 afterwards → still 19.80; trial parent (line total 0) → 19.80 (or the captured price); with 13 % tax enabled → tax recalculated; `Subscription::get( renewal )` is null and the parent's `renewal_ids()` lists it.
- [ ] RED → implement → GREEN (both modes) → commit `feat: build renewal orders from what was agreed at checkout`.

### Task 2: One scheduled job per subscription

**Files:** Create `src/Renewal/Schedule.php`. Modify `src/Subscription.php` (fire `do_action( 'ashbsb_subscription_changed', $id )` after `start`, `move_to`, `set_next_payment`, `set_pause_until`), `src/Plugin.php`. Test `tests/integration/schedule.php`.

**Interfaces:**
- `Schedule::sync( int $sub_id ): void` — under `Mutex` `sched-{id}`: unschedule all `ashbsb_renew` and `ashbsb_remind` for `[ $sub_id ]`; read fresh; if status is billable (or `pending_cancel`, which needs a job at period end to finish the cancel, or `paused` with a `pause_until`, which needs a job to resume) schedule one `ashbsb_renew` at `next_payment` (paused: at `pause_until`); schedule `ashbsb_remind` at next − reminder days when billable, reminders are on, and that time is in the future.
- `Schedule::register(): void` — `ashbsb_subscription_changed` → `sync`; `ashbsb_renew` → `Runner::run`; `ashbsb_remind` → reminder email; on `init` ensure a recurring hourly `ashbsb_sweep` (unique) → `Runner::sweep()`.
- `Schedule::next_job( int $sub_id, string $hook = 'ashbsb_renew' ): ?int` — timestamp of the pending job (tests and the order box).

- [ ] Test: starting a subscription schedules exactly one renew job at its next payment and one reminder 3 days before; `set_next_payment` moves both (still one each); pause → no renew job; pause with `pause_until` → one job at `pause_until`; cancel → none; pending_cancel → one at period end, no reminder; reminder setting 0 → no reminder; next payment within 3 days → no reminder in the past.
- [ ] RED → implement → GREEN → commit `feat: keep one scheduled renewal job per subscription`.

### Task 3: The runner

**Files:** Create `src/Renewal/Runner.php`, `src/Renewal/Payer.php` (interface), `src/Renewal/ManualPayer.php`. Modify `src/Plugin.php`. Tests `tests/integration/runner.php`, `tests/integration/runner-race.php`.

**Interfaces:**
- `Payer::pay( WC_Order $renewal, Subscription $sub ): void`. `ManualPayer` leaves the order pending and sends WooCommerce's customer invoice email (`WC()->mailer()->emails['WC_Email_Customer_Invoice']->trigger( $id, $order )`), with a renewal note. `Runner::payer( Subscription $sub ): Payer` returns `ManualPayer` (filterable via `ashbsb_payer`, which plan 5 uses).
- `Runner::run( int $sub_id, ?DateTimeImmutable $now = null ): ?WC_Order` — fresh read; then by status:
  - `paused` with `pause_until <= now` → `move_to( active )`, clear `pause_until`, set next payment to `Frequency::next( pause_until, anchor )`, return null; otherwise null.
  - `pending_cancel` with next payment `<= now` → `move_to( cancelled, 'period ended' )`, clear next payment, return null.
  - not billable, or next payment null or `> now` → `Schedule::sync()`, return null.
  - billable and due: `RenewalLock::take( id, due )`; if lost → return the attached order (or null). Create the renewal, `attach_order`, advance next payment to `Frequency::next( due, anchor )` (`trial` → `move_to( active )` first), then `payer()->pay()`. Any exception before the order exists → `RenewalLock::release()`, order note, log, null.
- `Runner::sweep( ?DateTimeImmutable $now = null ): int` — runs `run()` for `Subscription::due( now, 50 )`; returns the count of renewals created.

- [ ] Test (`runner.php`): due active subscription → one pending renewal at the agreed price, invoice email sent (count via `woocommerce_email_sent` / mailer spy), next payment = due + 2 weeks; run again → no second order; job three days late → next is due + 2 weeks (Review Focus 2); trial due → becomes active and renews; paused → nothing; paused with pause_until passed → active, no order this run; pending_cancel at period end → cancelled, no order; cancelled after the job was queued → nothing (Review Focus 3); price raised → captured price (Review Focus 4); sweep renews two due subscriptions and skips a future one.
- [ ] Test (`runner-race.php`, two real processes through `ashbsb_other_process`): both run the same due subscription at the same instant (`time_sleep_until`) → exactly one renewal order and one invoice (Review Focus 1).
- [ ] RED → implement → GREEN (both modes) → commit `feat: renewal runner with manual payment`.

### Task 4: Emails and settings

**Files:** Create `src/Admin/Settings.php`, `src/Emails/EmailBase.php`, `src/Emails/RenewalReminder.php`, `src/Emails/Cancelled.php`, `src/Emails/Paused.php`, `templates/emails/*.php` and `templates/emails/plain/*.php`. Modify `src/Plugin.php`, `src/Subscription.php` if needed (status change action), `uninstall.php` (settings live under `ashbsb_`). Test `tests/integration/emails.php`.

**Interfaces:**
- Settings tab `ashbsb` on WooCommerce → Settings: `ashbsb_reminder_days` (0–14, default 3; 0 = off). `Settings::reminder_days(): int`.
- Email classes registered on `woocommerce_email_classes`: `ashbsb_renewal_reminder`, `ashbsb_cancelled`, `ashbsb_paused` (customer emails, enabled by default, editable subject/heading in WooCommerce → Settings → Emails). Each `trigger( Subscription $sub )` sends to the parent order's billing email.
- Reminder: names the date, amount, items and terms, with a link to My Account; sent by the `ashbsb_remind` job only when the subscription is still billable and the reminder still matches the next payment.
- Cancelled email on `→ cancelled` and `→ pending_cancel` (with the end date); paused email on `→ paused` (with the resume date if set). Fired from a `ashbsb_status_changed` action (`$id, $from, $to`) that `Subscription::move_to` fires.

- [ ] Test: emails are registered and enabled; reminder job for a billable subscription sends one email whose body contains the date, amount and escaped terms; a reminder for a cancelled one sends nothing; cancel sends the cancelled email, pause the paused email; `ashbsb_reminder_days = 0` → Schedule doesn't queue reminders; settings field saves a clamped integer.
- [ ] RED → implement → GREEN → commit `feat: renewal reminder, cancelled and paused emails, settings`.

## Done when

Due subscriptions renew exactly once at the agreed price on schedule (also late and under concurrency), customers get invoices and reminders, end-of-period cancels and timed pauses resolve, all tests pass locally (both modes) and in CI, Plugin Check zero errors.
