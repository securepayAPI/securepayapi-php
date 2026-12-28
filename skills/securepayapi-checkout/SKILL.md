---
name: securepayapi-checkout
description: Integrate card payments with the securepayAPI checkout layer - Payment Intents, the JavaScript SDK and embedded widget, hosted checkout pages, recurring subscriptions and webhooks. Use when adding, reviewing or debugging a securepayAPI payment integration, or when a task mentions securepayapi, checkout.securepayapi.com, sp_secret_ or sp_client_ keys.
---

# securepayAPI checkout integration

This skill is the entry point. The contract itself is the **agent handbook**,
kept current with the running code. Fetch it before you write a call, and
follow it over anything you remember or infer:

| Fetch | When |
| --- | --- |
| https://doc.securepayapi.com/agents.md | always: the rules that decide money, credentials, the route map, the fulfilment decision, the checklist |
| https://doc.securepayapi.com/agents/intents-subscriptions.md | creating or reading Payment Intents; recurring subscriptions |
| https://doc.securepayapi.com/agents/widget-sdk.md | the JavaScript SDK, the embedded widget, 3-D Secure, wallets |
| https://doc.securepayapi.com/agents/webhooks-transactions.md | webhooks, the transaction lookup, disputes |
| https://doc.securepayapi.com/agents/hosted-products.md | hosted checkout pages, products, coupons, hosted invoices |
| https://doc.securepayapi.com/agents-full.md | all of the above in one file |

Do not invent a route, a field, a default, a status or a retry rule that is
absent from the handbook. When something you need is missing there, stop and
ask the person you work for.

## Scope

The checkout layer: the card is typed into an iframe served by securepayAPI,
so card data never reaches the merchant's systems. Its base URL is
`https://checkout.securepayapi.com`. A merchant that must send card data to the
processing API itself uses a different, private contract
(https://doc.securepayapi.com/private); do not mix the two.

## The flow

1. **Server**: `POST https://checkout.securepayapi.com/api/v1/payment-intents`
   with the secret key (`Authorization: Bearer sp_secret_...`) and the order's
   exact amount and currency. Store the returned intent `id` on the order, then
   hand the `client_secret` to that customer's page.
2. **Browser**: load `https://checkout.securepayapi.com/sdk/v1/securepay.js`,
   create it with the publishable key (`sp_client_...`) and mount the widget
   with the `client_secret`. The page must be on a domain registered for the
   account, port included: the account's website and its subdomains are;
   securepayAPI adds any other domain on request.
3. **Server**: before fulfilling, read the intent back with
   `GET https://checkout.securepayapi.com/api/v1/payment-intents/{id}` and
   fulfil only when `status` is `succeeded`, `amount` and `currency` equal the
   order, `mode` is the one your server is configured for (`live` in
   production), and the `id` is the one you stored.
4. **Server**: handle webhooks as described in the webhooks chapter, and keep a
   reconciliation job that reads the transaction.

No code is needed for a hosted checkout page: a product created in the
dashboard is paid at `https://checkout.securepayapi.com/<productId>`.

## Rules that decide money

The handbook states these in full. Never write code that breaks one:

- **The server decides the money.** Amount, currency and live/sandbox are fixed
  when the backend creates the intent. Never put them under the control of page
  code or a URL.
- **The browser's "success" is not evidence.** Fulfil only after the server
  reads the intent back (step 3).
- **`status: "pending"` means "do not ask for money again".** Show "being
  confirmed" and let the server poll the intent. Treating pending as a failure
  is how a shopper pays twice.
- **An intent that reads `processing` means the charge was sent.** Never treat
  it as unpaid, never as paid; read again.
- **A `succeeded` intent that does not match the order is not "unpaid".** Keep
  it a separate result: do not fulfil, and alert a person.
- **One intent per order attempt.** Confirm the id you created, never one the
  browser hands you. Claim and freeze the order (items, total, currency) in one
  transaction before you create its intent.
- **Do not rely on the browser coming back.** Confirm from `notify_url` and from
  a scheduled job that reads the intents of unpaid orders too.
- **A subscription is `pending_activation` after payment, never `active`.**
  Grant access only after the agreement reads `active`.
- **Keys.** `sp_secret_...` lives only on the server. `sp_client_...` is
  publishable. Never log a `client_secret`, a key or card data.
- **Never remove or re-create the widget while a payment is active**, and do
  not swap the `clientSecret` or navigate: a wallet sheet or a 3-D Secure
  challenge is open inside the iframe.
- **Webhooks describe the transaction, not the intent.** Verify the signature
  on the raw body with the webhook signing secret (not the API secret), expect
  repeated and out-of-order deliveries, and keep handling events after `PAID`.
- **Who paid is on the transaction.** The webhook payload has no payer e-mail
  or name. Read `GET https://app.securepayapi.com/api/v1/transactions/{id}`
  with the webhook's `id`: `customeremail` and `cardholder` are there (both
  optional on wallet payments).
- **`POST /payment-intents` has no idempotency key.** Every call creates a new
  intent; on a timeout, check your own store before creating another.

The handbook also lists the exact decision for every intent status. Read
section 1 and section 4 of
https://doc.securepayapi.com/agents.md before you write the confirmation step.

## Testing

Build and test in sandbox mode first; the test cards and the scenarios to pass
are in https://doc.securepayapi.com/testing.md and
https://doc.securepayapi.com/sandbox.md. A sandbox payment moves no money, and
a sandbox test is never promoted to live by a page flag.

## Before going live

Walk the pre-launch checklist in section 6 of
https://doc.securepayapi.com/agents.md and report each item to the person you
work for as done, not done or not applicable.

## For people

The same facts as pages: https://doc.securepayapi.com/ (any page as markdown:
append `.md`). An index for language models:
https://doc.securepayapi.com/llms.txt. Keys are managed in the dashboard:
https://app.securepayapi.com/developer.
