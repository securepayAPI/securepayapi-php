<?php

declare(strict_types=1);

namespace SecurePayAPI;

/**
 * A thin server-side client for the securepayAPI checkout API.
 *
 * Field names are the API's own (notify_url, externalid, client_secret):
 * nothing is renamed, so https://doc.securepayapi.com and AGENTS.md in this
 * package apply as written. PHP 7.4+, curl and json extensions.
 */
final class Client
{
    public const VERSION = '0.2.0';
    public const BASE_URL = 'https://checkout.securepayapi.com';

    /** Succeeded, and amount, currency and mode match the order: fulfil once. */
    public const STATE_PAID = 'paid';
    /**
     * The charge was sent and is not final (or the status is one this version does not know):
     * wait and read again; never charge again. Once an order has read 'processing', a later
     * 'unpaid' does not settle it (a newer attempt can be declined while the first is unresolved).
     */
    public const STATE_PROCESSING = 'processing';
    /**
     * Succeeded, but the amount, currency or mode is not the order's. MONEY MOVED:
     * do not fulfil automatically and do not ask the customer to pay again; hold the order for a person.
     */
    public const STATE_MISMATCH = 'mismatch';
    /** Nothing was charged (requires_payment, failed): the customer may pay. */
    public const STATE_UNPAID = 'unpaid';

    /**
     * The keys of the live clients, by object id. Kept out of the object's own
     * properties on purpose: print_r(), var_dump(), var_export(), an (array)
     * cast, json_encode() and serialize() print properties, and a client that
     * ends up in a log must not carry the key with it. An unserialised copy
     * has no key and refuses to make a call.
     *
     * @var array<int,string>
     */
    private static $keys = [];
    /** @var string 'live' or 'sandbox' */
    private $mode;
    /** @var string */
    private $baseUrl;
    /** @var int seconds */
    private $timeout;
    /** @var callable|null fn(string $method, string $url, array $headers, ?string $body): array{0:int,1:string} */
    private $transport;

    /**
     * @param string $secretKey sp_secret_... (server only)
     * @param array{mode:string,base_url?:string,timeout?:int,transport?:callable} $options
     *   'mode' is required ('live' or 'sandbox'): both use the same keys, so
     *   nothing else would stop a test from creating live payments.
     */
    public function __construct(string $secretKey, array $options = [])
    {
        // A key read from a file or an .env line often carries a line break or
        // a byte-order mark. Trim the ends; anything else that is not a plain
        // printable character is refused, without echoing the value: left in,
        // a line break would add a header of the caller's choosing.
        if (strncmp($secretKey, "\xEF\xBB\xBF", 3) === 0) {
            $secretKey = substr($secretKey, 3);
        }
        $secretKey = trim($secretKey);
        if ($secretKey === '') {
            throw new ApiException('A secret key (sp_secret_...) is required.', 0, 'client', 'missing_api_key');
        }
        if (preg_match('/^[\x21-\x7E]+$/D', $secretKey) !== 1) {
            throw new ApiException('The secret key contains a space, a line break or a non-ASCII character. Pass the key alone.', 0, 'client', 'invalid_api_key_format');
        }
        if (strpos($secretKey, 'sp_client_') === 0) {
            throw new ApiException('That is the publishable key (sp_client_...). The server needs the secret key (sp_secret_...).', 0, 'client', 'publishable_key_given');
        }
        $mode = $options['mode'] ?? null;
        if ($mode !== 'live' && $mode !== 'sandbox') {
            throw new ApiException("The 'mode' option is required and must be 'live' or 'sandbox' (an unset configuration value must not silently mean live).", 0, 'client', 'mode_invalid');
        }
        $timeout = (int) ($options['timeout'] ?? 30);
        self::$keys[spl_object_id($this)] = $secretKey;
        $this->mode = $mode;
        $this->baseUrl = rtrim((string) ($options['base_url'] ?? self::BASE_URL), '/');
        $this->timeout = $timeout > 0 ? $timeout : 30;
        $this->transport = $options['transport'] ?? null;
    }

    public function __destruct()
    {
        unset(self::$keys[spl_object_id($this)]);
    }

