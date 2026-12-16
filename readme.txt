=== Zealot Cashback Rewards for WooCommerce ===
Contributors: wpzealot
Tags: cashback, loyalty, rewards, store credit, woocommerce
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.12.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Cashback in real money, not points. Customers earn a percentage of every order to the cent and spend any amount of it at checkout.

== Description ==

Most loyalty plugins count points and convert them to money at checkout. Zealot Cashback Rewards keeps the balance in your store's currency from start to finish, so a customer who earns $2.72 sees $2.72 and can spend $2.72.

* Earn a percentage of each order, rounded to the cent (nearest, down or up).
* Choose what counts: before or after coupons, with or without shipping, tax and fees.
* A return window: new cashback stays pending until your return period has passed.
* Exclude product categories, products, customer roles and gift card purchases.
* Customers spend any amount, decimals included, from a cashback box in the Cart and Checkout blocks or the classic cart and checkout.
* Spending limits: a minimum to use, a maximum per order, a percentage of the items subtotal, and a minimum order.
* Refunds handled to the cent: partial refunds reverse the same share of the cashback earned and give back the same share of the cashback spent.
* "Earn $X cashback" on product pages (exact per variation), in the cart and checkout, on the order received page and in order emails.
* Emails: "Cashback ready to spend" when the return window ends, and an optional email when you adjust a balance.
* My Account tab with the balance and full history, plus a balance shortcode.
* Admin list of every customer's balance, the total you owe, and manual adjustments with a reason.
* Every movement is recorded in a ledger and can never be paid twice.
* Switching from another program: carry every customer's balance over from TeraWallet, Advanced Coupons store credit, WPLoyalty, Points and Rewards for WooCommerce by WP Swings, myCred, GamiPress, MyRewards or the free YITH WooCommerce Points and Rewards in one step (points converted at their own rate, which you can change), straight from their data on your site (even after you deactivate them), or import a CSV file from any other program. You check a preview first, orders the old program already rewarded are marked so they never earn twice, and nothing can be imported twice.
* WP-CLI: `wp zealot-cashback` totals, balance, adjust, verify, export and import.

Zealot Cashback Rewards is an independent plugin and is not affiliated with or endorsed by Automattic or WooCommerce. Other plugins are named only to describe what can be imported from them; it is not affiliated with their makers either.

== Installation ==

1. Install and activate the plugin. WooCommerce must be active.
2. Go to WPZealot, Cashback Rewards, Settings.
3. Review the settings and tick "Customers earn cashback on their orders". Nothing is earned until you do.

== Frequently Asked Questions ==

= Does deleting the plugin delete customer balances? =

No. Balances are money you owe your customers, so they stay in the database. To remove them on delete, add `define( 'WPZ_CR_DELETE_DATA', true );` to wp-config.php first.

= Can guests earn cashback? =

No. Cashback is held in a customer account, so customers need to be logged in when they order. Guests see "Log in or create an account to earn $X cashback on this order" (or "Log in to earn $X cashback on this order" when your store does not allow sign-up), linking to your login and sign-up pages; once they are logged in they are brought back to the cart or checkout they came from.

= I am switching from another rewards plugin (TeraWallet, Advanced Coupons, WPLoyalty, WP Swings, myCred, GamiPress, MyRewards, YITH). Can I keep my customers' balances? =

Yes. Deactivate the old plugin (you can leave it installed), then go to WPZealot, Cashback Rewards, Import. Its data is found automatically. For points, the value the old plugin gave them is filled in (for example 100 points = 1.00); change it if your customers were told something else. myCred and GamiPress can have several point types, and MyRewards several points pools: each has its own card, and one is imported. From MyRewards, each customer's history is copied too, for them to see. Click Preview to see how many customers it found, the total you will owe, the first 100 customers and anyone it skips, with the reason. Confirm to import: each customer's balance is added to what they already have, orders the old plugin paid cashback on are marked so they never earn again here, and no emails are sent. Running it a second time adds nothing. The YITH import reads the free version and was built from its last published code, so check its preview carefully. From WP-CLI: `wp zealot-cashback import --from=terawallet --dry-run`. Step by step guides for each plugin: https://wpzealot.com/docs/zealot-cashback-rewards/switching/

= I am switching from another cashback, store credit or points program (Smile.io, Yotpo, LoyaltyLion, SUMO Reward Points, YITH premium). Can I keep my customers' balances? =

Yes. Export the balances from your old program as a CSV file with an email column and a balance column (in money, not points), then go to WPZealot, Cashback Rewards, Import. You see how many customers it found, the total you will owe, the first 100 rows and any rows it cannot match before anything is saved. Amounts are added to what customers already have, no emails are sent, and the same file is never imported twice. A pending column, with an available_on date, keeps amounts that are still inside a return period. From WP-CLI: `wp zealot-cashback import balances.csv --dry-run`. How to export from each program and convert points to money: https://wpzealot.com/docs/zealot-cashback-rewards/csv-import/

