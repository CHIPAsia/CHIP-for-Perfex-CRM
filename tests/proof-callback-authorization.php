<?php
/**
 * Proof harness for CHIP-for-Perfex-CRM callback authorization guards.
 *
 * Loads the shipped controllers/Chip.php with minimal Perfex stubs and drives
 * its invoice-hash and attempt-reference checks, including behavioral calls to
 * redirect() and webhook().
 *
 * Run: php tests/proof-callback-authorization.php
 */

define('BASEPATH', __DIR__);

$GLOBALS['__total_rows'] = 0;

if (!function_exists('db_prefix')) {
    function db_prefix() { return 'tbl'; }
}
if (!function_exists('site_url')) {
    function site_url($p = '') { return 'https://example.test/' . ltrim($p, '/'); }
}
if (!function_exists('redirect')) {
    function redirect($u) { throw new RuntimeException('redirect:' . $u); }
}
if (!function_exists('set_alert')) {
    function set_alert($t, $m) {}
}
if (!function_exists('_l')) {
    function _l($k) { return $k; }
}
if (!function_exists('total_rows')) {
    function total_rows($t, $w) { return $GLOBALS['__total_rows']; }
}
if (!function_exists('show_404')) {
    function show_404() { throw new RuntimeException('404'); }
}
if (!function_exists('check_invoice_restrictions')) {
    function check_invoice_restrictions($id, $hash) {
        if ($hash !== 'goodhash') {
            throw new RuntimeException('invoice denied');
        }
    }
}

class App_Controller
{
    public $db;
    public $load;
    public $chip_gateway;
    public $chip_model;
    public $payment_attempts_model;
}

class FakeDbResult
{
    private $row;

    public function __construct($row) { $this->row = $row; }

    public function row() { return $this->row; }
}

class FakeDb
{
    public $row = null;

    public function where($key, $value) { return $this; }

    public function get($table) { return new FakeDbResult($this->row); }
}

class FakeLoad
{
    public function model($name) { return true; }
}

class FakeAttempts
{
    public $attempt = null;
    public $calls = [];

    public function getByReference($reference, $gateway) {
        $this->calls[] = [$reference, $gateway];
        return $this->attempt;
    }
}

class FakeGateway
{
    public $public_key = '';
    public $payment = null;
    public $getPaymentCalls = [];
    public $addPaymentCalls = [];

    public function getSetting($name) {
        return $name === 'public_key' ? $this->public_key : '';
    }

    public function get_payment($token) {
        $this->getPaymentCalls[] = $token;
        return $this->payment;
    }

    public function addPayment($data) {
        $this->addPaymentCalls[] = $data;
    }
}

class FakeChipModel
{
    public $insertResult = 1;
    public $insertCalls = [];

    public function insert($purchase) {
        $this->insertCalls[] = $purchase;
        return $this->insertResult;
    }
}

require_once __DIR__ . '/../controllers/Chip.php';

class TestChip extends Chip
{
    public $rawBody = '';

    protected function raw_webhook_payload() {
        return $this->rawBody;
    }

    protected function fail_webhook($message, $status = null, $reason = '') {
        throw new RuntimeException('webhook:' . ($status === null ? '' : $status) . ':' . $message);
    }

    public function callGetCallbackInvoice($invoice_id, $invoice_hash) {
        return $this->get_callback_invoice($invoice_id, $invoice_hash);
    }

    public function callValidatedAttemptReference($attemptReference, $invoice_id) {
        return $this->validated_attempt_reference($attemptReference, $invoice_id);
    }

    public function callAttemptReferenceFromPurchase($payment, $invoice) {
        return $this->attempt_reference_from_purchase($payment, $invoice);
    }
}

$pass = 0;
$fail = 0;
$failures = [];

function check($label, $condition, $detail = '')
{
    global $pass, $fail, $failures;

    if ($condition) {
        $pass++;
        echo "  PASS  $label\n";
        return;
    }

    $fail++;
    $failures[] = $label . ($detail !== '' ? " ($detail)" : '');
    echo "  FAIL  $label" . ($detail !== '' ? "  -> $detail" : '') . "\n";
}

function expect_throw($label, callable $fn, $expectedPrefix = null)
{
    try {
        $fn();
    } catch (Throwable $e) {
        check(
            $label,
            $expectedPrefix === null || strpos($e->getMessage(), $expectedPrefix) === 0,
            'got: ' . $e->getMessage()
        );
        return;
    }

    check($label, false, 'no exception');
}

function make_test_chip()
{
    $chip = new TestChip();
    $chip->db = new FakeDb();
    $chip->db->row = (object) ['id' => 5, 'hash' => 'goodhash', 'token' => 'purchase-123'];
    $chip->load = new FakeLoad();
    $chip->chip_gateway = new FakeGateway();
    $chip->chip_model = new FakeChipModel();
    $chip->payment_attempts_model = new FakeAttempts();

    return $chip;
}