    private function __clone()
    {
        // Not cloneable: the key is held by object id.
    }

    public function mode(): string
    {
        return $this->mode;
    }

    /**
     * Create a payment intent in the client's mode. A `mode` in the params may
     * repeat it; another one is refused, so that nothing passed along with an
     * order can turn a sandbox client live, or a live one sandbox.
     * There is NO idempotency key: every call creates a new intent, so this
     * method never retries; after a timeout, check your own order first.
     *
     * @param array<string,mixed> $params amount (minor units), currency ('USD'), and optionally
     *   reference, externalid, notify_url, metadata, description, descriptor, theme, mode, subscription
     * @return array<string,mixed> id, client_secret, amount, currency, status, mode
     */
    public function createPaymentIntent(array $params): array
    {
        // A `mode` left out or null must not fall through to the API's default
        // (live): the client's own mode is always the one sent.
        if (isset($params['mode']) && $params['mode'] !== $this->mode) {
            throw new ApiException("This client is in {$this->mode} mode and cannot create an intent in another mode. Create a second client for it.", 0, 'client', 'mode_mismatch');
        }
        $params['mode'] = $this->mode;
        // An empty PHP array would be sent as a JSON list, which the API
        // refuses for `metadata`: leave an empty one out.
        if (array_key_exists('metadata', $params) && ($params['metadata'] === [] || $params['metadata'] === null)) {
            unset($params['metadata']);
        } elseif (isset($params['metadata']) && is_array($params['metadata'])) {
            // Keys like '0', '1' make a PHP list, which would also go out as a
            // JSON list: always send an object.
            $params['metadata'] = (object) $params['metadata'];
        }
        return $this->request('POST', '/api/v1/payment-intents', $params);
    }

    /**
     * Read an intent back. Pass the id YOUR server stored for the order, never one from the browser.
     *
     * @return array<string,mixed> id, status, amount, currency, mode, reference, externalid, metadata,
     *   transaction_reference, last_attempt, created_at, expires_at, paid_at
     */
    public function retrievePaymentIntent(string $id): array
    {
        return $this->request('GET', '/api/v1/payment-intents/' . rawurlencode(self::requireId($id)));
    }

    /**
     * Set or clear (null) your own reference on an unpaid intent. Up to 128 characters.
     *
     * @return array<string,mixed> id, externalid
     */
    public function setExternalId(string $id, ?string $externalid): array
    {
        return $this->request('POST', '/api/v1/payment-intents/' . rawurlencode(self::requireId($id)), ['externalid' => $externalid]);
    }

    /**
     * What to do with an order, from the intent your server read back: one of
     * the STATE_* constants ('paid', 'processing', 'mismatch', 'unpaid').
     *
     * @param array<string,mixed> $intent the result of retrievePaymentIntent
     * @param int $amount minor units, from YOUR order
     */
    public function paymentState(array $intent, int $amount, string $currency = 'USD'): string
    {
        $status = $intent['status'] ?? null;
        if ($status === 'succeeded') {
            $matches = ($intent['amount'] ?? null) === $amount
                && ($intent['currency'] ?? null) === strtoupper($currency)
                && ($intent['mode'] ?? null) === $this->mode;
            return $matches ? self::STATE_PAID : self::STATE_MISMATCH;
        }
        // Only the two statuses that say "nothing was taken" allow another
        // payment. Anything else, a status this version does not know
        // included, is treated as not final: waiting is safe, charging again
        // is not.
        if ($status === 'requires_payment' || $status === 'failed') {
            return self::STATE_UNPAID;
        }
        return self::STATE_PROCESSING;
    }

    /**
     * True only when paymentState is 'paid'. A false is NOT "unpaid": it also
     * covers 'processing' and 'mismatch', where the customer must not be asked
     * to pay again. See paymentState.
     *
     * @param array<string,mixed> $intent the result of retrievePaymentIntent
     * @param int $amount minor units, from YOUR order
     */
    public function isPaid(array $intent, int $amount, string $currency = 'USD'): bool
    {
        return $this->paymentState($intent, $amount, $currency) === self::STATE_PAID;
    }

