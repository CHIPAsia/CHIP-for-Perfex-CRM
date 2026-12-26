<?php
/**
 * Proof harness for CHIP-for-Perfex-CRM callback authorization guards.
 *
 * Loads the shipped controllers/Chip.php with minimal Perfex stubs and drives
 * its invoice-hash and attempt-reference checks.
 *
 * Run: php tests/proof-callback-authorization.php
 */

define('BASEPATH', __DIR__);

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
    function total_rows($t, $w) { return 0; }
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

    public function getByReference($reference, $gateway) { return $this->attempt; }
}

require_once __DIR__ . '/../controllers/Chip.php';

class TestChip extends Chip
{
    public function callGetCallbackInvoice($invoice_id, $invoice_hash) {
        return $this->get_callback_invoice($invoice_id, $invoice_hash);
    }

    public function callValidatedAttemptReference($attemptReference, $invoice_id) {
        return $this->validated_attempt_reference($attemptReference, $invoice_id);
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

echo "== 1. redirect() enforces check_invoice_restrictions() first ==\n";

$chip = new TestChip();
$chip->db = null;

try {
    $chip->redirect(5, 'badhash');
    check('invalid invoice hash is rejected before DB access', false, 'redirect() did not call check_invoice_restrictions()');
} catch (Throwable $e) {
    check(
        'invalid invoice hash is rejected before DB access',
        $e->getMessage() === 'invoice denied',
        'got: ' . $e->getMessage()
    );
}

echo "\n== 2. get_callback_invoice() binds the URL hash to the invoice ==\n";

$chip = new TestChip();
$chip->db = new FakeDb();
$chip->db->row = (object) ['id' => 5, 'hash' => 'abc', 'token' => 'tok'];

$invoice = $chip->callGetCallbackInvoice(5, 'abc');
check('matching id and hash returns the invoice', is_object($invoice) && $invoice->id === 5);

try {
    $chip->callGetCallbackInvoice(5, 'wrong');
    check('mismatched hash is rejected', false, 'no 404');
} catch (RuntimeException $e) {
    check('mismatched hash is rejected', $e->getMessage() === '404', 'got: ' . $e->getMessage());
}

$chip->db->row = null;
try {
    $chip->callGetCallbackInvoice(5, 'abc');
    check('missing invoice is rejected', false, 'no 404');
} catch (RuntimeException $e) {
    check('missing invoice is rejected', $e->getMessage() === '404', 'got: ' . $e->getMessage());
}

echo "\n== 3. validated_attempt_reference() only accepts this invoice's attempt ==\n";

$chip = new TestChip();
$chip->load = new FakeLoad();
$chip->payment_attempts_model = new FakeAttempts();

$chip->payment_attempts_model->attempt = (object) ['invoice_id' => 5, 'payment_gateway' => 'chip'];
check('matching invoice attempt is accepted', $chip->callValidatedAttemptReference('ref-1', 5) === 'ref-1');

$chip->payment_attempts_model->attempt = (object) ['invoice_id' => 9, 'payment_gateway' => 'chip'];
check('another invoice attempt is rejected', $chip->callValidatedAttemptReference('ref-foreign', 5) === null);

$chip->payment_attempts_model->attempt = null;
check('unknown attempt is rejected', $chip->callValidatedAttemptReference('ref-missing', 5) === null);
check('empty attempt stays null', $chip->callValidatedAttemptReference('', 5) === null);
check('non-string attempt stays null', $chip->callValidatedAttemptReference(null, 5) === null);

echo "\n== 4. webhook binds the signed reference and callback hash ==\n";

$ctrl_src = file_get_contents(__DIR__ . '/../controllers/Chip.php');
check(
    'webhook validates the callback invoice hash',
    strpos($ctrl_src, '$invoice = $this->get_callback_invoice($invoice_id, $invoice_hash);') !== false
);
check(
    'webhook requires signed reference to match the invoice id',
    strpos($ctrl_src, "(string) \$payment['reference'] !== (string) \$invoice->id") !== false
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