function invoice_row()
{
    return (object) ['id' => 5, 'hash' => 'goodhash', 'token' => 'purchase-123'];
}

function paid_payment($reference = 5, $callbackInvoiceId = 5, $callbackHash = 'goodhash', $callbackRef = 'attempt-own')
{
    return [
        'id' => 'purchase-123',
        'status' => 'paid',
        'reference' => $reference,
        'success_callback' => 'https://example.test/gateways/chip/webhook/'
            . $callbackInvoiceId . '/' . $callbackHash . '/' . $callbackRef,
        'payment' => ['amount' => 10000],
        'transaction_data' => ['payment_method' => 'fpx'],
    ];
}

function sign_payload($content, $privateKeyPem)
{
    openssl_sign($content, $signature, $privateKeyPem, OPENSSL_ALGO_SHA256);

    return base64_encode($signature);
}

function assert_no_payment($label, $chip)
{
    check(
        $label,
        count($chip->chip_model->insertCalls) === 0 && count($chip->chip_gateway->addPaymentCalls) === 0,
        'insert=' . count($chip->chip_model->insertCalls)
            . ' addPayment=' . count($chip->chip_gateway->addPaymentCalls)
    );
}

echo "== 1. redirect() enforces check_invoice_restrictions() first ==\n";

$chip = make_test_chip();
$chip->db = null;

expect_throw(
    'invalid invoice hash is rejected before DB access',
    function () use ($chip) { $chip->redirect(5, 'badhash'); },
    'invoice denied'
);
assert_no_payment('rejected redirect records no payment', $chip);

echo "\n== 2. get_callback_invoice() binds the URL hash to the invoice ==\n";

$chip = new TestChip();
$chip->db = new FakeDb();
$chip->db->row = (object) ['id' => 5, 'hash' => 'abc', 'token' => 'tok'];

$invoice = $chip->callGetCallbackInvoice(5, 'abc');
check('matching id and hash returns the invoice', is_object($invoice) && $invoice->id === 5);

expect_throw(
    'mismatched hash is rejected',
    function () use ($chip) { $chip->callGetCallbackInvoice(5, 'wrong'); },
    '404'
);

$chip->db->row = null;
expect_throw(
    'missing invoice is rejected',
    function () use ($chip) { $chip->callGetCallbackInvoice(5, 'abc'); },
    '404'
);

echo "\n== 3. validated_attempt_reference() only accepts this invoice's attempt ==\n";

$chip = new TestChip();
$chip->load = new FakeLoad();
$chip->payment_attempts_model = new FakeAttempts();

$chip->payment_attempts_model->attempt = (object) ['invoice_id' => 5, 'payment_gateway' => 'chip'];
check('matching invoice attempt is accepted', $chip->callValidatedAttemptReference('ref-1', 5) === 'ref-1');
$lastCall = end($chip->payment_attempts_model->calls);
check(
    'attempt lookup is scoped to the chip gateway',
    $lastCall === ['ref-1', 'chip'],
    json_encode($lastCall)
);

$chip->payment_attempts_model->attempt = (object) ['invoice_id' => 9, 'payment_gateway' => 'chip'];
check('another invoice attempt is rejected', $chip->callValidatedAttemptReference('ref-foreign', 5) === null);

$chip->payment_attempts_model->attempt = null;
check('unknown attempt is rejected', $chip->callValidatedAttemptReference('ref-missing', 5) === null);
check('empty attempt stays null', $chip->callValidatedAttemptReference('', 5) === null);
check('non-string attempt stays null', $chip->callValidatedAttemptReference(null, 5) === null);

$allScopedToChip = true;
foreach ($chip->payment_attempts_model->calls as $call) {
    if (!isset($call[1]) || $call[1] !== 'chip') {
        $allScopedToChip = false;
    }
}
check('every attempt lookup passes the chip gateway', $allScopedToChip);

echo "\n== 4. attempt reference is derived from the trusted purchase callback ==\n";

$chip = new TestChip();
$invoice = invoice_row();
$payment = paid_payment();

check(
    'extracts the attempt reference from success_callback',
    $chip->callAttemptReferenceFromPurchase($payment, $invoice) === 'attempt-own'
);
check(
    'rejects success_callback for another invoice id',
    $chip->callAttemptReferenceFromPurchase(paid_payment(5, 9, 'goodhash', 'attempt-foreign'), $invoice) === null
);
check(
    'rejects success_callback with another invoice hash',
    $chip->callAttemptReferenceFromPurchase(paid_payment(5, 5, 'otherhash', 'attempt-own'), $invoice) === null
);
check(
    'rejects non-webhook success_callback path',
    $chip->callAttemptReferenceFromPurchase(
        ['success_callback' => 'https://example.test/other/chip/5/goodhash/attempt-own'],
        $invoice
    ) === null
);
check(
    'rejects missing success_callback',
    $chip->callAttemptReferenceFromPurchase(['id' => 'purchase-123'], $invoice) === null
);
check(
    'rejects non-string success_callback',
    $chip->callAttemptReferenceFromPurchase(['success_callback' => ['x']], $invoice) === null
);

