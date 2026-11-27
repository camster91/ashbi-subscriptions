# Ashbi Subscriptions: Plan 2 of 7, Selling

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A store owner can switch a simple product to "subscribe and save", a shopper can pick one-time or a delivery frequency on the product page, and the cart and checkout show the discounted price and the terms in plain words. No orders become subscriptions yet (plan 3).

**Architecture:** Product settings live in product meta through `WC_Product` CRUD. A small `Product\Plan` value object reads and cleans them. `Cart\CartRules` hangs off standard WooCommerce cart filters: the frequency rides in cart item data under `ashbsb`, prices are recalculated from a fresh product every time, and refusals are thrown as `Exception` from `woocommerce_add_cart_item_data`, which WooCommerce turns into a notice. `Terms` builds the sentence. `Product\BuyBox` prints plain radio inputs inside the add-to-cart form, so it works with no JavaScript.

**Tech Stack:** PHP 8.2, WooCommerce 9.0+ cart and product hooks, the Ashbi UI kit CSS, PHPUnit, wp-env integration scripts.

**Spec:** `docs/superpowers/specs/2026-11-26-ashbi-subscriptions-v1-design.md` (sections "Selling" and "Customer account" for wording).

## Global Constraints

- Everything from plan 1's Global Constraints still holds (new code only, `ashbsb` prefix, no custom tables or CPTs, no forbidden names, UTC, no remote calls, Plugin Check zero errors).
- Simple products only. `Plan::for_product()` returns `null` for any other product type.
- Frequencies offered are a subset of `Frequency::ALLOWED`. Discount 0–90 %. Trial 0–90 days.
- One subscription frequency per cart. One-time items may be mixed in.
- Account required at checkout when the cart has a subscription item.
- Product meta keys: `_ashbsb_enabled` (`yes`/`no`), `_ashbsb_frequencies` (comma-separated keys), `_ashbsb_discount`, `_ashbsb_trial_days`.
- Cart item data key: `ashbsb` => `array( 'frequency' => '<key>' )`. Request fields: `ashbsb_purchase` (`one_time`|`subscribe`), `ashbsb_frequency`.

## Review Focus

1. **Discount applied twice.** Totals are calculated many times per request; the subscribe price must stay base × (1 − discount), never compound. Pinned in Task 3.
2. **Mixed frequencies through a side door.** A persistent cart merged at login can hold two frequencies; checkout must be blocked with a notice. Pinned in Task 3.
3. **Product changed after it was added.** Subscription turned off or the chosen frequency removed: checkout blocked with a notice, never silently sold. Pinned in Task 3.
4. **Tampered request.** `ashbsb_frequency` of `9_week`, `1_month; x` or a frequency the product doesn't offer is refused. Pinned in Task 3.
5. **Guest checkout.** A cart with a subscription requires an account. Pinned in Task 4.

---

### Task 1: Plan values and terms sentence (pure)

**Files:**
- Create: `src/Product/Plan.php`, `src/Terms.php`
- Test: `tests/unit/PlanTest.php`, `tests/unit/TermsTest.php`

**Interfaces:**
- Consumes: `Frequency` (plan 1).
- Produces:
  - `Plan::ENABLED`, `Plan::FREQUENCIES`, `Plan::DISCOUNT`, `Plan::TRIAL_DAYS` meta key constants.
  - `Plan::sanitize( array $raw ): array` → `array{enabled:bool, frequencies:string[], discount:float, trial_days:int}`. Frequencies: accepts an array or comma string, keeps only valid keys, de-duplicated, in `ALLOWED` order. Discount clamped 0–90, 2 decimals. Trial clamped 0–90.
  - `new Plan( array $clean )` (expects sanitized input); `frequencies(): Frequency[]`, `offers( string $key ): bool`, `discount(): float`, `trial_days(): int`, `price( float $base, int $decimals = 2 ): float` = round( base × (1 − discount/100), decimals ), never below 0.
  - `Terms::label( Frequency $f ): string` → `every week`, `every 2 weeks`, `every month`, `every 3 months`, `every year`.
  - `Terms::sentence( string $amount, Frequency $f, int $trial_days ): string` → `$19.80 every 2 weeks until you cancel.` or `Free for 14 days, then $19.80 every month until you cancel.` (1 day: `Free for 1 day, then …`).
  - Both translate behind `function_exists( '__' )` with literal strings.

