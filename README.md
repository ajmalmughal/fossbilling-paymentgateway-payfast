# PayFast (Pakistan) payment gateway for FOSSBilling

Repository: https://github.com/ajmalmughal/fossbilling-paymentgateway-payfast

Version 1.0.5 · License Apache-2.0 · Tested against the FOSSBilling 0.8.x gateway adapter API

Accepts cards, bank accounts and wallets through PayFast (Premier PayFast / APPS) **hosted checkout**.
The customer never enters card data on your site, and the secured key never leaves your server.

## What it does

| Step | What happens |
|------|--------------|
| 1 | Customer clicks **Pay** on an invoice. The adapter asks PayFast for an access token (`GetAccessToken`, POST body, HTTPS). |
| 2 | The customer is auto-posted to PayFast's hosted page (`PostTransaction`). |
| 3 | PayFast calls FOSSBilling's `ipn.php` server-to-server (IPN) **and** redirects the browser back. Both are verified the same way. |
| 4 | The invoice is credited and marked paid, exactly once per PayFast transaction. |

### Safety features
- **Callback authentication:** `validation_hash = SHA-256(basket_id|secured_key|merchant_id|err_code)`, compared in constant time. Bad hash → HTTP 401 (PayFast stops retrying).
- **Invoice binding:** the basket ID is `FB<invoice id>-<random>`. Because the hash covers the basket ID, the invoice a payment belongs to is authenticated too.
- **Amount and currency check** (the hash does not cover them). Strict mode (default) rejects underpayments and wrong currencies and leaves them in the Transactions list as errors for review.
- **No double credit:** database lock per PayFast transaction, duplicate-row clean-up, and a balance-ledger check. The IPN and the browser return can arrive together safely.
- **Late/duplicate payments:** if the invoice was already paid, the money is kept on the client's balance, never lost.
- **Failures and pending (`001`)** are recorded with PayFast's message but never credited; a later success for the same invoice still works.
- Temporary problems (lock timeout) return HTTP 503 so PayFast retries; permanent problems return 400/401.
- The secured key is stored as a secret field, sent only in the token POST body, and scrubbed from logs and error messages.
- Amounts are always formatted with two decimals (FOSSBilling's currency formatter would round PKR to whole rupees).

## Install

1. Copy the file to your FOSSBilling folder, keeping the path:
   `library/Payment/Adapter/PayFast.php`
2. Copy the PayFast logo `library/Payment/Adapter/payfast.png` next to it. Without it FOSSBilling shows a generic card icon. The logo is PayFast's trademark and is included with PayFast's permission.
3. Admin panel → **System → Payment gateways** → find **PayFast** under "Available" → **Install**/enable.
4. Open the gateway and fill in:
   - **Merchant name** (shown on PayFast's page)
   - **Test (UAT) Merchant ID / Secured Key** for testing, **Live Merchant ID / Secured Key** for production
   - Store ID only if PayFast gave you one
   - Under accepted currencies, select only the currencies your PayFast merchant account supports (usually PKR)
5. Switch **Test mode** on while testing (uses `ipguat.apps.net.pk`), off for production (`ipg1.apps.net.pk`).
6. Make sure **Allow on invoices/orders** is enabled so customers see it.

## Test plan (UAT)

PayFast test card: `5123 4500 0000 0008`, expiry `01/39`, CVV `100`.

1. Create an unpaid invoice in PKR and pay it with PayFast. Expect: redirect to PayFast, success page, invoice **Paid**, one transaction row **processed**, client balance entry "PayFast transaction …".
2. Open the invoice again → no second payment possible, no extra credit.
3. Pay an invoice with a wrong card / cancel. Expect: invoice stays **Unpaid**, a transaction row with a note from PayFast.
4. Re-send the same IPN (PayFast's retry) → still only one credit.
5. Forge a callback with a wrong `validation_hash` → HTTP 401, nothing credited.
6. Overdue renewal: let cron suspend an order, pay its invoice → order reactivates.

## Findings from UAT (11 Dec 2026)
- USD invoices are accepted. PayFast converts to PKR itself and reports `amount` in PKR; `merchant_amount` carries the original invoice-currency amount, which the adapter checks in Strict mode.
- PayFast also sends the headers `X-PAYFAST-DATA-INTEGRITY-HASH`, `X-APPS-PAYFAST-MERCHANT` and `X-APPS-PAYFAST-TRANSACTIONID`. They are not documented in the guides and are not used by the adapter.
- The UAT card page returned "Upstream service timed out" / "Error in processing Inquiry request" for some attempts (US$11 and larger) while US$10 succeeded; ask PayFast whether UAT has a per-transaction limit.
- FOSSBilling: if customers must stay logged in when returning from PayFast, `config.php` needs `'security' => ['mode' => 'regular']` (the default `strict` uses SameSite=Strict cookies, which browsers do not send on a redirect from another site). Keep the default if you prefer; payments are still recorded through the server notification.
- FOSSBilling rate limits the invoice pages (10 views per hour per IP by default). Repeated test clicks can trigger "Rate limit exceeded"; reset it under Security → Rate Limits.

## PayFast's answers (December 2026)
- `validation_hash` = SHA-256 of `BASKET_ID|SECURED_KEY|MERCHANT_ID|ERR_CODE`, as implemented. The `X-PAYFAST-DATA-INTEGRITY-HASH` header is not documented and is intentionally not used.
- `TXNAMT`, `BASKET_ID` and `CURRENCY_CODE` are bound to the access token and must not change. PayFast recommends checking basket ID, amount, currency and status against the stored order before marking it paid. The adapter does this (Strict amount check, currency check, invoice looked up from the basket ID).
- Field meanings: `merchant_amount` = amount originally submitted by the merchant, `transaction_amount` = amount processed, `amount` = amount returned in the response, `discounted_amount` = merchant discount. For converted payments PayFast defines no universal rule, so the adapter checks `merchant_amount` against the invoice total and keeps PayFast's reported figure in the transaction note.
- Only `000` / `00` is success; every other code is unsuccessful. The browser return can carry fewer fields than the server notification (the cancel redirect has no hash), which the adapter records as an unverified note without changing any money.
- Saved-card / recurring payments need commercial approval from PayFast's Business Team. PayFast has approved this only for large merchants. PayFast also told us that recurring billing does not create a new token and cannot do 3DS (2FA) authentication on the card, so 3DS is disabled when recurring is enabled. Refunds are done in the PayFast Merchant Portal; there is no refund API.

## Server checklist
- `ipn.php` must be reachable from the internet over HTTPS and must **not** be rate-limited or blocked (PayFast stops retrying after a 404/429).
- Your server's clock should be correct (ORDER_DATE is sent).
- Outbound HTTPS to `ipg1.apps.net.pk` must be allowed.
- Errors appear in the FOSSBilling log (System → Activity) and under Transactions.

## Questions to confirm with PayFast during UAT
These are not stated in the integration guides, so the adapter is written to work either way:
1. ~~Are non-PKR currencies accepted?~~ **Answered in UAT:** yes. PayFast converts a USD invoice to PKR at its own rate and reports the payment in PKR. The adapter credits the invoice in its own currency and notes the PKR figure (setting "When PayFast converts the currency"). Still to confirm with PayFast: the exchange rate source, and that the form's `TXNAMT` cannot be changed to differ from the token's amount.
2. Is a basket ID refused if it was used by an earlier failed attempt? (The adapter generates a fresh ID per attempt, so this should not matter.)
3. Is a query string on `CHECKOUT_URL` / `SUCCESS_URL` / `FAILURE_URL` preserved? (FOSSBilling's callback URLs rely on it; the PayFast WHMCS module does the same.)
4. Exact meaning of `amount`, `transaction_amount`, `merchant_amount` and `discounted_amount` in the IPN. The adapter uses `amount`, then falls back to the other two. If PayFast reports a net/discounted figure there, use **Relaxed** amount verification.

## Not in v1.0
Recurring/tokenised card charging. This is subject to PayFast's approval, which they grant to large merchants only, and it removes 3DS from those payments, so it is deliberately not implemented. FOSSBilling renewals create invoices that the customer pays with full 3DS, or from wallet credit.

Refunds through PayFast's API are also not included, because PayFast has no refund API. Refund in the PayFast Merchant Portal, then record it in FOSSBilling.

## Running the offline tests
`php tests/run_tests.php` (PHP 8.1+, no FOSSBilling install needed; the FOSSBilling services are replaced by simple stand-ins).