echo "\n== 5. redirect() behavioral checks ==\n";

$chip = make_test_chip();
$chip->chip_gateway->payment = paid_payment(5, 5, 'goodhash', 'attempt-own');
$chip->payment_attempts_model->attempt = (object) ['invoice_id' => 5];
expect_throw(
    'authorized redirect finishes through the invoice redirect',
    function () use ($chip) { $chip->redirect(5, 'goodhash', 'attempt-foreign'); },
    'redirect:'
);
check('authorized redirect records the payment once', count($chip->chip_model->insertCalls) === 1);
check(
    'authorized redirect passes only the derived attempt reference',
    isset($chip->chip_gateway->addPaymentCalls[0])
        && $chip->chip_gateway->addPaymentCalls[0]['payment_attempt_reference'] === 'attempt-own',
    json_encode($chip->chip_gateway->addPaymentCalls)
);

$chip = make_test_chip();
$chip->chip_gateway->payment = paid_payment(5, 5, 'goodhash', 'attempt-own');
$chip->payment_attempts_model->attempt = (object) ['invoice_id' => 5];
expect_throw(
    'authorized redirect without URL attempt still completes',
    function () use ($chip) { $chip->redirect(5, 'goodhash'); },
    'redirect:'
);
check(
    'redirect without URL attempt recovers the purchase attempt reference',
    isset($chip->chip_gateway->addPaymentCalls[0])
        && $chip->chip_gateway->addPaymentCalls[0]['payment_attempt_reference'] === 'attempt-own',
    json_encode($chip->chip_gateway->addPaymentCalls)
);

$chip = make_test_chip();
$chip->chip_gateway->payment = paid_payment(5, 9, 'goodhash', 'attempt-foreign');
$chip->payment_attempts_model->attempt = (object) ['invoice_id' => 5];
expect_throw(
    'redirect with unrelated purchase callback still completes',
    function () use ($chip) { $chip->redirect(5, 'goodhash', 'attempt-own'); },
    'redirect:'
);
check(
    'redirect never falls back to the URL attempt when purchase callback is unrelated',
    isset($chip->chip_gateway->addPaymentCalls[0])
        && $chip->chip_gateway->addPaymentCalls[0]['payment_attempt_reference'] === null,
    json_encode($chip->chip_gateway->addPaymentCalls)
);

echo "\n== 6. webhook() behavioral checks ==\n";

$key = openssl_pkey_new([
    'private_key_bits' => 2048,
    'private_key_type' => OPENSSL_KEYTYPE_RSA,
]);
if ($key === false) {
    die("Unable to generate RSA key for webhook signature tests\n");
}
openssl_pkey_export($key, $privateKeyPem);
$keyDetails = openssl_pkey_get_details($key);
$publicKeyPem = $keyDetails['key'];

$chip = make_test_chip();
$chip->chip_gateway->public_key = $publicKeyPem;
$chip->payment_attempts_model->attempt = (object) ['invoice_id' => 5];
$content = json_encode(paid_payment(5, 5, 'goodhash', 'attempt-own'));
$_SERVER['HTTP_X_SIGNATURE'] = sign_payload($content, $privateKeyPem);
$chip->rawBody = $content;
$chip->webhook(5, 'goodhash', 'attempt-foreign');
check('authorized webhook records the payment once', count($chip->chip_model->insertCalls) === 1);
check(
    'authorized webhook passes only the derived attempt reference',
    isset($chip->chip_gateway->addPaymentCalls[0])
        && $chip->chip_gateway->addPaymentCalls[0]['payment_attempt_reference'] === 'attempt-own',
    json_encode($chip->chip_gateway->addPaymentCalls)
);

$chip = make_test_chip();
$chip->chip_gateway->public_key = $publicKeyPem;
$chip->payment_attempts_model->attempt = (object) ['invoice_id' => 5];
$content = json_encode(paid_payment(5, 5, 'goodhash', 'attempt-own'));
$_SERVER['HTTP_X_SIGNATURE'] = sign_payload($content, $privateKeyPem);
$chip->rawBody = $content;
$chip->webhook(5, 'goodhash');
check(
    'webhook without URL attempt recovers the purchase attempt reference',
    isset($chip->chip_gateway->addPaymentCalls[0])
        && $chip->chip_gateway->addPaymentCalls[0]['payment_attempt_reference'] === 'attempt-own',
    json_encode($chip->chip_gateway->addPaymentCalls)
);