- [ ] **Step 1: Write the failing tests**

```php
// PlanTest
public function test_sanitize_cleans_everything(): void {
	$c = Plan::sanitize( array( 'enabled' => 'yes', 'frequencies' => '1_month,9_week,2_week,1_month,1_month; x', 'discount' => '150', 'trial_days' => '-3' ) );
	self::assertSame( array( 'enabled' => true, 'frequencies' => array( '2_week', '1_month' ), 'discount' => 90.0, 'trial_days' => 0 ), $c );
	self::assertSame( array( 'enabled' => false, 'frequencies' => array(), 'discount' => 0.0, 'trial_days' => 0 ), Plan::sanitize( array() ) );
	self::assertSame( 12.35, Plan::sanitize( array( 'discount' => '12.345' ) )['discount'] );
	self::assertSame( 90, Plan::sanitize( array( 'trial_days' => '400' ) )['trial_days'] );
	self::assertSame( array( '1_week', '1_year' ), Plan::sanitize( array( 'frequencies' => array( '1_year', '1_week' ) ) )['frequencies'] );
}
public function test_price_and_offers(): void {
	$p = new Plan( Plan::sanitize( array( 'enabled' => 'yes', 'frequencies' => '2_week', 'discount' => '10' ) ) );
	self::assertSame( 19.8, $p->price( 22.0 ) );
	self::assertSame( 0.0, $p->price( 0.0 ) );
	self::assertTrue( $p->offers( '2_week' ) );
	self::assertFalse( $p->offers( '1_month' ) );
	self::assertSame( '2_week', $p->frequencies()[0]->key() );
}
// TermsTest
public function test_labels(): void {
	self::assertSame( 'every week', Terms::label( Frequency::from( 'week', 1 ) ) );
	self::assertSame( 'every 2 weeks', Terms::label( Frequency::from( 'week', 2 ) ) );
	self::assertSame( 'every month', Terms::label( Frequency::from( 'month', 1 ) ) );
	self::assertSame( 'every 3 months', Terms::label( Frequency::from( 'month', 3 ) ) );
	self::assertSame( 'every year', Terms::label( Frequency::from( 'year', 1 ) ) );
}
public function test_sentences(): void {
	self::assertSame( '$19.80 every 2 weeks until you cancel.', Terms::sentence( '$19.80', Frequency::from( 'week', 2 ), 0 ) );
	self::assertSame( 'Free for 14 days, then $19.80 every month until you cancel.', Terms::sentence( '$19.80', Frequency::from( 'month', 1 ), 14 ) );
	self::assertSame( 'Free for 1 day, then $5.00 every year until you cancel.', Terms::sentence( '$5.00', Frequency::from( 'year', 1 ), 1 ) );
}
```

- [ ] **Step 2: Run** → FAIL, classes missing.
- [ ] **Step 3: Implement** `Plan` and `Terms`.
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** — `feat: product plan values and terms sentence`

---

### Task 2: Product "Subscription" settings

**Files:**
- Create: `src/Product/AdminFields.php`
- Modify: `src/Product/Plan.php` (add `for_product`, `save`), `src/Plugin.php` (wire hooks)
- Test: `tests/integration/product.php`

