# Ashbi Subscriptions: Plan 1 of 7, Foundation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A new, installable `ashbi-subscriptions` plugin that can store a subscription on a WooCommerce order, work out the next billing date, enforce status rules and lock a billing date against double charges. Fully tested, with CI. No selling or charging yet.

**Architecture:** Plain PHP 8.2 classes under `Ashbi\Subscriptions`, loaded by a small built-in PSR-4 autoloader. Pure domain classes (`Frequency`, `Status`) have no WordPress calls. `Subscription` wraps a parent `WC_Order` and reads and writes `_ashbsb_*` meta through order CRUD, so HPOS on and off both work. `RenewalLock` uses `add_option()` as a create-once lock.

**Tech Stack:** PHP 8.2, WordPress 6.6+, WooCommerce 9.0+ (HPOS), PHPUnit 10 (dev only), `@wordpress/env`, GitHub Actions, WordPress Plugin Check, the Ashbi UI kit built with prefix `ashbsb`.

**Spec:** `docs/superpowers/specs/2026-11-26-ashbi-subscriptions-v1-design.md` (copy it into the new repo in Task 1).

## Global Constraints

- **New code only.** Do not open, copy or adapt any file from the fork `camster91/ashbi-subscriptions` or from WPSubscription. Behaviour comes from the spec.
- Name `Ashbi Subscriptions`; slug, folder and text domain `ashbi-subscriptions`; namespace `Ashbi\Subscriptions`; prefix `ashbsb`; order meta keys start `_ashbsb_`.
- Requires WordPress 6.6, PHP 8.2, WooCommerce 9.0. License GPL-2.0-or-later.
- **No custom tables and no custom post types.** Orders through `wc_get_order()` and CRUD only; never query order tables or `postmeta` directly.
- No name, hook, option or meta key may start with `subscrpt`, `wp_subscription`, `wpsubs` or contain `SpringDevs`.
- All stored times are UTC `Y-m-d H:i:s`.
- No remote requests, tracking or upsells. Input sanitized, output escaped, nonce and capability checks on every action.
- Tests are written before the code they cover. Commit after every task.

## Review Focus

1. **Month-end dates.** Started Jan 31, monthly: bills Feb 28 (29 in a leap year), then Mar 31, never drifting to the 28th. Pinned in Task 2.
2. **Two renewal jobs at once.** Two processes locking the same order and date: exactly one wins. Pinned in Task 4.
3. **WooCommerce missing or too old.** No fatal; one admin notice; nothing else loads. Pinned in Task 1.
4. **A cancelled subscription coming back.** No code path may move `cancelled` or `expired` to any other status. Pinned in Tasks 2 and 3.
5. **HPOS on vs off.** Subscription meta reads and writes identically in both modes. Pinned in Task 3 (CI runs both).

---

## File structure

```
ashbi-subscriptions.php          header, constants, requirements guard, boot
uninstall.php                    removes ashbsb_ options and _ashbsb_lock_ options, unschedules ashbsb actions
readme.txt, LICENSE
src/Autoloader.php               PSR-4: Ashbi\Subscriptions\ => src/
src/Plugin.php                   boot(): declares HPOS compatibility
src/Requirements.php             WooCommerce version check
src/Domain/Frequency.php         interval and next-date maths (pure)
src/Domain/Status.php            statuses and allowed moves (pure)
src/Subscription.php             a subscription stored on a parent WC_Order
src/RenewalLock.php              create-once lock per order and billing date
assets/ashbi-ui/                 kit built with --prefix ashbsb
tests/unit/                      PHPUnit, no WordPress
tests/integration/               wp eval-file scripts inside wp-env
tests/integration/helpers.php    ashbsb_check( bool, string )
.wp-env.json, composer.json, phpunit.xml.dist, .github/workflows/ci.yml
docs/superpowers/specs/2026-11-26-ashbi-subscriptions-v1-design.md
```

---

### Task 1: Plugin skeleton, requirements guard, CI

