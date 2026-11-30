# Stripe sandbox checklist

Run this on a test store before each release. Use Stripe **test mode** only. Never live keys.

## Setup

1. Fresh WordPress (6.6+) with WooCommerce (9.0+), the official WooCommerce Stripe plugin and Ashbi Subscriptions.
2. Stripe plugin: test mode on, test keys in, **saved cards on**, webhook set up (Stripe → Developers → Webhooks, or the Stripe CLI).
3. WooCommerce → Settings → Subscriptions: reminder 3 days, retries `1,3,5`.
4. A product with subscriptions on: monthly and every 2 weeks, 10% off.
5. Install WP Crontrol (or use Tools → Scheduled Actions) so you can run jobs now instead of waiting.

Test cards (any future date, any CVC):
- Works: `4242 4242 4242 4242`
- Declined: `4000 0000 0000 0341` (saves fine, declines later)
- Asks for approval (3D Secure): `4000 0027 6000 3184`

## Checks

Tick each one. "Run the renewal" means: Tools → Scheduled Actions → find `ashbsb_renew` for the order → Run.

| # | Do this | Expect |
|---|---|---|
| 1 | Buy the product as "Subscribe and save" with `4242…` (classic checkout) | Order paid. Order notes show the subscription started. Next date about a month out. Card saved under My Account → Payment methods. |
| 2 | Same with the block checkout | Same as 1. Terms line shows at checkout. |
| 3 | Run the renewal for order 1 | A new order, paid, same items and price. Next date moves a month. Only one charge in the Stripe dashboard. |
| 4 | Run the renewal again right away | Nothing new. No second charge. |
| 5 | Check the inbox 3 days before a date (or run `ashbsb_remind`) | Renewal reminder email. |
| 6 | Subscribe with `…0341`, then run the renewal | Renewal order failed. Note: "Retry 1 of 3". An `ashbsb_retry` job queued for tomorrow. |
| 7 | Run the three retries | After the last: subscription "Payment failed", the "payment failed" email arrives with a Pay now link. No more charges. |
| 8 | Pay with the link using `4242…` | Renewal paid. Subscription active again. Next date in the future. No extra charge for the missed time. |
| 9 | Subscribe with `…3184` (approve at checkout), then run the renewal | "Please approve" email with a link. Approving pays the order. |
| 10 | My Account → Subscriptions → Change card: add `4242…`, choose it, run the renewal | Charged to the new card (check the last 4 in Stripe). |
| 11 | Skip next order | Next date moves one period. No order or charge on the skipped date. |
| 12 | Pause for 2 orders, then wait or set the pause end to now and run the sweep (`ashbsb_sweep`) | Paused email. No charges while paused. Restarts on its own and bills on the restart date. |
| 13 | Cancel (two clicks, add a reason) | Cancelled email with a reference. Status "Cancels at period end". No charge on the next date, then "Cancelled". Reason in the order notes. |
| 14 | Cancel, then "Keep my subscription" | Back to active. Renews as normal. |
| 15 | Admin: pause, resume and change the next date from the order's Subscription box | Each change shows in the order notes. Renewal follows the new date. |
| 16 | Turn off "saved cards" in Stripe, then run a renewal | Renewal is manual: pending order plus the invoice email. No charge attempt. |
| 17 | Deactivate the Stripe plugin, then run a renewal | Manual renewal. No errors. |
| 18 | Turn HPOS off (WooCommerce → Settings → Advanced → Features), repeat 1, 3 and 13 | Same results. |
| 19 | Delete the plugin | Its settings and jobs are gone. Orders stay. |

Write down anything that doesn't match, with the order number.
