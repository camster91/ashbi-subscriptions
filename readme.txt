=== Ashbi Subscriptions ===
Contributors: camster91
Tags: subscriptions, woocommerce, recurring payments, subscribe and save, stripe
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Simple "subscribe and save" for WooCommerce. Every subscription is a normal order, and every renewal is a new order.

== Description ==

Ashbi Subscriptions adds a "Subscribe and save" option to your WooCommerce products. It keeps things simple by letting WooCommerce do the heavy lifting.

* **The first order is the subscription.** Its schedule is saved on that order. No extra database tables, no custom post types.
* **Every renewal is a normal WooCommerce order.** Stock, emails, taxes, shipping and reports keep working the way you know.
* **Automatic card renewals with Stripe.** Renewals are charged to the saved card through the official WooCommerce Stripe plugin. This plugin never sees or stores card details.
* **Manual renewals for every other payment method.** The renewal order is created and the customer gets WooCommerce's invoice email with a pay link.

= For shoppers =

* "One-time purchase" or "Subscribe and save" on the product page, with a choice of how often.
* Clear terms in the cart and at checkout, like "$19.80 every 2 weeks until you cancel". Classic and block checkout.
* A Subscriptions page in My Account: skip the next order, pause for 1 to 3 orders, resume, cancel in two clicks (it ends at the end of the paid period), pay a failed renewal, and change the saved card.
* A reminder email a few days before each renewal.

= For store owners =

* A "Ready to renew" checklist under WooCommerce → Settings → Subscriptions shows whether renewals will charge cards, with a "Fix it" link for each problem.
* Each subscription's Subscription box says how it renews: "Card, charged automatically" or "Invoice email" and why. A warning appears on WooCommerce screens if a store setting would turn card renewals into invoices.
* Per product: turn subscriptions on, choose the frequencies (weekly to yearly), a discount and an optional free trial.
* A "Subscriptions" view on the Orders screen, and a Subscription box on each order to pause, resume, cancel or change the next date.
* Failed card payments are retried after 1, 3 and 5 days (you can change this). After the last try the subscription is on hold ("payment failed") and the customer gets a pay link. Nothing is charged again until they pay.
* If the customer's bank asks them to approve a payment (3D Secure), they get an email with a link to approve it.
* Emails are normal WooCommerce emails you can turn on or off and override in your theme: renewal reminder, payment failed, approve your payment, paused, cancelled.
* Storefront look settings: seven looks (Minimal, Editorial, Bold, Glass, Glow, Brutal and Aura), corners, shadow, font, light/dark/auto and your accent colour. Match my site fills them in from your theme.
* Works with WooCommerce's High-Performance Order Storage (HPOS) on or off.

= Not included =

To stay simple, version 1 doesn't do: PayPal automatic renewals, variable products, different frequencies in one cart, switching plans, sign-up fees, instalments, recurring coupons, a REST API, or importing from other subscription plugins.

= Privacy =

No tracking, no upsells and no remote requests from this plugin. Subscription details live on the store's own orders, so WooCommerce's personal data exporter and eraser cover them. Card payments are handled by the WooCommerce Stripe plugin. Deleting the plugin keeps its data unless you turn on "Delete all plugin data when the plugin is deleted"; orders and customers are never deleted.

== Installation ==

1. Install and activate WooCommerce 9.0 or newer.
2. For automatic card renewals, install the official WooCommerce Stripe Payment Gateway and turn on "saved cards" in its settings.
3. Upload and activate Ashbi Subscriptions.
4. Edit a product, open the "Subscription" tab, turn it on and pick the frequencies.
5. Optional: WooCommerce → Settings → Subscriptions for reminders, retries and the look.

== Frequently Asked Questions ==

= Which payment methods renew automatically? =

Cards through the official WooCommerce Stripe plugin, with its "saved cards" setting on. Every other payment method renews manually: the customer gets an invoice email with a pay link.

One-off Stripe methods such as Klarna, Afterpay or iDEAL can't be charged again, so they aren't offered at checkout when the cart has a subscription.

= How can I check that renewals will charge cards? =

Open WooCommerce → Settings → Subscriptions. The "Ready to renew" checklist at the top checks, on your own site, that the Stripe plugin is active and up to date, card payments and saved cards are on, the hourly renewal check is running, and a product offers subscriptions. If something would turn card renewals into invoice emails, its line says "Needs attention" with a "Fix it" link, and a warning shows on WooCommerce screens. Each subscription's Subscription box also has a Payment line saying whether it will be charged automatically or sent an invoice, and why. Nothing is sent to Stripe or anywhere else to make these checks.

= Does each renewal charge the same price, and what about shipping? =