$chip = make_test_chip();
$chip->chip_gateway->public_key = $publicKeyPem;
$chip->payment_attempts_model->attempt = (object) ['invoice_id' => 5];
$content = json_encode(paid_payment(5, 5, 'goodhash', 'attempt-own'));
$_SERVER['HTTP_X_SIGNATURE'] = base64_encode(str_repeat('x', 256));
$chip->rawBody = $content;
expect_throw(
    'webhook rejects an invalid signature',
    function () use ($chip) { $chip->webhook(5, 'goodhash', 'attempt-own'); },
    'webhook:403:'
);
assert_no_payment('invalid signature records no payment', $chip);

$chip = make_test_chip();
$chip->chip_gateway->public_key = $publicKeyPem;
$chip->payment_attempts_model->attempt = (object) ['invoice_id' => 5];
$content = '{broken json';
$_SERVER['HTTP_X_SIGNATURE'] = sign_payload($content, $privateKeyPem);
$chip->rawBody = $content;
expect_throw(
    'webhook rejects an invalid payload',
    function () use ($chip) { $chip->webhook(5, 'goodhash'); },
    'webhook:400:'
);
assert_no_payment('invalid payload records no payment', $chip);

$chip = make_test_chip();
$chip->chip_gateway->public_key = $publicKeyPem;
$chip->payment_attempts_model->attempt = (object) ['invoice_id' => 5];
$content = json_encode(paid_payment());
unset($_SERVER['HTTP_X_SIGNATURE']);
$chip->rawBody = $content;
expect_throw(
    'webhook rejects a missing signature header',
    function () use ($chip) { $chip->webhook(5, 'goodhash'); },
    'webhook:'
);
assert_no_payment('missing signature records no payment', $chip);

$chip = make_test_chip();
$chip->chip_gateway->public_key = $publicKeyPem;
$chip->payment_attempts_model->attempt = (object) ['invoice_id' => 5];
$content = json_encode(paid_payment(9, 5, 'goodhash', 'attempt-own'));
$_SERVER['HTTP_X_SIGNATURE'] = sign_payload($content, $privateKeyPem);
$chip->rawBody = $content;
expect_throw(
    'webhook rejects a signed payload for another invoice reference',
    function () use ($chip) { $chip->webhook(5, 'goodhash', 'attempt-own'); },
    'webhook:400:'
);
assert_no_payment('reference mismatch records no payment', $chip);

$chip = make_test_chip();
$chip->chip_gateway->public_key = $publicKeyPem;
$chip->payment_attempts_model->attempt = (object) ['invoice_id' => 5];
$content = json_encode(paid_payment());
$_SERVER['HTTP_X_SIGNATURE'] = sign_payload($content, $privateKeyPem);
$chip->rawBody = $content;
expect_throw(
    'webhook rejects a callback hash that does not match the invoice',
    function () use ($chip) { $chip->webhook(5, 'wronghash', 'attempt-own'); },
    '404'
);
assert_no_payment('callback hash mismatch records no payment', $chip);

$chip = make_test_chip();
$chip->chip_gateway->public_key = $publicKeyPem;
$chip->payment_attempts_model->attempt = (object) ['invoice_id' => 5];
$pending = paid_payment();
$pending['status'] = 'pending';
$content = json_encode($pending);
$_SERVER['HTTP_X_SIGNATURE'] = sign_payload($content, $privateKeyPem);
$chip->rawBody = $content;
$chip->webhook(5, 'goodhash', 'attempt-own');
assert_no_payment('non-paid webhook records no payment', $chip);

$chip = make_test_chip();
$chip->chip_gateway->public_key = $publicKeyPem;
$chip->payment_attempts_model->attempt = (object) ['invoice_id' => 5];
$content = json_encode(paid_payment(5, 9, 'goodhash', 'attempt-foreign'));
$_SERVER['HTTP_X_SIGNATURE'] = sign_payload($content, $privateKeyPem);
$chip->rawBody = $content;
$chip->webhook(5, 'goodhash', 'attempt-own');
check(
    'webhook never falls back to the URL attempt when purchase callback is unrelated',
    isset($chip->chip_gateway->addPaymentCalls[0])
        && $chip->chip_gateway->addPaymentCalls[0]['payment_attempt_reference'] === null,
    json_encode($chip->chip_gateway->addPaymentCalls)
);

echo "\n" . str_repeat('-', 62) . "\n";
echo sprintf("  %d passed, %d failed\n", $pass, $fail);
if ($failures) {
    echo "  failures:\n";
    foreach ($failures as $f) {
        echo "    - $f\n";
    }
}
echo str_repeat('-', 62) . "\n";

exit($fail === 0 ? 0 : 1);