**Files:**
- Create: `ashbi-subscriptions.php`, `src/Autoloader.php`, `src/Plugin.php`, `src/Requirements.php`, `uninstall.php`, `readme.txt`, `LICENSE`, `composer.json`, `phpunit.xml.dist`, `.wp-env.json`, `.github/workflows/ci.yml`, `tests/integration/helpers.php`, `assets/ashbi-ui/*` (built), the spec copy
- Test: `tests/unit/RequirementsTest.php`, `tests/unit/AutoloaderTest.php`, `tests/integration/boot.php`

**Interfaces:**
- Produces: constants `ASHBSB_VERSION = '0.1.0'`, `ASHBSB_FILE`, `ASHBSB_DIR`, `ASHBSB_URL`; `Autoloader::register( string $src_dir ): void`; `Requirements::MIN_WOOCOMMERCE = '9.0'`; `Requirements::problem( ?string $wc_version ): string` (`''` when fine); `Plugin::boot(): void`; test helper `ashbsb_check( bool $ok, string $message ): void` (throws `RuntimeException`).

- [ ] **Step 1: Write the failing unit tests**

```php
public function test_missing_or_old_woocommerce_is_a_problem(): void {
	self::assertNotSame( '', Requirements::problem( null ) );
	self::assertNotSame( '', Requirements::problem( '8.9.3' ) );
	self::assertSame( '', Requirements::problem( '9.0' ) );
	self::assertSame( '', Requirements::problem( '10.4.1' ) );
}
public function test_autoloader_loads_only_its_namespace(): void {
	Autoloader::register( dirname( __DIR__, 2 ) . '/src' );
	self::assertTrue( class_exists( \Ashbi\Subscriptions\Requirements::class ) );
	self::assertFalse( class_exists( '\\Ashbi\\Subscriptions\\Nope' ) );
	self::assertFalse( class_exists( '\\Other\\Thing' ) );
}
```

`Requirements::problem()` guards translation calls with `function_exists( '__' )` so it stays unit-testable.

- [ ] **Step 2: Run to verify they fail** — `composer install && vendor/bin/phpunit` → FAIL, classes not found.

- [ ] **Step 3: Implement**
  - Header: Plugin Name `Ashbi Subscriptions`, Version `0.1.0`, Requires at least `6.6`, Requires PHP `8.2`, Requires Plugins `woocommerce`, License `GPL-2.0-or-later`, Text Domain `ashbi-subscriptions`.
  - On `plugins_loaded`: if `Requirements::problem( defined( 'WC_VERSION' ) ? WC_VERSION : null )` is not empty, add one escaped `admin_notices` error for users who can `activate_plugins` and return; otherwise `Plugin::boot()`.
  - `Plugin::boot()`: on `before_woocommerce_init`, declare `custom_order_tables` compatibility with `FeaturesUtil::declare_compatibility( 'custom_order_tables', ASHBSB_FILE, true )`.
  - `uninstall.php`: guard `WP_UNINSTALL_PLUGIN`; delete options named `ashbsb_%` and `_ashbsb_lock_%` (prepared `LIKE` with `$wpdb->esc_like`); `as_unschedule_all_actions( '', array(), 'ashbsb' )` when available. Order data is never touched.
  - Build the kit: `node ../ashbi-mega-menu/kit/build.js --prefix ashbsb --out assets/ashbi-ui`.
  - `composer.json`: `require-dev` `phpunit/phpunit ^10.5`; `autoload-dev` PSR-4 `Ashbi\\Subscriptions\\` → `src/`.
  - `.wp-env.json`: plugins `[ "https://downloads.wordpress.org/plugin/woocommerce.latest-stable.zip", "." ]`.

- [ ] **Step 4: Write `tests/integration/boot.php`**

```php
require __DIR__ . '/helpers.php';
ashbsb_check( defined( 'ASHBSB_VERSION' ), 'plugin loaded' );
$compat = \Automattic\WooCommerce\Utilities\FeaturesUtil::get_compatible_plugins_for_feature( 'custom_order_tables' );
ashbsb_check( in_array( 'ashbi-subscriptions/ashbi-subscriptions.php', $compat['compatible'], true ), 'HPOS compatibility declared' );
echo "OK boot\n";
```