Each renewal charges the price at sign-up: the product's price when the customer subscribed (including any sale price running then), minus the subscribe discount. It stays the same for that subscription, even if you change the product's price later. To get the new price, the customer cancels and can subscribe again.

Shipping on each renewal repeats the shipping charge of the first order; it isn't worked out again for each renewal.

= Can a customer get the free trial more than once? =

No. A free trial is given once per customer: if an earlier subscription for the same account or billing email had a free trial, the new one is charged from the first day, and the cart says so. Developers can allow repeat trials with the `ashbsb_allow_repeat_trial` filter.

= Do Apple Pay and Google Pay buttons work with subscriptions? =

Stripe's express buttons (Apple Pay, Google Pay) are hidden on product pages that offer "Subscribe and save", because they buy the product once and skip the subscribe choice. They still show on other products, and in the cart and at checkout.

= What happens when a card is declined? =

The renewal is tried again after 1, 3 and 5 days. If it still fails, the subscription is put on hold and the customer gets a "payment failed" email with a pay link. When they pay, the subscription carries on from the next date. They aren't charged for the time it was on hold.

= Can a customer cancel by themselves? =

Yes, from My Account → Subscriptions, in two clicks. The subscription stays active until the end of the period they already paid for, and they get a confirmation email. They can change their mind before then.

= What if I cancel, refund or trash a subscription's first order? =

A full refund of the first order cancels the subscription straight away, and it is never billed again. WooCommerce marks an order "Refunded" once its whole total has been refunded, or when you set that status yourself. Cancelling the first order or moving it to the trash does the same. Any unpaid renewal order is cancelled too.

This can't be undone: restoring the order or changing its status back does not restart the subscription, because a cancelled subscription stays cancelled. The customer can subscribe again from the product page.

A partial refund of the first order (less than its total) leaves the subscription running. Refunding a renewal order, in full or in part, never cancels the subscription. To stop it, cancel it from the Subscription box on the first order.

= Does a guest need an account? =

Yes. When the cart has a subscription, an account is created at checkout so the customer can manage it later.

= Does it work with the block checkout? =

Yes, with both the block checkout and the classic checkout.

= Can I change how the emails or the account page look? =

Yes. Copy the templates from the plugin's `templates` folder into `yourtheme/woocommerce/` and edit them there.

= Which looks can the subscribe box use? =

Minimal, Editorial, Bold, Glass, Glow, Brutal and Aura, the same looks as the other Ashbi plugins. Pick one under WooCommerce → Settings → Subscriptions. Corners can be left on Look default, or set to Sharp, Soft or Round. Shadow can be None, Soft or Hard, and Font can be Serif, Grotesk or Mono (fonts already on the visitor's device, so nothing is downloaded). Match my site fills in your theme's accent, corners and light or dark setting. On Glow, Brutal and Aura the subscribe box and the subscription in My Account sit on a card.

= What happens to subscriptions if I delete the plugin? =

Nothing is lost by default: the plugin's settings, scheduled renewals and the subscription settings on your products stay, so if you install it again everything carries on. Renewals don't run while the plugin is gone.

To remove the plugin's data as well, first turn on "Delete all plugin data when the plugin is deleted" under WooCommerce → Settings → Subscriptions, then delete the plugin. That removes its settings, scheduled renewals and reminders, and the subscription settings on products. Orders (including subscription and renewal orders and the subscription details on them) and customers are never deleted, because they're your store's order history. On multisite, each site's own setting decides for that site.

== Screenshots ==

1. The subscribe box on a product page.
2. Subscription terms at checkout.
3. The Subscriptions page in My Account.
4. The Subscription box on an order.
5. Settings.

== Changelog ==

= Unreleased =
* Three new looks from the shared Ashbi UI kit 1.1.0: Glow, Brutal and Aura. The subscribe box and the subscription page sit on the look's card.
* New Corners setting: Look default, Sharp, Soft or Round.
* New Shadow (None, Soft or Hard) and Font (Serif, Grotesk or Mono) settings. Unset, nothing changes.
* New Match my site button: fills in the look settings from your theme.
* A light accent colour (such as yellow) now gets black text on chosen buttons.

= 1.0.0 =
* First public release: subscribe and save on products, renewals as normal WooCommerce orders, automatic Stripe card renewals, retries and payment-failed handling, customer self-service in My Account, emails, admin tools and look settings.
* A "Ready to renew" setup checklist, a Payment line in the Subscription box, a warning when a store setting would turn card renewals into invoices, and an order note on any renewal invoiced instead of charged.

== Upgrade Notice ==

= 1.0.0 =
First release.