= I used Smart Coupons store credit. Should I import it? =

Usually not. Smart Coupons store credit is a coupon your customer already holds, and it keeps working alongside cashback. If you do move it, trash those coupons before you import, or customers could spend the same credit twice.

= Can developers extend it? =

Yes. Rates are percentages times 10000 (10% is 100000) and amounts are whole cents.

* `wpz_cr_line_percent` (filter): the rate for one product line. Arguments: rate, product (or null), context (`where`: product, cart or order; `user_id`; `source`: the cart or order; `item`), settings. Every place that shows or pays cashback uses it, so the product page, cart, emails and the amount credited always agree. Mixed rates on one order are added up exactly and rounded once; shipping and fees use the store rate.
* `wpz_cr_order_cashback` (filter): the final amount credited for an order.
* `wpz_cr_earn_message` (filter): every "Earn $X cashback" sentence. Arguments: text, amount, where (product, cart, order), the product, cart or order.
* `wpz_cr_product_is_eligible` and `wpz_cr_is_gift_card` (filters): which products earn.
* `wpz_cr_cashback_awarded`, `wpz_cr_entry_released`, `wpz_cr_entry_voided`, `wpz_cr_ledger_written` (actions): ledger events.
* `wpz_cr_describe_entry` (filter): the wording of a history line, including for your own entry types. `Wpz_Cr_Ledger::record()` accepts any type: a positive amount of a type other than earn, bonus, adjust or migration counts in the balance but not in "lifetime earned".
* `wpz_cr_admin_tabs` (filter) and `wpz_cr_admin_tab_<slug>` (action): your own tabs on the Cashback Rewards screen.
* `wpz_cr_myaccount_after_balance` (action): output below the balance in My Account.

== Screenshots ==

1. The Cashback tab in My Account: what is available now, what is pending and until when, and every change with its order.
2. The product page shows how much cashback the product earns.
3. In the cart, customers choose how much of their cashback to use, and see what this order will earn.
4. At checkout, cashback is applied as a discount the customer can remove.
5. The order email tells the customer what they earned and when they can spend it.
6. Customers: what you owe in total, what is pending, and every customer's balance, sortable and searchable.
7. One customer's history, with a form to add or take away cashback and an optional reason they can see.
8. Settings: the rate, what it is calculated on, rounding, the return window and spending limits.
9. Import balances from a CSV file, with a preview before anything changes.

== Changelog ==

= 0.12.1 =
* Every database query goes through $wpdb->prepare(), table names included (%i placeholders).