**Interfaces:**
- Produces:
  - `Plan::for_product( mixed $product ): ?Plan` — `null` unless a `WC_Product` of type `simple`, enabled, with at least one frequency.
  - `Plan::save( WC_Product $product, array $clean ): void` — writes the four meta keys (`frequencies` comma-joined, `enabled` `yes`/`no`); does not call `save()`.
  - `AdminFields::register(): void` — `woocommerce_product_data_tabs` (tab `ashbsb`, class `show_if_simple`), `woocommerce_product_data_panels` (panel `ashbsb_product_data`: enable checkbox, one checkbox per allowed frequency named `ashbsb_frequencies[]`, discount and trial number fields), `woocommerce_admin_process_product_object` (WooCommerce has already checked the nonce and `edit_product`).
  - `AdminFields::save_from( WC_Product $product, array $input ): void` — reads `ashbsb_enabled`, `ashbsb_frequencies`, `ashbsb_discount`, `ashbsb_trial_days` from `$input`, sanitizes, saves meta.

- [ ] **Step 1: Write `tests/integration/product.php`**: create a simple product (`new WC_Product_Simple()`, price 22) → `save_from` with enabled, `['2_week','1_month','bogus']`, discount `10`, trial `0` → `$p->save()` → `Plan::for_product( wc_get_product( $id ) )` offers `2_week` and `1_month`, not `bogus`, discount 10. Disabled → `null`. Enabled with no frequencies → `null`. A `WC_Product_Variable` with the same meta → `null`. `for_product( null )` and `for_product( 123 )` → `null`. Panel HTML (capture `AdminFields::panel()` output for the product) contains `name="ashbsb_frequencies[]"` once per allowed key (8 times).
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement**, using `woocommerce_wp_checkbox()` and `woocommerce_wp_text_input()` (type number, min/max/step).
- [ ] **Step 4: Run** → `OK product`.
- [ ] **Step 5: Commit** — `feat: subscription settings on simple products`

---

### Task 3: Cart rules

**Files:**
- Create: `src/Cart/CartRules.php`
- Modify: `src/Plugin.php`
- Test: `tests/integration/cart.php`

