# Ashbi Subscriptions roadmap

Ideas for versions after 1.0.0. Nothing here is built or promised yet; each needs its own plan, tests and Cameron's go-ahead. Everything stays free, with no upsells.

- **PayPal automatic renewals.** 1.0.0 renews automatically through the WooCommerce Stripe Gateway only.
- **Variable products.** Offer subscription plans on product variations.
- **Mixed frequencies in one cart.** Allow, for example, a monthly and a yearly subscription in one checkout.
- **Plan switching.** Let customers move between plans (up or down), with clear proration rules.
- **Sign-up fees.** A one-time fee on the first order.
- **Recurring coupons.** Coupons that apply to some or all renewals, not only the first order.
- **REST API.** Read and manage subscriptions over the WordPress REST API, with proper permissions.
- **Importer from other subscription plugins.** Move existing subscriptions and saved payment methods across safely.
- **Skip limit.** Customers can currently skip without limit; add a store setting for the most skips in a row or per year.
- **Show the card in use under "Payment".** Display the saved card's brand and last four digits (as given by the gateway; never stored by this plugin).

Follow-ups noted in the pre-release review (not needed for 1.0.0):

- **One-time items in My Account.** Show the one-time products bought with the first order on the subscription's page, clearly marked as not renewing.
- **Query tuning.** The hourly sweep and the renewal lookups query order meta by key; check them on large stores and narrow them (for example, fewer full ID lists per run) if needed.
- **Template variable prefixes.** Give the variables passed to the email and My Account templates the plugin's prefix, keeping the old names working for themes that copied the templates.

Owner decisions from the independent review (1.0.0 documents today's behaviour in the readme and on the product's Subscription tab):

- **Renewal price field / use regular price.** Renewals charge the price at sign-up, including a sale price that was running then, until the customer subscribes again. Decide whether to add a per-product renewal price, or to base renewals on the regular price.
- **Re-rate shipping per renewal.** Renewal shipping repeats the first order's shipping charge. Decide whether to work shipping out again for each renewal (rates, zones and free-shipping thresholds may have changed).