- [ ] **Step 5: Add `.github/workflows/ci.yml`** (on pull requests and pushes to `main`)
  1. `unit`: PHP 8.2 and 8.4; `php -l` on every PHP file outside `vendor`; `vendor/bin/phpunit`.
  2. `integration`: matrix `hpos: [yes, no]`; start wp-env; `wp option update woocommerce_custom_orders_table_enabled <hpos>`; run each `tests/integration/*.php` except `helpers.php` with `wp-env run cli wp eval-file wp-content/plugins/ashbi-subscriptions/tests/integration/<file>`; fail on any non-zero exit.
  3. `plugin-check`: `WordPress/plugin-check-action` on a copy without `tests`, `docs`, `vendor`, `composer.*`, `phpunit.xml.dist`, `.wp-env.json`, `.github`.
  4. `names`: fail if `grep -RInE "subscrpt|wp_subscription|wpsubs|SpringDevs" --exclude-dir=.git --exclude-dir=vendor --exclude-dir=docs .` finds anything.

- [ ] **Step 6: Run** — `vendor/bin/phpunit` → 2 PASS; `boot.php` → `OK boot`. Deactivate WooCommerce in wp-env, load `/wp-admin/`: one notice, no fatal (Review Focus 3). Reactivate.

- [ ] **Step 7: Commit** — `git add -A && git commit -m "feat: plugin skeleton, requirements guard, kit and CI"`

---

### Task 2: Frequency and status rules (pure)

**Files:**
- Create: `src/Domain/Frequency.php`, `src/Domain/Status.php`
- Test: `tests/unit/FrequencyTest.php`, `tests/unit/StatusTest.php`

**Interfaces:**
- Produces:
  - `Frequency::ALLOWED = array( 'week' => array( 1, 2, 3, 4 ), 'month' => array( 1, 2, 3 ), 'year' => array( 1 ) )`
  - `Frequency::from( string $unit, int $count ): Frequency` and `Frequency::from_key( string $key ): Frequency` (key like `'2_week'`), both throw `InvalidArgumentException` outside `ALLOWED`
  - readonly `string $unit`, `int $count`; `key(): string`
  - `next( DateTimeImmutable $from, int $anchor_day ): DateTimeImmutable` — converts to UTC, keeps time of day. Weeks add `7 × count` days. Months and years add the months, then set the day to `min( $anchor_day, days in that month )`.
  - `Status` constants `TRIAL`, `ACTIVE`, `PAUSED`, `PAST_DUE`, `PENDING_CANCEL`, `CANCELLED`, `EXPIRED` (values `'trial'`, `'active'`, `'paused'`, `'past_due'`, `'pending_cancel'`, `'cancelled'`, `'expired'`); `all(): string[]`; `is_valid( string ): bool`; `can_move( string $from, string $to ): bool`; `is_billable( string ): bool` (only trial, active, past_due); `is_ended( string ): bool` (cancelled, expired)

Allowed moves:

| From | To |
| --- | --- |
| trial | active, pending_cancel, cancelled |
| active | paused, past_due, pending_cancel, cancelled, expired |
| paused | active, pending_cancel, cancelled |
| past_due | active, pending_cancel, cancelled |
| pending_cancel | active, cancelled |
| cancelled, expired | none |

- [ ] **Step 1: Write the failing tests**