**Interfaces:**
- Consumes: `Plan`, `Terms`, `Frequency`.
- Produces:
  - `CartRules::register(): void`.
  - `CartRules::cart_item_data( array $data, int $product_id ): array` on `woocommerce_add_cart_item_data` (10, 2). Choice comes from `$data['ashbsb_frequency']` when present (code and tests), else from the request (`ashbsb_purchase === 'subscribe'` + `ashbsb_frequency`). Returns `$data` with `ashbsb_frequency` removed and `ashbsb => ['frequency' => key]` added. Throws `Exception` (WooCommerce shows it as a notice and refuses the add) when the product has no plan or doesn't offer the key, or the cart already holds a subscription with a different frequency. One-time purchases pass through untouched.
  - `CartRules::frequency_of( WC_Cart $cart ): ?string` — the cart's subscription frequency (first found) or `null`. `CartRules::has_subscription( WC_Cart $cart ): bool`.
  - `CartRules::apply_prices( WC_Cart $cart ): void` on `woocommerce_before_calculate_totals` (20) — for each `ashbsb` item: base = fresh `wc_get_product( id )->get_price()`; price = `0` if the plan has trial days, else `Plan::price( base, wc_get_price_decimals() )`. Items whose product no longer has a plan are left at base price (Task 3's `check_cart` blocks them).
  - `CartRules::check_cart(): void` on `woocommerce_check_cart_items` — error notice when the cart has more than one frequency, or an `ashbsb` item whose product no longer offers its frequency.
  - `CartRules::item_data( array $item_data, array $cart_item ): array` on `woocommerce_get_item_data` — adds `Subscription` → `Terms::sentence( <renewal amount for the line as plain text>, …, trial )`. Shows in classic and block cart and checkout.
  - `CartRules::renewal_amount( array $cart_item ): float` — plan price × quantity (ignores the trial, so the sentence names what renewals cost).

- [ ] **Step 1: Write `tests/integration/cart.php`** (`wc_load_cart(); WC()->cart->empty_cart();` between cases):
  - adding with `['ashbsb_frequency' => '2_week']` → one item with `ashbsb.frequency = 2_week`; totals calculated three times → line subtotal 19.80 (Review Focus 1).
  - one-time add of the same product → 22.00 and no `ashbsb` key.
  - second subscription add with `1_month` → `add_to_cart` returns false, notice text contains `already has a subscription`, cart keeps the `2_week` item (spec: keep the first).
  - same frequency again → allowed.
  - `9_week`, `1_month; x`, and an un-offered `1_year` → refused (Review Focus 4).
  - trial product → line price 0; item data sentence starts `Free for 14 days, then`.
  - item data for the 2-week line contains `every 2 weeks until you cancel`.
  - side door: put two frequencies straight into `WC()->cart->cart_contents` (as a merged persistent cart would), run `check_cart()` → an error notice (Review Focus 2).
  - product changed: add `2_week`, then remove `2_week` from the product's plan and save → `check_cart()` adds an error notice (Review Focus 3).
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement.** Request reads use `wp_unslash`, `sanitize_text_field`, with a phpcs nonce-ignore comment: add-to-cart is a public form with no nonce in WooCommerce, and every value is checked against the product's own plan.
- [ ] **Step 4: Run** → `OK cart`.
- [ ] **Step 5: Commit** — `feat: subscription cart rules and pricing`

---

### Task 4: Buy box, checkout terms, account required

**Files:**
- Create: `src/Product/BuyBox.php`, `assets/css/buybox.css`
- Modify: `src/Cart/CartRules.php` (registration and classic checkout terms), `src/Plugin.php`
- Test: `tests/integration/buybox.php`, additions to `tests/integration/cart.php`

**Interfaces:**
- Produces:
  - `BuyBox::register(): void` — `woocommerce_before_add_to_cart_button` prints `BuyBox::html()` for the current product; `wp_enqueue_scripts` enqueues `assets/ashbi-ui/front.css` (handle `ashbsb-ui`) and `assets/css/buybox.css` (handle `ashbsb-buybox`) only on a product page whose product has a plan.
  - `BuyBox::html( WC_Product $product, Plan $plan ): string` — a `<fieldset class="ashbsb-buybox" data-ashbsb-look="minimal">` with two radios named `ashbsb_purchase` (`one_time` checked by default, `subscribe` labelled `Subscribe and save 10%`, or `Subscribe` when the discount is 0), the subscribe price, and one radio per offered frequency named `ashbsb_frequency` (first checked) labelled with `Terms::label()`. All output escaped.
  - `CartRules::registration_required( bool $required ): bool` on `woocommerce_checkout_registration_required` → `true` when the cart has a subscription.
  - `CartRules::print_checkout_terms(): void` on `woocommerce_review_order_before_submit` → `<p class="ashbsb-terms">` with the cart's terms sentence (classic checkout; blocks show the line item data from Task 3).
- [ ] **Step 1: Write tests**: `buybox.php` — html for a 10 % plan contains both purchase radios, `Subscribe and save 10%`, the price `19.80`, `value="2_week"` and `value="1_month"`, `every 2 weeks`; a 0 % plan says `Subscribe` without `save`; a product title of `<b>x</b>` never appears unescaped. `cart.php` additions — `registration_required( false )` is true with a subscription in the cart and false with only one-time items (Review Focus 5); `print_checkout_terms()` output contains `every 2 weeks until you cancel`.
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement.** CSS uses kit tokens (`--ashbsb-accent` etc.), `:where()` selectors, and `:has(input[value="one_time"]:checked)` to dim the frequency pills.
- [ ] **Step 4: Run** all unit and integration tests → PASS. Push; CI green including Plugin Check.
- [ ] **Step 5: Commit and open the PR** — `Selling: product settings, buy box, cart rules, checkout terms`.

## Done when

- A simple product can be set to subscribe-and-save with chosen frequencies, discount and trial.
- The product page offers one-time or subscribe with frequency pills, no JavaScript needed.
- The cart prices subscribe items correctly, refuses a second frequency with a clear notice, and blocks checkout if the cart or product changes underneath it.
- Cart and checkout (classic and block) show the terms sentence; guests must create an account.
- CI green with HPOS on and off; Plugin Check zero errors.
