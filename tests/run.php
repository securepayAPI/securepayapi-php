<?php
// php tests/run.php   (the last block calls the live API with a made-up key;
// set SECUREPAY_OFFLINE=1 to skip it). No test framework needed.

declare(strict_types=1);

require __DIR__ . '/../src/ApiException.php';
require __DIR__ . '/../src/Client.php';

use SecurePayAPI\ApiException;
use SecurePayAPI\Client;

$passed = 0;
$failed = 0;
function check(string $name, bool $ok): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
}
function code(callable $f): string
{
    try {
        $f();
    } catch (ApiException $e) {
        return $e->getErrorCode();
    }
    return '(no exception)';
}

$key = 'sp_secret_' . str_repeat('0', 32);
$calls = [];
$answer = [200, '{}'];
$transport = function (string $method, string $url, array $headers, ?string $body) use (&$calls, &$answer): array {
    $calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body === null ? null : json_decode($body, true)];
    return $answer;
};

check('refuses an empty key', code(function () { new Client('', ['mode' => 'live']); }) === 'missing_api_key');
check('refuses the publishable key', code(function () { new Client('sp_client_abc', ['mode' => 'live']); }) === 'publishable_key_given');
check('refuses the publishable key behind a byte-order mark', code(function () { new Client("\xEF\xBB\xBFsp_client_abc", ['mode' => 'live']); }) === 'publishable_key_given');
check('refuses a key with a header injected after a line break', code(function () use ($key) { new Client($key . "\r\nX-Injected: 1", ['mode' => 'live']); }) === 'invalid_api_key_format');
check('refuses a key with a second line', code(function () use ($key) { new Client($key . "\n# prod key", ['mode' => 'live']); }) === 'invalid_api_key_format');
try {
    new Client($key . "\nx", ['mode' => 'live']);
} catch (ApiException $e) {
    check('the refusal does not echo the key', strpos($e->getMessage(), $key) === false);
}
foreach ([['no options', []], ['null', ['mode' => null]], ['false (getenv)', ['mode' => false]], ['empty', ['mode' => '']], ['unknown', ['mode' => 'test']], ['upper case', ['mode' => 'LIVE']]] as [$label, $options]) {
    check('mode is required, never guessed: ' . $label, code(function () use ($key, $options) { new Client($key, $options); }) === 'mode_invalid');
}
check('mode live is kept', (new Client($key, ['mode' => 'live']))->mode() === 'live');
$dump = print_r(new Client($key, ['mode' => 'live']), true) . var_export(new Client($key, ['mode' => 'live']), true);
ob_start();
var_dump(new Client($key, ['mode' => 'live']));
$dump .= ob_get_clean();
$dump .= print_r((array) new Client($key, ['mode' => 'live']), true) . json_encode(new Client($key, ['mode' => 'live']));
try {
    $dump .= serialize(new Client($key, ['mode' => 'live']));
} catch (\Throwable $e) {
    $dump .= '';
}
check('the key is not printed when the client is dumped, cast, exported or serialised', strpos($dump, 'sp_secret_') === false);
$copy = unserialize(serialize(new Client($key, ['mode' => 'live', 'base_url' => 'https://127.0.0.1:9'])));
check('an unserialised copy has no key and refuses to call', code(function () use ($copy) { $copy->retrievePaymentIntent('pi_1'); }) === 'missing_api_key');
$a = new Client($key, ['mode' => 'live', 'transport' => $transport]);
unset($a);
$b = new Client('sp_secret_' . str_repeat('1', 32), ['mode' => 'live', 'transport' => $transport]);
$b->retrievePaymentIntent('pi_1');
check('a new client never gets a destroyed client\'s key', in_array('Authorization: Bearer sp_secret_' . str_repeat('1', 32), $calls[count($calls) - 1]['headers'], true));
$calls = [];

$sp = new Client($key, ['mode' => 'sandbox', 'transport' => $transport]);

$answer = [200, '{"id":"pi_1","client_secret":"pi_1_secret_x","amount":2000,"currency":"USD","status":"requires_payment","mode":"sandbox"}'];
$pi = $sp->createPaymentIntent(['amount' => 2000, 'currency' => 'USD', 'externalid' => 'o1']);
check('create returns the intent', $pi['id'] === 'pi_1' && $pi['client_secret'] === 'pi_1_secret_x');
check('create posts to the intents route', $calls[0]['method'] === 'POST' && $calls[0]['url'] === 'https://checkout.securepayapi.com/api/v1/payment-intents');
check('create sends the key', in_array('Authorization: Bearer ' . $key, $calls[0]['headers'], true));
check('create sends the client mode and the fields as given', $calls[0]['body'] === ['amount' => 2000, 'currency' => 'USD', 'externalid' => 'o1', 'mode' => 'sandbox']);

