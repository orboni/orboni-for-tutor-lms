=== Orboni for Tutor LMS ===
Contributors: orboni
Tags: crypto, cryptocurrency, usdt, bitcoin, tutor lms
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.6
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell courses for USDT, USDC, BTC, ETH and other coins, paid straight to your own wallets. Non-custodial: Orboni never holds your money.

== Description ==

Orboni adds "Crypto" to Tutor LMS's own checkout. The student presses Pay now, picks a coin on Orboni's payment page and pays from any wallet or exchange. The money goes straight to the wallet addresses you set in your Orboni dashboard; Orboni never receives, holds or forwards it. When the payment is final on the chain, the order is marked paid by itself and the student is enrolled.

It is a payment method for Tutor LMS's native eCommerce (Tutor LMS → Settings → Monetization: Tutor LMS), set up beside PayPal under Payment Methods. It works with the free Tutor LMS; Tutor LMS Pro is not needed.

**What students can pay with**

* **USDT** on TRON, Ethereum, BNB Chain, Solana, TON, Polygon, Arbitrum, Optimism and Avalanche
* **USDC** on Ethereum, Base, Solana, Polygon, Arbitrum, Optimism, Avalanche, BNB Chain and Stellar
* **DAI** and **PYUSD**
* **BTC**, **ETH**, **BNB**, **SOL**, **TRX**, **POL**, **AVAX**, **LTC**, **DOGE**, **BCH**, **XRP**, **XLM** and TON's **GRAM**

The payment page offers only the coins you have set a wallet for in the Orboni dashboard.

**How it works**

* The student picks "Crypto" at checkout and is sent to Orboni's payment page, in their language, with the courses and the order's total in your site's currency.
* The page shows the exact amount in the chosen coin, an address and a QR code, and follows the transfer on the chain.
* Orboni tells your site with a signed webhook, at the Webhook URL Tutor LMS shows for the method, and the order moves on: payment Pending while it confirms, then Paid — Tutor LMS completes the order and enrols the student.
* Without a webhook the plugin still reads the payment back when the student returns to your site, and checks again by itself: a few minutes later, up to a day after the payment page expires (Orboni still takes a payment that arrives that late), and for two weeks while a payment is on its way or held for your review.

**Built for real orders**

