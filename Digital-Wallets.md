**Digital Wallets**

This extension supports Google Pay and Apple Pay in both the embedded iframe checkout and Square Quick Pay redirect modes.

**Requirements**

  * HTTPS: Your OpenCart storefront must be served over HTTPS (https://).
  * Content Security Policy (CSP): If upgrading from an earlier version of this extension, open Extensions > Payments > Square in your OpenCart Admin, click Reset next to the Content Security Policy field, and click Save so the required Google Pay and Apple Pay domains are permitted.
  * Theme Cache: After installing or updating, refresh your OpenCart theme cache (Dashboard > Developer Settings (gear icon) > Refresh Theme).


**Setup Instructions**


Google Pay

 1. In your OpenCart Admin, navigate to Extensions > Payments > Square.
 2. Set Enable Google Pay to Enabled and click Save.
 3. No additional configuration is required in the Square Developer Console.

  

Apple Pay

 1. In your OpenCart Admin, navigate to Extensions > Payments > Square.
 2. Set Enable Apple Pay to Enabled and click Save.
 3. Automatic Verification (Production): On save, the extension automatically downloads Apple's domain association file to `/.well-known/apple-developer-merchantid-domain-association` in your store root and registers all configured OpenCart store domains with Square's Apple Pay API.
 4. Sandbox / Manual Verification: If testing in Sandbox mode or behind a firewall, register your domain manually under Apple Pay > Web in your Square Developer Console and ensure `/.well-known/apple-developer-merchantid-domain-association` is publicly reachable over HTTPS.
 5. Apple Pay will automatically appear during checkout for customers using Safari on iOS or macOS with an active card in Apple Wallet.
