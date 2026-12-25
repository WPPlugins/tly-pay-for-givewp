=== TLY Pay for GiveWP ===
Contributors: tlypay
Tags: crypto, stablecoin, usdt, bitcoin, donations
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 1.0.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept one-time crypto donations in GiveWP: stablecoins like USDT and USDC, plus Bitcoin, on 9 networks, paid straight to your own wallet.

== Description ==

TLY Pay for GiveWP lets donors give one-time donations in stablecoins such as USDT and USDC, or in coins such as Bitcoin and ETH, on visual form builder forms and option-based donation forms. Each donation goes straight to your own wallet; TLY Pay is non-custodial and does not hold your funds. Once the full amount is confirmed, GiveWP completes the donation and sends its usual receipt.

Donors can pay in a payment window on your website or a hosted TLY Pay page.

= Accepted coins and networks =

* Ethereum (ERC-20): ETH, USDT, USDC, DAI
* TRON (TRC-20): TRX, USDT
* BSC (BEP-20): BNB, USDT, USDC, DAI
* Polygon: POL, USDT, USDC, DAI
* Base: ETH, USDC, DAI
* Arbitrum One: ETH, USDT0, USDC, DAI
* Optimism: ETH, USDT, USDC, DAI
* Bitcoin: BTC
* Litecoin: LTC

Checkout shows the coins and networks your TLY Pay wallet accepts.

= Features =

* Connect by signing in to TLY Pay. No keys to copy and paste.
* Works with visual form builder forms and option-based donation forms.
* Choose a payment label for each form type in GiveWP's Payment Gateways settings. Both start with “Crypto payment”. Show the coin icons your store accepts at checkout.
* Offer crypto for one-time donations. Donors choosing a recurring gift can use another payment method.
* Find the Payment ID on donation details and select Reconcile to check the latest status.

A partial payment keeps the donation pending. An overpayment completes the donation and adds a note for
your review. If a payment expires unpaid, the donation becomes abandoned.

A TLY Pay account is required.

Learn more on the TLY Pay website:
[Crypto payments for GiveWP](https://tlypay.com/integrations/givewp/).

== External services ==

This plugin requires the TLY Pay service (https://tlypay.com/) and connects to the domains below.

Terms of service: https://tlypay.com/terms/
Privacy policy: https://tlypay.com/privacy/

**Merchant API (https://api.tlypay.com/)**

Your WordPress server calls this API using the key received when you connect your store. It reads
your store profile, registers this site's notification URL, and creates a payment at checkout. It
also checks or cancels that payment when a notification arrives, during scheduled checks, when an
administrator selects Reconcile, or when an unpaid donation is cancelled, marked failed, moved to the trash, or deleted.

Data sent: donation number, amount, currency, this site's installation reference, and the donation's
receipt page URL. On visual forms, anyone with this link can view the receipt. For the payment window, your site's URL is also sent. No donor name, email,
or address is sent.

**Connection check**

After your store connects, TLY Pay sends a signed check to this site's notification URL, and the
plugin responds.

Data sent in the signed response: the plugin version, the GiveWP version, and
whether TLY Pay is enabled in your store.

**TLY Pay app (https://app.tlypay.com/)**

An administrator opens the app to sign in and approve the connection. It receives the store
currency, this site's return and notification URLs, and a temporary authorization request.
Donors do not use the app.

**Checkout (https://pay.tlypay.com/)**

The donor's browser loads the payment window from pay.tlypay.com, or opens the hosted payment
page. The Payment ID is passed to TLY Pay. Anything the donor enters there goes directly to
TLY Pay.

== Privacy ==

Payment references and the installation reference stay in the WordPress database after
deactivation or deletion. Deleting the plugin removes its connection, settings, and notification
records. During payment, the donor's browser contacts pay.tlypay.com, so TLY Pay receives that
visit's IP address and browser details.

== Installation ==

Requirements: PHP 8.3 or later, a single-site WordPress 6.9 or later installation using HTTPS, a permalink structure other than Plain, and GiveWP 4.16.8 or a later 4.x release.

1. Install the plugin from the WordPress plugin directory, or upload the ZIP file under Plugins > Add New Plugin.
2. Activate the plugin.
3. Open Donations > Settings > Payment Gateways > TLY Pay, click Connect account, sign in to TLY Pay, and approve your store.
4. On the same page, choose your checkout mode (payment window or hosted page), review the checkout preview, and save.
5. Open Donations > Settings > Payment Gateways, enable TLY Pay for the form types you use, and save.

== Frequently Asked Questions ==

= Can donors give USDT on TRON (TRC-20)? =

Yes, if your TLY Pay wallet accepts it: checkout shows the coins and networks your TLY Pay wallet accepts. On TRON, donors can pay USDT or TRX from a wallet such as TronLink. USDT is also on Ethereum, BSC, Polygon and Optimism; Arbitrum One uses USDT0, and Base has no USDT.

= Can donors set up recurring crypto donations? =

No. TLY Pay offers crypto for one-time donations. Donors choosing a recurring gift can use another payment method.

= Which coins and networks can donors pay with? =

Stablecoins (USDT, USDC, and DAI) and coins (BTC, LTC, ETH, BNB, TRX, and POL) on Ethereum, TRON, BSC, Polygon, Base, Arbitrum One, Optimism, Bitcoin, and Litecoin. See the Description for which coins are available on each network.

= Does TLY Pay hold my funds? =

No. TLY Pay is non-custodial. Donors pay directly to your own wallet.

= Which wallets can donors use? =

On Ethereum, TRON, BSC, Polygon, Base, Arbitrum One, and Optimism, donors pay from a wallet such as MetaMask, TronLink, or a WalletConnect wallet. Bitcoin and Litecoin payments are sent to the address or QR code shown at checkout.

= When do donors get a receipt? =

GiveWP sends its usual donation receipt once the full payment is confirmed. Returning to the receipt page or receiving a second payment update does not send another receipt. A partial payment stays pending until the balance is paid.

= What happens if a donor closes the payment window? =

They can reopen the same payment or continue on the hosted page. After paying, they return to their donation receipt.

= Which currency can I use? =

Your GiveWP currency must match the currency in your TLY Pay account. Until they match, TLY Pay stays hidden at checkout.

= How do refunds work? =

The plugin does not process refunds. Issue the refund from your TLY Pay account or directly to the donor, then record the refund on the GiveWP donation if needed.

= Can I test payments? =

Yes. Choose Use test site before connecting a test store. Disconnect before switching between sites (disconnecting hides TLY Pay at checkout). Updating the plugin keeps your connection and checkout settings.

= Where do updates come from? =

The WordPress plugin directory. The plugin does not check TLY Pay for new versions.

== Screenshots ==

1. Donors pay in the TLY Pay window on your donation form. Illustrative example.
2. Crypto payment with the coins your TLY Pay wallet accepts, on a visual builder form. Illustrative example.
3. Connect by signing in to TLY Pay, then choose where donors pay. Illustrative example.
4. Choose the coin icons donors see and preview the payment option. Illustrative example.

== Changelog ==

= 1.0.3 =
* Background tasks are scheduled after WordPress has finished loading, so activation shows no notices with debugging enabled.

= 1.0.2 =
* The payment window opens faster and shows a message while it loads.

= 1.0.1 =
* Requirement notices are shown only to administrators who can manage plugins.
* Updated a bundled math library.

= 1.0.0 =
* Initial release with account connection, hosted and embedded checkout, and automatic donation updates.
