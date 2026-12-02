**OpenCart 3.0.x.x payment extension for Square**

The Square payment extension for OpenCart 3.0.x.x supports the Square Quick Pay (user is redirected to the Square payment gateway during the final checkout step) as well as an iframe-based checkout step (user stays on the OpenCart checkout page).

This extension has been tested for OpenCart 3.0.4.1 and should also work for OpenCart 3.0.5.x releases.

## Direct checkout payment recovery

Direct card checkout records an attempt in InnoDB before requesting a charge. A lost response leaves the checkout waiting for verification. Refreshing checkout, resubmitting a card, or receiving a new OpenCart order number for the same recognised checkout does not start a second charge. A confirmed decline allows the buyer to reload checkout and try again.

### Upgrade

1. Back up the extension and database. Pause direct Square checkout while replacing the extension files so older PHP workers cannot bypass the guard.
2. In OpenCart admin, open **Extensions → Payments → Square** and save the Square settings. This creates the prefixed `squareup_checkout` and `squareup_payment_attempt` tables. Fresh installation creates them automatically. The existing `squareup_payment` table must also use InnoDB.
3. Review the effective template and OpenCart modifications on staging. Theme overrides of `squareup_iframe.twig` must send the server-generated `squareup_form` field in the existing `processPayment` POST and handle `processing`, `error`, `retry`, and `redirect` responses. After a lost response, use the POST-only `paymentStatus` route before accepting further card details.
4. Resume checkout after testing with Square Sandbox. The bundled phone-number library requires PHP 8.1 or later.

Existing payment and refund history remains in `squareup_payment`. Any older `squareup_transaction` table is outside this migration. Keep the attempt tables and payment history for recovery. OpenCart's existing Square uninstall action deletes the payment history table, so use an in-place upgrade. If rolling back to a release without the guard, leave direct Square checkout disabled until outstanding attempts have been reconciled.

### Operator procedure

1. Open **Square payment recovery** in the Square settings and select the store. Use the recorded environment, location, time and Square reference from the attempt to find the original transaction. If the Dashboard does not display the reference, list payments for the location and time using the [Square Payments API](https://developer.squareup.com/reference/square/payments-api/list-payments) and compare each candidate's `reference_id`. A missing search result or a cancellation request that found no payment leaves the checkout blocked.
2. Enter the candidate Square payment ID and choose **Verify with Square**. The extension verifies it against the original merchant, location, reference, amount, currency and any known Square order ID. This action can record a payment outcome but cannot create a charge.
3. Ask the buyer to use **Check payment status**, or run the command below from the installed OpenCart tree with the store's hostname, port and recorded attempt ID. Use the same PHP runtime and store configuration as checkout.

   ```sh
   php system/library/squareup/recover.php shop.example.com 443 123
   ```

   For a subdirectory or multistore installation, add the OpenCart store ID as the fourth argument.

4. If an order-history or recurring-profile stage was interrupted, check the order history, stock, mail and recurring profiles as applicable. Acknowledge a stage in admin only after reconciling its effects and checking that the original worker is no longer running. Acknowledgment records the operator and time without repeating the stage. A recurring setup that never started can resume with the original cart and a Square-eligible payment source. If the card setup window has passed, recover the card and profiles separately with the buyer's consent.

An interrupted checkout can be correlated through its browser or an authenticated cart that OpenCart carried across sessions. A guest who loses both the browser identity and original order reference should contact the store. This guard covers direct charges, including the first charge on a recurring order. Hosted links, later recurring charges and refund retries have independent lifecycles.

### Local regression test

Run `php tests/payment_attempts.php` with the PHP `mysqli` extension against a disposable **local** MySQL or MariaDB server. Set `SQUAREUP_TEST_DB_PORT`, `SQUAREUP_TEST_DB_USER` and, if needed, `SQUAREUP_TEST_DB_PASSWORD`. The test creates and drops a uniquely named database and never contacts Square.
