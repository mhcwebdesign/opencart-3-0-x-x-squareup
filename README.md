# OpenCart 3.0.x.x payment extension for Square

The Square payment extension for OpenCart 3.0.x.x supports the Square Quick Pay (user is redirected to the Square payment gateway during the final checkout step) as well as an iframe-based checkout step (user stays on the OpenCart checkout page).

This extension has been tested for OpenCart 3.0.4.1 and should also work for OpenCart 3.0.5.x releases.

**Digital Wallets & Alternative Payment Methods**

This extension also supports Google Pay, Apple Pay, Clearpay / Afterpay, and Cash App Pay in both the embedded iframe checkout and Square Quick Pay redirect modes.

**Requirements**

* HTTPS: Your OpenCart storefront must be served over HTTPS (https://).
* Content Security Policy (CSP): If upgrading from an earlier version of this extension, open Extensions > Payments > Square in your OpenCart Admin, click Reset next to the Content Security Policy field, and click Save so the required wallet and Buy Now, Pay Later domains are permitted.
* Theme Cache: After installing or updating, refresh your OpenCart theme cache (Dashboard > Developer Settings (gear icon) > Refresh Theme).

**Setup Instructions**


**Google Pay**

1. In your OpenCart Admin, navigate to Extensions > Payments > Square.
2. Set Enable Google Pay to Enabled and click Save.
3. No additional configuration is required in the Square Developer Console.

**Apple Pay**

1. In your OpenCart Admin, navigate to Extensions > Payments > Square.
2. Set Enable Apple Pay to Enabled and click Save.
	* Automatic Verification (Production): On save, the extension automatically downloads Apple's domain association file to `/.well-known/apple-developer-merchantid-domain-association` in your store root and registers all configured OpenCart store domains with Square's Apple Pay API.
	* Sandbox / Manual Verification: If testing in Sandbox mode or behind a firewall, register your domain manually under Apple Pay > Web in your Square Developer Console and ensure `/.well-known/apple-developer-merchantid-domain-association` is publicly reachable over HTTPS.
3. Apple Pay will automatically appear during checkout for customers using Safari on iOS or macOS with an active card in Apple Wallet.

**Clearpay / Afterpay (Buy Now, Pay Later)**

1. In your OpenCart Admin, navigate to Extensions > Payments > Square.
2. Set Enable Clearpay / Afterpay to Enabled and click Save.
3. Eligibility Rules:
	* Supported for merchants and buyers in the UK (GBP, displayed as Clearpay) and US (USD), Canada (CAD), Australia (AUD), and New Zealand (NZD) (displayed as Afterpay).
	* Automatically hides on checkout if the currency is unsupported or the order total falls outside Square's allowed minimum/maximum instalment limits.

**Cash App Pay**

1. In your OpenCart Admin, navigate to Extensions > Payments > Square.
2. Set Enable Cash App Pay to Enabled and click Save.
3. Eligibility Rules:
	* Available for US merchants and US buyers only.
	* Automatically displays only when the checkout currency is set to USD (supports mobile app handoff and desktop QR code scanning).