    /**
     * Read the body securepayAPI posts to your notify_url: { id, status, externalid }.
     * It is NOT signed, so this is only a hint: find your order by `externalid`,
     * take the intent id you stored on it, then retrievePaymentIntent and paymentState.
     *
     * @param string|array<string,mixed>|null $body the raw body (default: php://input) or the decoded array
     * @return array{id:string,status:string,externalid:?string}|null null when it is not such a message
     */
    public static function parseNotification($body = null): ?array
    {
        if ($body === null) {
            $body = (string) file_get_contents('php://input');
        }
        if (is_string($body)) {
            $body = json_decode($body, true);
        }
        if (!is_array($body) || !isset($body['id']) || !is_string($body['id']) || $body['id'] === '') {
            return null;
        }
        $status = $body['status'] ?? null;
        if ($status !== 'succeeded' && $status !== 'processing') {
            return null;
        }
        return [
            'id' => $body['id'],
            'status' => $status,
            'externalid' => isset($body['externalid']) && is_string($body['externalid']) ? $body['externalid'] : null,
        ];
    }

    /**
     * Keeps the key out of var_dump(), print_r() and var_export() of the client.
     *
     * @return array<string,mixed>
     */
    public function __debugInfo(): array
    {
        return ['mode' => $this->mode, 'baseUrl' => $this->baseUrl, 'timeout' => $this->timeout, 'secretKey' => '(hidden)'];
    }

    private function key(): string
    {
        $key = self::$keys[spl_object_id($this)] ?? '';
        if ($key === '') {
            throw new ApiException('This client has no key (it was unserialised): create it with new Client(...).', 0, 'client', 'missing_api_key');
        }
        return $key;
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array<string,mixed>
     */
    private function request(string $method, string $path, ?array $body = null): array
    {
        $headers = [
            'Authorization: Bearer ' . $this->key(),
            'User-Agent: securepayapi-php/' . self::VERSION,
        ];
        $payload = null;
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $payload = json_encode($body);
            if ($payload === false) {
                throw new ApiException('The request could not be encoded as JSON.', 0, 'client', 'invalid_request');
            }
        }
        [$status, $raw] = $this->transport !== null
            ? ($this->transport)($method, $this->baseUrl . $path, $headers, $payload)
            : $this->send($method, $this->baseUrl . $path, $headers, $payload);

        $data = $raw !== '' ? json_decode($raw, true) : null;
        if ($status < 200 || $status >= 300) {
            $e = is_array($data) && isset($data['error']) && is_array($data['error']) ? $data['error'] : [];
            throw new ApiException(
                (string) ($e['message'] ?? 'securepayAPI answered HTTP ' . $status . '.'),
                $status,
                (string) ($e['type'] ?? 'api'),
                (string) ($e['code'] ?? 'http_' . $status)
            );
        }
        // Every answer of this API is a JSON object; a list, a bare value or
        // an empty body is not one.
        if (!is_array($data) || substr(ltrim($raw), 0, 1) !== '{') {
            throw new ApiException('securepayAPI answered without a JSON object.', $status, 'api', 'invalid_response');
        }
        return $data;
    }

    /**
     * @param string[] $headers
     * @return array{0:int,1:string}
     */
    private function send(string $method, string $url, array $headers, ?string $payload): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            // The API never redirects; following one would carry the key along.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $this->timeout,
        ]);
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }
        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        // No curl_close(): it does nothing since PHP 8.0 and is deprecated in 8.5.
        unset($ch);
        if ($raw === false) {
            $timedOut = $errno === CURLE_OPERATION_TIMEDOUT;
            throw new ApiException(
                $timedOut
                    ? 'The request to securepayAPI timed out; whether it was carried out is unknown.'
                    : 'No answer from securepayAPI (not reached, or the connection broke; curl error ' . $errno . '); whether the request was carried out is unknown.',
                0,
                'network',
                $timedOut ? 'timeout' : 'network_error'
            );
        }
        return [$status, (string) $raw];
    }

    private static function requireId(string $id): string
    {
        if ($id === '') {
            throw new ApiException('A payment intent id is required.', 0, 'client', 'invalid_request');
        }
        return $id;
    }
}
