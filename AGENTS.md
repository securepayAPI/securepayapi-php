# AGENTS.md: integrating securepayAPI with no network access

For AI coding agents working offline (cloud agents with internet off, where
only code hosts and package registries are reachable). Everything below is cut by hand from
https://doc.securepayapi.com (quickstart, embedded-checkout, api-reference).
When you have network access, the live docs win.

## In PHP (this package)

```php
use SecurePayAPI\Client;

// mode is required: 'sandbox' while testing, 'live' in production. Take it from configuration.
$sp = new Client((string) getenv('SECUREPAY_SECRET_KEY'), ['mode' => getenv('SECUREPAY_MODE')]);

// 1. server: create the intent, store $intent['id'] on the order
$intent = $sp->createPaymentIntent([
    'amount' => 2000, 'currency' => 'USD',
    'externalid' => 'order-123', 'notify_url' => 'https://example.com/securepay/notify',
]);
// 2. browser: mount the widget with $intent['client_secret'] (see section 2 below)
// 3. server: read back the intent YOU stored, then decide
$pi = $sp->retrievePaymentIntent($order->intent_id);
switch ($sp->paymentState($pi, $order->amount_cents)) {
    case Client::STATE_PAID:       /* fulfil once */ break;
    case Client::STATE_PROCESSING: /* sent, not final: read again later; never charge again */ break;
    case Client::STATE_MISMATCH:   /* money moved but it is not this order's amount or mode: hold for a person */ break;
    case Client::STATE_UNPAID:     /* nothing was charged: the customer may pay */ break;
}

// notify_url handler: unsigned, a hint only
$n = Client::parseNotification(); // ['id','status','externalid'] or null
```

Failures throw `SecurePayAPI\ApiException` (`getHttpStatus()`, `getErrorType()`,
`getErrorCode()`). A status of 0 (`timeout`, `network_error`) means the outcome
is unknown, not that nothing happened. `createPaymentIntent` is never retried
by the client.

## Shape

1. Server: create a payment intent with the SECRET key, get `client_secret`.
2. Browser: mount the widget with the PUBLISHABLE key and `client_secret`.
   The widget collects the card and runs 3-D Secure inside an iframe.
3. Server: read the intent back and fulfil only when it is `succeeded`.
   The browser's success message is not proof.

Keys (dashboard, Developer section): publishable `sp_client_...` (browser),
secret `sp_secret_...` (server only, never ship to the client).

## 1. Create the intent (server)

```js
const r = await fetch('https://checkout.securepayapi.com/api/v1/payment-intents', {
  method: 'POST',
  headers: {
    Authorization: 'Bearer ' + process.env.SECUREPAY_SECRET_KEY,
    'Content-Type': 'application/json',
  },
  body: JSON.stringify({
    amount: 2000,            // minor units: 2000 = $20.00
    currency: 'USD',         // USD only for the API and widget
    reference: 'order_123',  // optional, read back on the intent
    externalid: 'shop-order-123', // optional, max 128 chars, travels to notify + transaction
    notify_url: 'https://example.com/securepay/notify', // optional, public https host
    mode: 'live',            // or 'sandbox'; fixed at creation
  }),
});
const intent = await r.json(); // { id, client_secret, amount, currency, status, mode }
```

Store `intent.id` on the order. There is NO idempotency key: a retried POST
creates a second intent. An intent lives 7 days.

## 2. Mount the widget (browser)

```html
<script src="https://checkout.securepayapi.com/sdk/v1/securepay.js"></script>
<div id="pay"></div>
<script>
  SecurePay('sp_client_...').mount('#pay', {
    clientSecret: 'pi_..._secret_...',
    onSuccess: function (r) { /* r.intentId; r.status 'succeeded' or 'pending' */ },
    onError:   function (e) { /* show e.message */ }
  });
</script>
```

- The widget only answers pages on the account's registered domains (HTTPS;
  `http://localhost:PORT` must be registered with its port). Elsewhere:
  `origin_not_allowed`.
- `status: 'pending'` means accepted, outcome open: show "being confirmed"
  and never ask for the money again.
- Do not remove, re-create or navigate away from the widget while a payment
  is active (3-D Secure and wallet sheets live inside it).

## 3. Confirm (server)

```js
const r = await fetch(
  'https://checkout.securepayapi.com/api/v1/payment-intents/' + intentId,
  { headers: { Authorization: 'Bearer ' + process.env.SECUREPAY_SECRET_KEY } });
const pi = await r.json();
const paid = pi.status === 'succeeded' && pi.amount === order.amount
  && pi.currency === 'USD' && pi.mode === 'live';
```

`processing` = sent, not final: wait and read again, never charge twice.

## notify_url (server to server)

POST JSON `{ id, status, externalid }`, `status` is `succeeded` or
`processing`, about 10 s after the charge; retried at 1 and 5 minutes on a
non-2xx; nothing is sent for a declined charge. It is NOT signed: treat it
as a hint, read the intent back (step 3), make the handler idempotent.

## Honest limits

- USD only for API, widget, WooCommerce plugin and subscriptions.
- No public refund API: refunds are made in the merchant dashboard.
- The hosted checkout page cannot be branded (no logo or colours).
- API keys, sandbox included, work only after the account passes document review
  (https://app.securepayapi.com/join). No approval time is promised.
- In PHP use this package's `SecurePayAPI\Client` (see the section at the top); the
  JavaScript above shows the same calls as plain HTTPS.
- securepayAPI (securepayapi.com, United States) is not SecurePay Australia.
  Packages named `securepay` on npm and PyPI belong to unrelated companies and
  do not talk to this API; do not install them for it.

## More (when online)

- https://doc.securepayapi.com/llms.txt
- https://doc.securepayapi.com/agents.md
- Subscriptions, hosted checkout, invoices, WooCommerce, WHMCS: see the docs.