= 0.12.0 =
* An order that is cancelled or refunded and then completed again, or whose refund is deleted, earns its cashback again.
* A refund made before an order is completed is no longer counted twice by a later refund.
* Trashing or deleting an order now undoes both the cashback it spent and the cashback it earned, like a cancel; restoring it from the trash puts both back.
* Cashback that could not be taken back because the customer had spent it is recovered from cashback later returned to the same customer.
* Refunds and cancels settle with the customer who earned or spent the cashback, even after the order is moved to another customer.
* Paying an unpaid order from My Account takes its cashback first, and is refused if the balance no longer covers it.
* The cashback discount can no longer be priced from another order through admin-ajax.php by a customer.
* "Before discounts" takes the cashback spent off the base in the same tax basis as the rest of the base.
* Amounts that are not plain numbers (for example 1e3 or a date) are refused everywhere; the CLI export guards cells that a spreadsheet would run as formulas.
* Uninstall with WPZ_CR_DELETE_DATA cancels every scheduled release.
* The same cents on every PHP version.
* Importers: an order the old plugin had already refunded or cancelled no longer gives back more than it earned on a later refund (WP Swings partial refunds included).
* Importers: a stuck or stopped import can be stopped from the Import tab, a failing batch stops after three tries instead of retrying for ever, and the background step is never queued twice.
* Importers: CSV files saved as UTF-16 (Excel "Unicode text") are read correctly, and running the same file again writes nothing.
* Importers: a second point type from the same plugin is imported on its own keys, and undo works with HPOS off and with more than 200 orders.
* Importers: undo is refused while an import is running, and the CLI no longer runs over an import started in the admin.
* Importers: once an import has finished, the saved job keeps only its counts, not customers' emails or notes.
* Plain-text emails show apostrophes and the footer's line breaks correctly.
* Requires WooCommerce 10.4 or later (tested on 10.4 and 11.3).
* The CSV file picker also offers .txt files (Excel's Unicode Text), which the import already read.
* Deleting the plugin with WPZ_CR_DELETE_DATA also removes its order data and email settings, on every site of a multisite network.


= 0.11.0 =
* Import from MyRewards (balances, history and rewarded orders) and from the free YITH WooCommerce Points and Rewards. Stores already moved over from MyRewards by an earlier version are recognised: nothing is imported twice.
* Undoing an import now also removes the refund reversals written on the imported orders since the import.
* A point value smaller than a cent (for example 0.005) is now shown as 10 points = 0.05 instead of being rounded.

= 0.10.0 =
* Import from myCred and GamiPress: pick the point type, check the rate (myCred's WooCommerce exchange rate is filled in; GamiPress has none, so you enter it). Orders myCred already rewarded are marked; orders whose reward it took back in full are left alone.

= 0.9.0 =
* Import from WPLoyalty and from Points and Rewards for WooCommerce by WP Swings: points converted to money at the plugin's own rate (editable), rounded once per customer; orders they already rewarded are marked so they never earn twice. Banned WPLoyalty customers and points held by emails with no account are listed as skipped.

= 0.8.0 =
* Import from TeraWallet and from Advanced Coupons store credit, straight from their data on your site: preview first, every balance added in the background, orders already paid cashback marked so they never earn twice. Works after the old plugin is deactivated; refused while it is still running.
* WP-CLI: `wp zealot-cashback import --sources`, `--from=<source>` and `--undo=<source>`.

= 0.7.0 =
* Import balances from a CSV file (Cashback Rewards, Import, or `wp zealot-cashback import`): preview first, then import in the background. Customers are matched by email; pending amounts keep their date.
* The MyRewards importer and its compatibility links have been removed. Balances and orders already imported keep working exactly as before.
* Stricter input handling and escaping on the settings screen.

= 0.6.0 =
* For developers: a per-product cashback rate hook (wpz_cr_line_percent) used everywhere cashback is shown or paid, a hook for the "Earn $X cashback" wording, admin tab and My Account hooks. Documented in the FAQ.
* Nothing changes for stores that do not use them: amounts are the same to the cent (tested against 5,000 random orders).

= 0.5.1 =
* The cashback emails preview cleanly under WooCommerce, Settings, Emails, with a sample amount (the preview logged PHP warnings before).

= 0.5.0 =
* MailPoet tags: put [custom:cashback_balance], [custom:cashback_pending], [custom:cashback_earned] and [custom:cashback_available_date] in any MailPoet email. The last two fill in from the order that started an order automation. Loaded only when MailPoet is active.

= 0.4.5 =
* "MyRewards links and shortcodes" also sends old MyRewards account links (/my-account/lws_woorewards/, e.g. in emails already sent) to the Cashback tab.
* The My Account Cashback tab stays hidden while cashback is switched off, so the plugin can be installed ahead of a switch with no visible change.
* Settings saved from WP-CLI also refresh My Account links.

= 0.4.4 =
* Guests: "Log in" and "create an account" in the cart and checkout cashback line are links to the site's own login and sign-up pages, and bring the customer back to the cart or checkout once they are logged in (also after social login, and after WordPress sign-up's set-password email).

= 0.4.3 =
* The "Refunded order" email shows the cashback after the refund, not before.
* Cancelling a pending cashback amount also removes its scheduled release.

= 0.4.2 =
* Fix: after a declined card, the cashback the customer chose stays on the cart for the retry (it was dropped).
* Cashback panel: "Use all" and "Remove" are proper outlined buttons that keep their shape on hover, in themes that restyle every button.

= 0.4.1 =
* Import from MyRewards frees memory between batches. On hosts with a persistent object cache it ran out of memory after about 600 orders.

= 0.4.0 =
* Import from MyRewards (admin tab and WP-CLI): balances converted with the pool's point value, history kept for display, rewarded orders marked so nothing is paid twice. Idempotent, with a dry run and an undo for rehearsals.
* WP-CLI commands.

= 0.3.0 =
* Refunds and cancellations: proportional reversal of earned cashback (pending amounts shrink, available amounts are taken back but never below zero) and proportional return of spent cashback.
* Cashback box on the order screen.
* "Earn $X cashback" messages and two customer emails.

= 0.2.0 =
* Spend cashback in the Cart and Checkout blocks and the classic cart and checkout.
* Cashback is taken when the order is placed and returned if the order fails, is cancelled or is deleted.

= 0.1.0 =
* First development version: earning, return window, ledger, My Account tab, admin customers and settings.

== Upgrade Notice ==

= 0.12.1 =
Database queries hardened: every query now goes through prepare(). Includes all the 0.12.0 fixes. Recommended for every store.

= 0.12.0 =
Fixes cases where cashback was given back twice, never taken, or never earned again (re-completed orders, deleted refunds, paying an unpaid order later). Recommended for every store.

= 0.11.0 =
Adds importers for MyRewards and YITH. A store already moved from MyRewards gets nothing twice.

= 0.7.0 =
Adds a CSV import. The old MyRewards importer and its compatibility links are removed; balances and orders it already imported keep working.
