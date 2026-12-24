# securepayapi-php

Server-side PHP client for [securepayAPI](https://securepayapi.com): card
payments for companies registered in the United States. PHP 7.4+, the curl and
json extensions, no other dependencies.

securepayAPI (securepayapi.com, United States) is **not** SecurePay Australia.

```
composer require securepayapi/securepayapi-php
```

## For AI coding agents

This package carries its own instructions, readable with no network access:

- `vendor/securepayapi/securepayapi-php/AGENTS.md`: the whole integration in one file.
- `vendor/securepayapi/securepayapi-php/skills/securepayapi-checkout/SKILL.md`: the agent skill.
- Laravel Boost picks up `resources/boost/guidelines/core.blade.php` and the
  skill under `resources/boost/skills/` when the application runs `boost:install`.

Read `AGENTS.md` before writing a call. Field names are the API's own
(`notify_url`, `externalid`, `client_secret`); nothing is renamed.

## Use

```php
use SecurePayAPI\Client;
use SecurePayAPI\ApiException;

// The secret key stays on the server. 'mode' is required: 'sandbox' while
// testing, 'live' in production. Both use the same keys, so it is never
// guessed: an unset value throws instead of creating live payments.
$sp = new Client((string) getenv('SECUREPAY_SECRET_KEY'), [
    'mode' => getenv('SECUREPAY_MODE'), // 'sandbox' or 'live'
]);

// 1. Create the intent on the server; the amount is decided here, in cents.
$intent = $sp->createPaymentIntent([
    'amount' => 2000,
    'currency' => 'USD',
    'reference' => 'order_123',
    'externalid' => 'order_123',
    'notify_url' => 'https://example.com/securepay/notify', // optional
]);
// Store $intent['id'] on your order. Hand $intent['client_secret'] to the page.

// 2. The page mounts the widget (browser, publishable key):
//    <script src="https://checkout.securepayapi.com/sdk/v1/securepay.js"></script>
//    SecurePay('sp_client_...').mount('#pay', { clientSecret, onSuccess, onError });

// 3. Before fulfilling, read back the intent YOUR server stored for the order.
$pi = $sp->retrievePaymentIntent($order->intent_id);
switch ($sp->paymentState($pi, $order->amount_cents)) {
    case Client::STATE_PAID:       // succeeded, and amount, currency and mode match: fulfil once
        break;
    case Client::STATE_PROCESSING: // sent, not final: wait and read again; never charge again
        break;
    case Client::STATE_MISMATCH:   // MONEY MOVED, but not this order's amount, currency or mode:
        break;                     // hold the order for a person; do not ask the customer to pay again
    case Client::STATE_UNPAID:     // nothing was charged: the customer may pay
        break;
}
```

`$sp->isPaid($pi, $amount)` is the same check as a boolean. Its `false` does
**not** mean "unpaid": it also covers `processing` and `mismatch`, where the
customer must not be asked to pay again.

A status this version does not know also reads `processing`: waiting is safe,
charging again is not. Once an order has read `processing`, a later `unpaid`
does not settle it (a newer attempt can be declined while the first is still
unresolved): keep that order held and check it in the dashboard.

If the read itself throws (a timeout, a 5xx), the payment's state is unknown:
do not treat the order as unpaid; read again later. Only `intent_not_found`
means there is nothing to wait for.

### notify_url

```php
try {
    $n = Client::parseNotification(); // reads php://input; ['id','status','externalid'] or null
    if ($n !== null && $n['externalid'] !== null) {
        $order = find_order($n['externalid']);          // your own lookup
        if ($order) {
            $pi = $sp->retrievePaymentIntent($order->intent_id);
            if ($sp->isPaid($pi, $order->amount_cents)) { mark_paid_once($order); }
        }
    }
    http_response_code(200);
} catch (\Throwable $e) {
    http_response_code(500); // not 2xx: the message is sent again at 1 and 5 minutes
}
```

The message is **not signed**: treat it as a hint and always read the intent
back. It arrives about 10 seconds after the charge and is repeated at 1 and 5
minutes when your server does not answer 2xx. Answer directly, within 15
seconds: a redirect is not followed and counts as a failure.

### Errors

Every failure throws `SecurePayAPI\ApiException`: `getHttpStatus()` (`0` when
no answer was received), `getErrorType()`, `getErrorCode()` (for example
`invalid_api_key`, `currency_unsupported`, `intent_not_found`, `timeout`,
`network_error`) and `getMessage()`. With status 0 the outcome of the request
is unknown: it may have been carried out.

`createPaymentIntent` is never retried by this client: the API has no
idempotency key, and a second call creates a second intent. After a `timeout`
or `network_error`, look at your own order before creating another.

The key is never part of an exception message, and dumping the client object
does not print it.

## What it covers, and what it does not

- Covered: create an intent, read it back, set your reference on it, the
  fulfilment check, the notify message.
- Not in this client yet: subscriptions, hosted checkout pages and invoices.
  They are plain HTTPS calls; see https://doc.securepayapi.com.
- USD only.
- Refunds, full or partial, are made from the server with the secret key: `POST /api/v1/payment-intents/{id}/refund` (https://doc.securepayapi.com/refunds). This client has no refund method yet: call the endpoint directly.
- API keys, sandbox included, work only after the account passes review:
  https://app.securepayapi.com/join

## Moving from another processor

A business whose account was closed by Stripe, Shopify Payments or PayPal may
apply. It must be registered in the United States, a person reviews every
application, and approval is not guaranteed.

- What a closure notice means and what happens to held funds:
  https://doc.securepayapi.com/payment-account-closed
- What changes in the code: https://doc.securepayapi.com/switch-processor

## Tests

`php tests/run.php` (the last checks call the live API with a made-up key; set
`SECUREPAY_OFFLINE=1` to skip them).

## Links

- Docs: https://doc.securepayapi.com (for language models: `/llms.txt`, `/agents.md`)
- Examples, the Node package and plugin manifests: https://github.com/securepayAPI/securepayAPI
- Support: support@securepayapi.com

MIT, Lumiria LLC.