* Underpaid and reversed payments, and payments held for your review, keep the order's payment Pending with a line in its history, so nobody is enrolled by mistake; a reversed payment pauses the enrolment until it is paid again. If money on its way, held, part paid, or paid short of a total that grew since, then leaves the chain or is never confirmed, the order is unpaid again at once, so the student can pay it, and you get an email. An overpaid order is marked paid, and a line says how much arrived.
* A second payment on an order already paid, more money after it was paid (as Orboni's webhook reports it), money held for your review or part paid on another payment page of a paid order, and a payment for an order you cancelled or marked paid by hand get a line in the order's history and an email; so does that money if it then leaves the chain. Part of a payment on an order you marked paid by hand is never called extra: the line asks you to check first. An order you marked paid by hand is never taken back, nor its payment taken from a crypto page.
* A paid order set to unpaid or cancelled (Mark as unpaid, Cancel, another plugin) gets a line in its history and an email; nothing is changed back.
* A student who presses Pay again gets the same payment page while it has more than five minutes left, or whatever time it has left once they have chosen a coin on it, as long as the order's total is the same: after a discount, say, they get a new page, and a payment on the older one is then a second payment, with a line and an email. An order whose page ran out stays unpaid, and the student pays it again from their order list.
* The payment page's back link closes that page while nothing is paid and no coin is chosen on it, and brings the student back to Tutor's checkout for the order, to pay again or another way. A page where the student has chosen a coin is left open, since they may have sent the payment from an exchange, a line says so, and the student is told that a payment already sent to it still counts; Orboni's payment page chooses the coin by itself when it offers a single coin on a single network, so then the back link leaves the page open. With a payment on its way, the page is left open and the student is told so. A student back from a page still open, before paying, gets that same page again, never a newer one, as long as it asks what the order costs now: if you raised the order's total since, they are told to contact you if they already paid that page, or to pay the order again.
* What the student reads after paying fits their payment: on its way, held for your review, part paid, or paid on a page that asks less than the order now costs. A student back to an order you cancelled is told it can no longer be paid.
* An order you cancel, put in the trash or delete has its payment pages closed at Orboni while they could still be paid, so money sent to them later is held for your review instead of paying the order. A page with a payment already on its way is left open, and a line in the order's history asks you to check it in the Orboni dashboard.
* Test keys let you try the whole flow before you take real payments.

Your site can sell in US dollars, euros, pounds, Swiss francs, złoty, Czech koruna, forints, lei, Danish, Swedish and Norwegian kroner, Icelandic krónur, lira, yen, won, yuan, Hong Kong and Singapore dollars, rupees, rupiah, ringgit, pesos (Philippine and Mexican), baht, shekels, Australian, New Zealand and Canadian dollars, reais, rand, hryvnias, Argentine and Chilean pesos, dirhams, riyals, Taiwan dollars and đồng. Orboni turns the price into dollars at the rate of the day (the European Central Bank's, or the market's for a currency the ECB does not publish), and the student pays that in the coin they pick. A payment is worth at least $1.

== Installation ==

1. Install and activate the plugin (Tutor LMS 3.9.9 or later must be active, monetised by Tutor LMS itself).
2. Sign up at [orboni.com](https://orboni.com), add a project and set the wallet addresses you want to be paid to.
3. In the Orboni dashboard, under Developers → API keys, copy the secret key. Use a test key (`sk_test_…`) first.
4. In WordPress, go to Tutor LMS → Settings → Payment Methods, open "Crypto (USDT, USDC, BTC and more)" and paste the secret key.
5. In the Orboni dashboard, under Developers → Webhooks, add an endpoint with the Webhook URL the method shows (`https://your-site.example/wp-json/tutor/v1/ecommerce-webhook/orboni`) and paste its signing secret (`whsec_…`) into the method's settings. Switch the method on and press Save Changes.
6. Buy a course as a student. Once it works, switch to your live key.

== Frequently Asked Questions ==

= Does Orboni hold my money? =

No. Students pay to the wallet addresses you set in your dashboard, and the money is yours from the moment it is on the chain. Orboni watches the chain and tells your site; it never has your keys or your coins.

= Do I need Tutor LMS Pro? =

No. The method plugs into the free Tutor LMS's own checkout. It does not take subscriptions: Tutor offers it for courses and bundles bought once.

= I sell my courses through WooCommerce or Easy Digital Downloads. =

Then use Orboni for WooCommerce or Orboni for Easy Digital Downloads instead: this plugin is for sites where Tutor LMS sells the courses itself.

= My site is not in US dollars. =

Orboni takes 37 currencies, listed above: the payment page shows the order's total in your site's currency, and the student pays its worth at the rate of the day. With a currency outside the list crypto is not offered at checkout, and the payment settings say so.

= What happens if a student sends too little or too much? =

Too little: the payment page asks for the rest, and the order's payment is Pending with a line in its history. If the page expires part paid, it stays Pending for you to settle with the student. Too much: the order is marked paid, and a line says how much arrived in all; send the difference back from your own wallet. Only a payment far above the total (over twice it, and over $50 more) to a Bitcoin-style address is held for your review in the Orboni dashboard first, since it may be someone else's payment; the order stays Pending until you accept it there.

= How do refunds work? =

The money is in your wallet, so you send a refund from there and record it in the Orboni dashboard. Then mark the order refunded in Tutor LMS (Orders → the order → Refund), which can also take the enrolment away.

= My site uses plain permalinks. =

Tutor's Webhook URL then does not answer; the payment settings show the address to use instead (`/?rest_route=/tutor/v1/ecommerce-webhook/orboni`).

= Where are the logs? =

What happened to each order is in its history in Tutor LMS → Orders. Requests and webhooks are written to the PHP error log (wp-content/debug.log with WP_DEBUG_LOG) with "Debug log" set to "Requests and webhooks too"; errors are written either way. Keys and signing secrets are never logged.

= Can I use one Orboni project for several sites? =

Yes. Each site adds its own webhook endpoint, and each one acts only on its own orders.

== External services ==

This plugin connects to Orboni (https://orboni.com), the payment service it exists for. Without it the plugin does nothing.

* **When a student presses Pay now with "Crypto"**, the plugin sends Orboni the order's total and currency, the courses' titles, the order's number, your site's name, the student's email address and language, the addresses to return the student to, the order's id and a short hash of your site's address (to tell your sites apart). Orboni uses them to draw the payment page and to send the student a receipt.
* **When the student returns, when a webhook arrives, and in scheduled checks after the payment page is opened, for a day after it expires, for two weeks while a payment is on its way or held for review, and for two days after the order is paid (or its payment taken back)**, the plugin asks Orboni for the payment's status by its session id. When the student leaves the payment page by its back link, the plugin reads that page and asks Orboni to close it if nothing is paid and no coin is chosen on it. **When an order is cancelled, put in the trash or deleted in Tutor LMS**, the plugin reads those of its payment pages that could still be paid (not one it last saw paid, or run out more than a day ago) and asks Orboni to close those with no payment on its way.
* **Orboni sends your site webhooks** about the payment to `/wp-json/tutor/v1/ecommerce-webhook/orboni`, signed with your endpoint's secret.
* The student pays on Orboni's own payment page at `https://orboni.com/pay/…`.

Every request carries your Orboni secret key. Orboni's [Terms of Service](https://orboni.com/page/terms-of-service) and [Privacy Policy](https://orboni.com/page/privacy-policy) apply.

== Screenshots ==

1. "Crypto" at Tutor's checkout.
2. Orboni's payment page: the coin, the amount, the address and its QR code.
3. The method's settings in Tutor LMS → Settings → Payment Methods.
4. An order paid with crypto, with its history.

== Changelog ==

= 1.0.6 =
* Your site tells its own payment pages by its home address as saved in Settings → General, not as a language plugin (WPML's or Polylang's language folders) or a request over https changes it, so a page opened from another language's address is never taken for another site's, and its webhook always reaches its order. Pages opened before the update are still recognised.
* A student back from a payment page that asks less than the order costs now (you raised its total since) is no longer sent back to that page, nor told that a payment on it pays the order: they are asked to contact you if they already sent one, or to pay the order again.
* What the student reads on "Order Confirmed" fits their payment: a payment held for your review, part of a payment, or one made on a page that asks less than the order now costs is no longer called "on its way". A student back to an order you cancelled is told it can no longer be paid, not to pay it from their order list, and one back while Orboni cannot be reached is told the payment could not be checked yet, not that the page closed.
* Money on its way to another payment page of a paid order, or to a cancelled or trashed order, gets a line in the order's history saying it is on its way (before, a cancelled order's said it had arrived, with 0.00 received), and another once it arrives (with an email) or if it never does: that page is checked again while the money is on its way, until two weeks after the page's end.
* A student back from a payment page still open is sent back to it whatever time it has left (before, under five minutes left, they were told it had closed), and one who paid part of it goes back to it to send the rest.
* A payment for an order in the trash says the order is in the trash, not that it was cancelled. When part of a payment on a cancelled or trashed order later leaves the chain, the line says so and how much still counts as received, instead of announcing a second payment to send back.
* Deleting the plugin also removes an order's lock that a request which stopped half way left behind.

= 1.0.5 =
* The payment page's back link no longer closes a page where the student has chosen a coin, since they may have sent the payment from an exchange (it stays open, with a line in the order's history, once), nor one past its time. Pay again goes back to a page with a coin chosen, for the same total, instead of opening a second one beside it. The student is told that a payment already sent to the page they left still counts.
* A payment page of another site or another order (in a copy of your site's database, say) is never closed from your site, by the back link or when an order is cancelled, trashed or deleted.
* When money that was on its way, held for your review, part paid, or paid short of a total that grew since, leaves the chain or is never confirmed, the order is unpaid again at once, and the student can pay it again; before, it stayed Pending until its payment page ran out. A line says what happened, and you get an email.
* A second payment on an order already paid, more money after it was paid (as Orboni's webhook reports it), money held for your review or part paid on another payment page of a paid order, and a payment for an order you cancelled or marked paid by hand now email you too, besides the line in the order's history, and so does that money if it then leaves the chain. Part of a payment on an order you marked paid by hand is no longer left unsaid, and is never called extra.
* An order you marked paid by hand while one of its crypto payment pages had money on its way is no longer taken as paid by that page: money that arrives on it, or leaves the chain, gets a line and an email, and the order is never taken back.
* A paid order set to unpaid or cancelled (Mark as unpaid, Cancel, another plugin) gets a line in its history and an email.
* Long course titles are shortened for the payment page without PHP's mbstring extension, which WordPress does not require.

= 1.0.4 =
* An order deleted for good with Tutor LMS's bulk Delete has its payment pages closed at Orboni while they could still be paid, as a cancelled or trashed order's are, so money sent to them later is held for your review. Before, its pages stayed open. A deleted order keeps no history, so a page with money on its way, or one that could not be read or closed, is named in the PHP error log, where the plugin writes its errors whatever its Debug log setting.
* While Orboni cannot be reached, cancelling, trashing or deleting orders, one or many, no longer waits for Orboni page after page (up to 40 seconds each): each payment page is asked once, with a five-second wait, and once Orboni does not answer, the rest of that request's pages are not asked. Each page left unread gets its line in the order's history (a deleted order's, in the PHP error log), asking you to check it in the Orboni dashboard; none is ever closed unread.

= 1.0.3 =
* The return and back addresses name the payment page. A student back from an older page is taken to that page while it is open, or to "Order Confirmed" once it is paid, never to a newer page; its back link closes that page only.
* The payment page's back link closes the page only while it is open with nothing paid on it. Before, it closed the page whatever was on it: a student who had paid and then pressed it (the payment page offers it while a payment confirms) had the payment held for your review. Now the page is left open and the student is told the payment is on its way.
* When the order's payment page cannot be read (Orboni not reachable), Pay again says to try again in a minute instead of opening a second page, which could have let the order be paid twice. Only a page Orboni does not know is left for a new one.
* Scheduled checks go on for a day after the payment page expires (3, 8, 24 and 25 hours after it), since Orboni still completes a payment that arrives that late. Before, the last one was 65 minutes after, and a late payment with no webhook was not recorded.
* A payment on its way or held for your review is checked again, further apart over time, for 14 days, so the order is marked paid once the payment is final or accepted, also without a webhook. A check that fails meanwhile is tried again for as long, not only for three days.
* A page Orboni does not know (after switching between test and live keys, say) is no longer read again every few minutes for three days.
* An order cancelled or put in the trash in Tutor LMS has its payment pages closed at Orboni while they could still be paid: open, or expired less than a day ago and not held for review. Money sent to them then is held for your review in the Orboni dashboard. A line in the order's history says so, or asks you to close a page there when that could not be done. A page with money on its way, part paid while open, or paid and not recorded yet is never closed, since that would hold the payment for review: a line asks you to check it in the Orboni dashboard. A page that cannot be read is not closed either: a line names it. A page last seen paid, or run out more than a day ago, is not asked about, so putting many old orders in the trash sends nothing to Orboni.

= 1.0.2 =
* When Tutor LMS cannot finish a paid order (the order itself, the enrolment or the earnings), the plugin tries again, also when Orboni sends the webhook again, instead of taking the payment as done.
* A paid order is read back for two days, so money that left the chain, or came back, is seen even when its webhook is lost. Taking an order back is tried again too when Tutor LMS could not finish it.
* Two orders paid in one scheduled run no longer give the first one its earnings twice.
* Pay pressed again after a payment arrived records the payment instead of opening a second page. A student back while a payment cannot be recorded yet is told it is on its way, not that it failed.
* The scheduled checks read the order's newest ten payment pages, not only the last one, and an older page holding money keeps the order Pending when a newer one runs out.
* A line says so when a paid order's course takes no enrolment (it is not published, or its enrolment is closed), or when money left the chain for a cancelled or refunded order, which is left as it is.
* When an order was marked paid by hand, its Orboni payment adds a line asking you to check it. It is no longer called a second payment to send back.
* An amount Orboni does not take is named at checkout, instead of "not available right now".
* A new lock for each order, kept in the database itself.
* Needs Tutor LMS 3.9.9 or later. On older Tutor LMS the plugin stopped with an error when a student came back from the payment page; there it now only shows a notice on the Plugins screen.

= 1.0.1 =
* The notice that a newer Tutor LMS is needed shows on the Plugins screen only.

= 1.0.0 =
* First release: Tutor LMS's own checkout and Webhook URL, prices in 37 currencies, read-backs without a webhook, paying an unpaid order again.