```php
// FrequencyTest
private function d( string $s ): DateTimeImmutable { return new DateTimeImmutable( $s, new DateTimeZone( 'UTC' ) ); }
public function test_weeks(): void {
	self::assertEquals( $this->d( '2027-01-15 09:30:00' ), Frequency::from( 'week', 2 )->next( $this->d( '2027-01-01 09:30:00' ), 1 ) );
}
public function test_month_end_does_not_drift(): void {             // Review Focus 1
	$m = Frequency::from( 'month', 1 );
	$feb = $m->next( $this->d( '2027-01-31 10:00:00' ), 31 );
	self::assertEquals( $this->d( '2027-02-28 10:00:00' ), $feb );
	self::assertEquals( $this->d( '2027-03-31 10:00:00' ), $m->next( $feb, 31 ) );
	self::assertEquals( $this->d( '2028-02-29 10:00:00' ), $m->next( $this->d( '2028-01-31 10:00:00' ), 31 ) );
}
public function test_three_months_and_year(): void {
	self::assertEquals( $this->d( '2027-02-28 00:00:00' ), Frequency::from( 'month', 3 )->next( $this->d( '2026-11-30 00:00:00' ), 30 ) );
	self::assertEquals( $this->d( '2029-02-28 00:00:00' ), Frequency::from( 'year', 1 )->next( $this->d( '2028-02-29 00:00:00' ), 29 ) );
}
public function test_non_utc_input_is_converted(): void {
	$t = new DateTimeImmutable( '2027-01-31 20:00:00', new DateTimeZone( 'America/Toronto' ) ); // Feb 1 01:00 UTC
	self::assertEquals( $this->d( '2027-03-01 01:00:00' ), Frequency::from( 'month', 1 )->next( $t, 1 ) );
}
public function test_rejects_unsupported(): void {
	foreach ( array( array( 'day', 1 ), array( 'week', 5 ), array( 'month', 0 ), array( 'year', 2 ), array( 'WEEK', 1 ) ) as $b ) {
		try { Frequency::from( $b[0], $b[1] ); self::fail( 'accepted ' . implode( ' ', $b ) ); } catch ( InvalidArgumentException $e ) { self::assertTrue( true ); }
	}
	self::assertSame( '2_week', Frequency::from( 'week', 2 )->key() );
	$this->expectException( InvalidArgumentException::class ); Frequency::from_key( '2_week; x' );
}

// StatusTest
public function test_moves_match_the_table(): void {
	$allowed = array(
		'trial' => array( 'active', 'pending_cancel', 'cancelled' ),
		'active' => array( 'paused', 'past_due', 'pending_cancel', 'cancelled', 'expired' ),
		'paused' => array( 'active', 'pending_cancel', 'cancelled' ),
		'past_due' => array( 'active', 'pending_cancel', 'cancelled' ),
		'pending_cancel' => array( 'active', 'cancelled' ),
		'cancelled' => array(), 'expired' => array(),
	);
	foreach ( Status::all() as $f ) { foreach ( Status::all() as $t ) {
		self::assertSame( in_array( $t, $allowed[ $f ], true ), Status::can_move( $f, $t ), "$f -> $t" );
	} }
}
public function test_ended_never_restart_or_bill(): void {           // Review Focus 4
	foreach ( array( 'cancelled', 'expired' ) as $e ) {
		self::assertTrue( Status::is_ended( $e ) ); self::assertFalse( Status::is_billable( $e ) );
	}
	self::assertFalse( Status::is_billable( 'paused' ) );
	self::assertFalse( Status::is_billable( 'pending_cancel' ) );
	self::assertFalse( Status::can_move( 'active', 'nonsense' ) );
	self::assertFalse( Status::is_valid( 'Active' ) );
}
```

- [ ] **Step 2: Run to verify they fail.**
- [ ] **Step 3: Implement both classes.** No WordPress calls.
- [ ] **Step 4: Run** → 7 tests PASS.
- [ ] **Step 5: Commit** — `git commit -am "feat: billing frequency maths and status rules"`

---

### Task 3: Subscription stored on a WooCommerce order

**Files:**
- Create: `src/Subscription.php`
- Test: `tests/integration/subscription.php`

