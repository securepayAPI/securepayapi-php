## securepayAPI (securepayapi/securepayapi-php)

Card payments through securepayAPI (securepayapi.com, United States; not SecurePay Australia).
The full guide is `vendor/securepayapi/securepayapi-php/AGENTS.md`; read it before writing a call.

- The server creates the payment with the SECRET key (`sp_secret_...`, never sent to the browser). The amount is in cents and is decided on the server. Store the returned intent id on the order.
- The page loads `https://checkout.securepayapi.com/sdk/v1/securepay.js` and mounts the widget with the PUBLISHABLE key (`sp_client_...`) and the intent's `client_secret`. The page's domain must be registered on the account, port included.
- Fulfil only on the server, after reading back the intent id stored on the order, never an id from the browser. The browser's "success" is not proof.
- `processing` means the charge was sent and is not final: wait and read again, never charge twice.
- `createPaymentIntent` has no idempotency key: a repeated call creates a second intent.
- The `notify_url` message is not signed: it is a hint only; always read the intent back before marking an order paid.
- USD only.
- Refunds, full or partial, are made from the server with the secret key: `POST /api/v1/payment-intents/{id}/refund` (https://doc.securepayapi.com/refunds). This client has no refund method yet: call the endpoint directly.
- Never log a key, a `client_secret` or card data.

@verbatim
<code-snippet name="Create a payment intent on the server" lang="php">
// 'mode' is required ('sandbox' or 'live') and comes from configuration, never hard-coded.
$sp = new \SecurePayAPI\Client((string) config('services.securepay.secret'), ['mode' => config('services.securepay.mode')]);
$intent = $sp->createPaymentIntent([
    'amount' => 2000,
    'currency' => 'USD',
    'externalid' => (string) $order->id,
]);
$order->update(['intent_id' => $intent['id']]);
// hand $intent['client_secret'] to the page that mounts the widget
</code-snippet>

<code-snippet name="Confirm the payment on the server before fulfilling" lang="php">
$pi = $sp->retrievePaymentIntent($order->intent_id);
switch ($sp->paymentState($pi, $order->amount_cents)) {
    case \SecurePayAPI\Client::STATE_PAID:       /* fulfil once */ break;
    case \SecurePayAPI\Client::STATE_PROCESSING: /* not final: read again later; never charge again */ break;
    case \SecurePayAPI\Client::STATE_MISMATCH:   /* money moved, not this order's amount or mode: hold for a person */ break;
    case \SecurePayAPI\Client::STATE_UNPAID:     /* nothing was charged: the customer may pay */ break;
}
</code-snippet>

<code-snippet name="Handle the unsigned notify_url message" lang="php">
$n = \SecurePayAPI\Client::parseNotification($request->all());
if ($n !== null && $n['externalid'] !== null) {
    // find your order by $n['externalid'], then confirm as above
}
return response()->noContent(200);
</code-snippet>
@endverbatim