foreach (['live', 'LIVE', '', 0, false, 'test'] as $other) {
    check('create never leaves the client mode: ' . var_export($other, true), code(function () use ($sp, $other) { $sp->createPaymentIntent(['amount' => 1, 'currency' => 'USD', 'mode' => $other]); }) === 'mode_mismatch');
}
check('...and nothing was sent for them', count($calls) === 1);
$sp->createPaymentIntent(['amount' => 1, 'currency' => 'USD', 'mode' => 'sandbox']);
check('the client mode may be repeated', $calls[1]['body']['mode'] === 'sandbox');

$answer = [200, '{"id":"pi_3","externalid":"o3"}'];
$sp->retrievePaymentIntent('pi_3/../x');
check('retrieve escapes the id', $calls[2]['method'] === 'GET' && $calls[2]['url'] === 'https://checkout.securepayapi.com/api/v1/payment-intents/pi_3%2F..%2Fx' && $calls[2]['body'] === null);
$sp->setExternalId('pi_3', null);
check('setExternalId can clear', $calls[3]['method'] === 'POST' && array_key_exists('externalid', $calls[3]['body']) && $calls[3]['body']['externalid'] === null);

$sp->createPaymentIntent(['amount' => 1, 'currency' => 'USD', 'mode' => null, 'metadata' => []]);
check('a null mode never falls through to the API default', $calls[4]['body']['mode'] === 'sandbox');
check('an empty metadata array is left out, not sent as a list', !array_key_exists('metadata', $calls[4]['body']));
$sp->createPaymentIntent(['amount' => 1, 'currency' => 'USD', 'metadata' => ['k' => 'v']]);
check('metadata with values is sent as an object', $calls[5]['body']['metadata'] === ['k' => 'v']);
$seenRaw = null;
$rawSp = new Client($key, ['mode' => 'live', 'transport' => function ($m, $u, $h, $b) use (&$seenRaw) { $seenRaw = $b; return [200, '{"id":"pi_9"}']; }]);
$rawSp->createPaymentIntent(['amount' => 1, 'currency' => 'USD', 'metadata' => ['0' => 'a', '1' => 'b']]);
check('metadata with numeric keys still goes out as a JSON object', strpos((string) $seenRaw, '"metadata":{"0":"a","1":"b"}') !== false);
$trimmed = new Client("\xEF\xBB\xBF  $key\r\n", ['mode' => 'live', 'transport' => $transport]);
$trimmed->retrievePaymentIntent('pi_1');
check('a key with a byte-order mark and a line break at the ends is trimmed', in_array('Authorization: Bearer ' . $key, $calls[6]['headers'], true));
check('a blank key is refused', code(function () { new Client("  \n", ['mode' => 'live']); }) === 'missing_api_key');
check('an empty id is refused', code(function () use ($sp) { $sp->retrievePaymentIntent(''); }) === 'invalid_request');

$answer = [400, '{"error":{"type":"invalid_request","code":"currency_unsupported","message":"Only \'USD\' is supported in this version."}}'];
try {
    $sp->createPaymentIntent(['amount' => 1, 'currency' => 'EUR']);
    check('an API error is thrown', false);
} catch (ApiException $e) {
    check('an API error carries status, type, code, message', $e->getHttpStatus() === 400 && $e->getErrorType() === 'invalid_request' && $e->getErrorCode() === 'currency_unsupported' && strpos($e->getMessage(), 'USD') !== false);
}
$answer = [502, '<html>bad gateway</html>'];
check('a non-JSON error is reported by status', code(function () use ($sp) { $sp->retrievePaymentIntent('pi_1'); }) === 'http_502');
$answer = [200, ''];
check('an empty success is reported', code(function () use ($sp) { $sp->retrievePaymentIntent('pi_1'); }) === 'invalid_response');
$answer = [200, '[]'];
check('a JSON list is not an answer', code(function () use ($sp) { $sp->retrievePaymentIntent('pi_1'); }) === 'invalid_response');
$answer = [200, '[{"id":"pi_1"}]'];
check('a JSON list of objects is not an answer', code(function () use ($sp) { $sp->retrievePaymentIntent('pi_1'); }) === 'invalid_response');
$answer = [302, ''];
check('a redirect is an error, not followed', code(function () use ($sp) { $sp->retrievePaymentIntent('pi_1'); }) === 'http_302');

