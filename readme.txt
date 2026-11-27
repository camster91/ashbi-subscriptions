=== Ashbi Subscriptions ===
Contributors: camster91
Tags: subscriptions, woocommerce, recurring payments, subscribe and save
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Simple subscriptions for WooCommerce. Each subscription is a normal WooCommerce order, and each renewal is a new order.

== Description ==

Ashbi Subscriptions keeps things simple by letting WooCommerce do the heavy lifting.

* The first order is the subscription. Its schedule is saved on that order.
* Every renewal is a normal WooCommerce order, so stock, emails, taxes and reports keep working.
* No extra database tables.

This is an early development version. Selling and charging arrive in later releases.

No tracking, no upsells and no remote requests. Card details are never stored by this plugin.

== Installation ==

1. Install and activate WooCommerce 9.0 or newer.
2. Upload and activate Ashbi Subscriptions.

== Changelog ==

= 0.1.0 =
* Foundation: billing dates, status rules, subscription saved on the WooCommerce order, and a guard against double charges.