**Interfaces:**
- Consumes: `Frequency`, `Status`
- Produces (all meta through `$order->get_meta()` / `update_meta_data()` / `save()`):
  - Meta key constants on `Subscription`: `STATUS = '_ashbsb_status'`, `FREQUENCY = '_ashbsb_frequency'`, `ANCHOR = '_ashbsb_anchor_day'`, `NEXT = '_ashbsb_next_payment'`, `TRIAL_END = '_ashbsb_trial_end'`, `PAUSE_UNTIL = '_ashbsb_pause_until'`, `TERMS = '_ashbsb_terms'`, `TERMS_AT = '_ashbsb_terms_accepted'`, `PARENT = '_ashbsb_parent_id'`
  - `Subscription::start( WC_Order $order, Frequency $f, int $anchor_day, string $status, ?DateTimeImmutable $next, string $terms, ?DateTimeImmutable $trial_end = null ): Subscription` — throws `InvalidArgumentException` for an invalid status, an ended status, `anchor_day` outside 1–31, or an order that already has `_ashbsb_status`. Sets `TERMS_AT` to now (UTC). Adds order note "Subscription started: {terms}".
  - `Subscription::get( int $order_id ): ?Subscription` — `null` when the order has no `_ashbsb_status` or is itself a renewal
  - `order(): WC_Order`, `id(): int`, `status(): string`, `frequency(): Frequency`, `anchor_day(): int`, `next_payment(): ?DateTimeImmutable`, `trial_end(): ?DateTimeImmutable`, `pause_until(): ?DateTimeImmutable`, `terms(): string`
  - `move_to( string $to, string $note = '' ): bool` — re-reads the order from the database first, returns `false` and changes nothing when `Status::can_move()` refuses; otherwise saves and adds note "Subscription {from} → {to}" plus `$note`
  - `set_next_payment( ?DateTimeImmutable $when ): void`, `set_pause_until( ?DateTimeImmutable $when ): void`
  - `renewal_ids(): int[]` — orders with `_ashbsb_parent_id` = this id, newest first, via `wc_get_orders( array( 'meta_key' => …, 'meta_value' => …, 'return' => 'ids', 'limit' => -1 ) )`
  - `Subscription::due( DateTimeImmutable $now, int $limit = 50 ): Subscription[]` — billable status and `next_payment <= now`, oldest first, via `wc_get_orders` meta query

- [ ] **Step 1: Write the failing integration test** (`tests/integration/subscription.php`) using `ashbsb_check`:
  - create an order with `wc_create_order( array( 'customer_id' => 7 ) )`, start it monthly, anchor 31, `active`, next `2027-01-31 10:00:00` UTC, terms `'$19.80 every month until you cancel'` → `Subscription::get( $id )` returns the same frequency key `1_month`, anchor 31, next payment equal in UTC, terms unchanged.
  - `start()` throws for status `'bogus'`, for status `'cancelled'`, for anchor `0`, and when called a second time on the same order.
  - `Subscription::get()` on a plain order without meta returns `null`.
  - `move_to( 'paused' )` true; `move_to( 'past_due' )` from paused false, status still `paused`.
  - `move_to( 'cancelled' )` true; then `move_to( 'active' )` false and `get()->status() === 'cancelled'` (Review Focus 4).
  - stale object: load the subscription twice as `$a` and `$b`; `$a->move_to( 'cancelled' )`; then `$b->move_to( 'active' )` returns false (re-read guard).
  - order notes contain "active → paused".
  - `due()` with now = `2027-02-01` includes an `active` one due `2027-01-31` and a `past_due` one due `2027-01-30`; excludes `paused`, `cancelled`, and an `active` one due `2027-03-01`.
  - a renewal order with `_ashbsb_parent_id` set appears in `renewal_ids()`, and `Subscription::get( $renewal_id )` is `null`.
  - terms containing `<script>` and `'; DROP` round-trip byte-for-byte (stored as data, escaped only on output).
  - The same script must pass in CI with HPOS `yes` and `no` (Review Focus 5).
- [ ] **Step 2: Run to verify it fails.**
- [ ] **Step 3: Implement `Subscription`.** Dates written as `->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' )`.
- [ ] **Step 4: Run** → `OK subscription`.
- [ ] **Step 5: Commit** — `git commit -am "feat: subscription stored on the parent WooCommerce order"`

---

### Task 4: Renewal lock (the double-charge guard)

**Files:**
- Create: `src/RenewalLock.php`
- Test: `tests/integration/lock.php`