$live = new Client($key, ['mode' => 'live']);
check('state: paid', $live->paymentState(['status' => 'succeeded', 'amount' => 2000, 'currency' => 'USD', 'mode' => 'live'], 2000) === Client::STATE_PAID);
check('state: processing', $live->paymentState(['status' => 'processing', 'amount' => 2000, 'currency' => 'USD', 'mode' => 'live'], 2000) === 'processing');
check('state: requires_payment is unpaid', $live->paymentState(['status' => 'requires_payment'], 2000) === 'unpaid');
check('state: failed is unpaid', $live->paymentState(['status' => 'failed'], 2000) === 'unpaid');
check('state: an unknown status is never "the customer may pay"', $live->paymentState(['status' => 'requires_review'], 2000) === 'processing');
check('state: an intent without a status is not final', $live->paymentState([], 2000) === 'processing');
check('state: succeeded with another amount is a mismatch, not unpaid', $live->paymentState(['status' => 'succeeded', 'amount' => 1999, 'currency' => 'USD', 'mode' => 'live'], 2000) === 'mismatch');
check('state: succeeded in the other mode is a mismatch', $live->paymentState(['status' => 'succeeded', 'amount' => 2000, 'currency' => 'USD', 'mode' => 'sandbox'], 2000) === 'mismatch');
check('state: succeeded in another currency is a mismatch', $live->paymentState(['status' => 'succeeded', 'amount' => 2000, 'currency' => 'EUR', 'mode' => 'live'], 2000) === 'mismatch');
$ok = ['status' => 'succeeded', 'amount' => 2000, 'currency' => 'USD', 'mode' => 'live'];
check('isPaid: succeeded, right amount, USD, client mode', $live->isPaid($ok, 2000) === true);
check('isPaid: processing is not paid', $live->isPaid(['status' => 'processing'] + $ok, 2000) === false);
check('isPaid: wrong amount', $live->isPaid(['amount' => 1999] + $ok, 2000) === false);
check('isPaid: amount as a string is not accepted', $live->isPaid(['amount' => '2000'] + $ok, 2000) === false);
check('isPaid: sandbox intent on a live client', $live->isPaid(['mode' => 'sandbox'] + $ok, 2000) === false);
check('isPaid: other currency', $live->isPaid(['currency' => 'EUR'] + $ok, 2000) === false);
check('isPaid: empty intent', $live->isPaid([], 2000) === false);
check('isPaid: currency given in lower case', $live->isPaid($ok, 2000, 'usd') === true);

check('notification: documented body', Client::parseNotification('{"id":"pi_1","status":"succeeded","externalid":"o1"}') === ['id' => 'pi_1', 'status' => 'succeeded', 'externalid' => 'o1']);
check('notification: decoded array, null externalid', Client::parseNotification(['id' => 'pi_1', 'status' => 'processing', 'externalid' => null]) === ['id' => 'pi_1', 'status' => 'processing', 'externalid' => null]);
check('notification: unknown status', Client::parseNotification(['id' => 'pi_1', 'status' => 'failed']) === null);
check('notification: no id', Client::parseNotification(['status' => 'succeeded']) === null);
check('notification: not JSON', Client::parseNotification('not json') === null);

if (!getenv('SECUREPAY_OFFLINE')) {
    $real = new Client($key, ['mode' => 'sandbox']);
    try {
        $real->createPaymentIntent(['amount' => 2000, 'currency' => 'USD']);
        check('live API refuses a made-up key', false);
    } catch (ApiException $e) {
        check('live API refuses a made-up key in the documented shape', $e->getHttpStatus() === 401 && $e->getErrorType() === 'authentication' && $e->getErrorCode() === 'invalid_api_key');
    }
    check('live API: read with a made-up key', code(function () use ($real) { $real->retrievePaymentIntent('pi_doesnotexist'); }) === 'invalid_api_key');
    $down = new Client($key, ['mode' => 'sandbox', 'base_url' => 'https://127.0.0.1:9', 'timeout' => 5]);
    check('an unreachable host is a network error', in_array(code(function () use ($down) { $down->retrievePaymentIntent('pi_1'); }), ['network_error', 'timeout'], true));
    try {
        $down->retrievePaymentIntent('pi_1');
    } catch (ApiException $e) {
        check('a network error says the outcome is unknown and carries no key', strpos($e->getMessage(), 'unknown') !== false && strpos($e->getMessage(), 'sp_secret_') === false);
    }
}

echo "\n" . ($failed === 0 ? 'ALL PASS' : 'FAILED') . " ($passed checks, $failed failed)\n";
exit($failed === 0 ? 0 : 1);
