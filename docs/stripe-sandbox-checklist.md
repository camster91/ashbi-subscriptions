# Stripe sandbox checklist

Run this on a test store before each release. Use Stripe **test mode** only. Never live keys.

## Setup

1. Fresh WordPress (6.6+) with WooCommerce (9.0+), the official WooCommerce Stripe plugin and Ashbi Subscriptions.
2. Stripe plugin: test mode on, test keys in, **saved cards on**, webhook set up (Stripe → Developers → Webhooks, or the Stripe CLI).
3. WooCommerce → Settings → Subscriptions: reminder 3 days, retries `1,3,5`.
4. Products:
   - **A:** subscriptions on, monthly and every 2 weeks, 10% off.
   - **B:** same, plus a 7-day free trial.
   - **C:** a **virtual** (or downloadable) product, subscriptions on, monthly, with a 7-day free trial. Nothing to ship, so its checkout total is $0.
5. WP-CLI on the test store makes the time jumps below one command each. (No WP-CLI? Use the admin way under each step.)

Test cards (any future date, any CVC):
- Works: `4242 4242 4242 4242`
- Saves, then declines every charge: `4000 0000 0000 0341` (it also fails at checkout, so only add it as a saved card)
- Asks for approval (3D Secure): `4000 0027 6000 3184`

## Time jumps

Renewals only run once their date has passed, so "Run" on a job a month away does nothing. Use these instead. `ID` is the subscription's first order number.

**Make it due and renew now**
```
wp eval 'Ashbi\Subscriptions\Subscription::get_fresh(ID)->set_next_payment(new DateTimeImmutable("-1 minute")); Ashbi\Subscriptions\Renewal\Runner::run(ID);'
```
Admin way: on the order's Subscription box set "Next payment" to today and update. It keeps the original time of day, so once that time has passed, go to Tools → Scheduled Actions, find `ashbsb_renew` for the order and click Run.

**End a pause now**
```
wp eval 'Ashbi\Subscriptions\Subscription::get_fresh(ID)->set_pause_until(new DateTimeImmutable("-1 minute")); Ashbi\Subscriptions\Renewal\Runner::run(ID);'
```

**Run a retry now**: Tools → Scheduled Actions → `ashbsb_retry` for the renewal order → Run. (Retries don't wait for their date when run by hand.)

**Send the reminder now**: on the order's Subscription box set "Next payment" to 3 days from today and update. The `ashbsb_remind` job lands at about now; run it from Tools → Scheduled Actions.

## Checks

| # | Do this | Expect |
|---|---|---|
| 1 | Buy product A as "Subscribe and save" with `4242…` (classic checkout) | Order paid. Note: subscription started. Next date about a month out. Card listed in My Account → Payment methods. |
| 2 | Same with the block checkout | Same as 1. The terms line shows at checkout. |
| 3 | Make order 1 due and renew now | A new order, paid, same items and price. Next date moves a month. One charge in the Stripe dashboard. |
| 4 | On the order's Subscription box, set "Next payment" back to the date you just billed in 3 and update | Refused: "A renewal order already exists for that date." No second order, no second charge. |
| 5 | Send the reminder now | Renewal reminder email. |
| 6 | Buy product A with `4242…`. In My Account → Payment methods add `…0341`. In My Account → Subscriptions → the subscription → **Card for future orders**, pick it and click **Use this card**. Make it due and renew now | Renewal order failed. Note: "Retry 1 of 3". An `ashbsb_retry` job queued for tomorrow. Subscription still Active. |
| 7 | Run the three retries | After the last one: subscription "Payment failed". The payment-failed email arrives with a Pay now link. No more charge attempts. |
| 8 | Pay with that link using `4242…` | Renewal paid. Subscription Active again. Next date in the future. No extra charge for the missed time. |
| 9 | Buy product A with `…3184` (approve at checkout). Make it due and renew now | "Please approve" email with a link. Approving pays the order. |
| 10 | On subscription 1: **Card for future orders** → **Add a new card**, add a second `4242…` card, pick it, **Use this card**. Make it due and renew now | Charged to the new card (check the payment method ID in Stripe). |
| 11 | Buy product B (trial) with `4242…`. Then buy product C (virtual trial, $0 total) with `4242…`, once with the classic checkout and once with the block checkout | Each: the card form is shown even though the total is $0. $0 order. Card saved (a SetupIntent in Stripe, card listed in My Account → Payment methods). Status "Free trial". Next date = trial end. |
| 12 | Make the trial due and renew now | A paid renewal at the subscription price. Status Active. |
| 13 | Skip next order | Next date moves one period. No order or charge on the skipped date. |
| 14 | Pause for 2 orders, then end the pause now | Paused email. No charges while paused. Back to Active; billed on its next date. |
| 15 | Cancel (two clicks, type a reason) | Cancelled email with a reference. Status "Cancels at period end". Reason shows in the admin Subscription box. Make it due and renew now: no charge, status Cancelled. |
| 16 | On another subscription: pause, cancel, then "Keep my subscription" | Back to Paused (not Active), with the same restart date. |
| 17 | Admin: pause, resume and change the next date from the order's Subscription box | Each change shows in the order notes. Renewals follow the new date. |
| 18 | Turn off "saved cards" in Stripe, make one due and renew now | Manual renewal: a pending order and the invoice email. No charge attempt. |
| 19 | Deactivate the Stripe plugin, make one due and renew now | Manual renewal. No errors. |
| 20 | Settings → Storefront look: pick Bold and an orange accent | The subscribe box and the Subscriptions page use the orange accent. |
| 21 | Turn HPOS off (WooCommerce → Settings → Advanced → Features; with existing orders, turn on compatibility mode and let it sync first), then repeat 1, 3 and 15 | Same results. |
| 22 | Delete the plugin (with "Delete all plugin data when the plugin is deleted" off, then on) | Off: settings, jobs and product settings stay. On: they're gone. Orders and customers stay either way. |
| 23 | In Stripe, turn on Klarna (or Afterpay/Clearpay, or iDEAL). Put product A in the cart as "Subscribe and save" and go to checkout (classic and block); then as "One-time purchase" | Subscription cart: Klarna (Afterpay, iDEAL) not offered; cards are. One-time cart: Klarna offered. |
| 24 | Buy product B (trial) with `4242…` as a new customer. Then, with the same account, and again as a guest with the same email, put product B in the cart | Second time: a notice says a free trial was already used; the line and the terms show today's price (no "Free for 7 days"); the order is charged. |
| 25 | As a guest, put product B in the cart with a new email, then at checkout type the email used in 24 and place the order. Once with the classic checkout, once with the block checkout | Classic: stopped once with "You've already had a free trial…"; the total now shows the price, and placing it again charges it. Block: the order is refused with the same message; after the page refreshes the total shows the price. Never a $0 order. |
| 26 | In Stripe, turn on Apple Pay / Google Pay (express checkout) for product pages. Open product A, then a product without subscriptions | Product A: no express buttons. Other product: buttons shown. Cart and checkout: buttons shown. |
| 27 | WooCommerce → Settings → General time zone set to a zone behind UTC (e.g. Toronto). Subscribe late in the evening on the last day of a month | The Subscription box shows the billing day as that day (store time), not the 1st. |
| 28 | WooCommerce → Settings → Subscriptions on the configured sandbox; then turn off "saved cards" in Stripe and reload; turn it back on | Configured: every line "Ready" (Stripe mode line says test mode). Saved cards off: that line "Needs attention" with a working "Fix it" link, the Subscription box says "Invoice email" with the reason, and a warning shows on the Orders screen. Back on: all clear. |

Write down anything that doesn't match, with the order number.