**Interfaces:**
- Produces:
  - `RenewalLock::name( int $parent_id, DateTimeImmutable $due ): string` → `'_ashbsb_lock_' . $parent_id . '_' . <due in UTC as YmdHis>` (e.g. `_ashbsb_lock_42_20270228100000`)
  - `RenewalLock::take( int $parent_id, DateTimeImmutable $due ): bool` — `add_option( name, array( 'order_id' => 0, 'at' => <UTC now> ), '', false )`; returns its result. Never reads first.
  - `RenewalLock::attach_order( int $parent_id, DateTimeImmutable $due, int $order_id ): void`
  - `RenewalLock::order_for( int $parent_id, DateTimeImmutable $due ): int` (0 when none)
  - `RenewalLock::release( int $parent_id, DateTimeImmutable $due ): void` — deletes the option only when its `order_id` is 0

- [ ] **Step 1: Write the failing integration test**

```php
use Ashbi\Subscriptions\RenewalLock;
require __DIR__ . '/helpers.php';
$due = new DateTimeImmutable( '2027-02-28 05:00:00', new DateTimeZone( 'America/Toronto' ) );
ashbsb_check( '_ashbsb_lock_501_20270228100000' === RenewalLock::name( 501, $due ), 'name uses UTC' );
ashbsb_check( RenewalLock::take( 501, $due ), 'first take wins' );
ashbsb_check( ! RenewalLock::take( 501, $due ), 'second take loses' );
ashbsb_check( RenewalLock::take( 502, $due ), 'other subscription unaffected' );
ashbsb_check( 'no' === $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT autoload FROM {$GLOBALS['wpdb']->options} WHERE option_name = %s", RenewalLock::name( 501, $due ) ) )
	|| 'off' === $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT autoload FROM {$GLOBALS['wpdb']->options} WHERE option_name = %s", RenewalLock::name( 501, $due ) ) ), 'not autoloaded' );
RenewalLock::attach_order( 501, $due, 9001 );
ashbsb_check( 9001 === RenewalLock::order_for( 501, $due ), 'order attached' );
RenewalLock::release( 501, $due );
ashbsb_check( ! RenewalLock::take( 501, $due ), 'lock with an order is kept' );
RenewalLock::release( 502, $due );
ashbsb_check( RenewalLock::take( 502, $due ), 'lock without an order can be released' );

// Review Focus 2: two real processes race for the same lock.
$code = 'echo \Ashbi\Subscriptions\RenewalLock::take( 777, new DateTimeImmutable( "2027-05-01 00:00:00", new DateTimeZone( "UTC" ) ) ) ? "W" : "L";';
$cmd  = 'wp eval ' . escapeshellarg( $code ) . ' --allow-root';
$a = popen( $cmd, 'r' ); $b = popen( $cmd, 'r' );
$out = stream_get_contents( $a ) . stream_get_contents( $b ); pclose( $a ); pclose( $b );
ashbsb_check( 1 === substr_count( $out, 'W' ) && 1 === substr_count( $out, 'L' ), 'one winner, got ' . $out );
echo "OK lock\n";
```

- [ ] **Step 2: Run to verify it fails.**
- [ ] **Step 3: Implement `RenewalLock`.** Rely on the unique `option_name` in `wp_options`; do not `get_option()` before `add_option()`.
- [ ] **Step 4: Run** → `OK lock`. Then the whole suite: `vendor/bin/phpunit` and all `tests/integration/*.php`.
- [ ] **Step 5: Commit and open the PR**

```bash
git commit -am "feat: renewal lock guards against double charges"
git push -u origin plan-1-foundation
```

PR title: `Foundation: skeleton, date maths, status rules, order-based subscription, renewal lock`. All four CI jobs green, with HPOS on and off.

---

## Done when

- A fresh WordPress + WooCommerce site activates the plugin with no notices; with WooCommerce off, one notice and no fatal.
- All unit tests pass. `boot.php`, `subscription.php` and `lock.php` print `OK` with HPOS on and off.
- Plugin Check: zero errors. The `names` check passes.
- No custom tables, no custom post types.
