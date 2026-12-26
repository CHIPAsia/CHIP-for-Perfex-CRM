<?php
defined('BASEPATH') or exit('No direct script access allowed');

class Chip extends App_Controller
{
  public function redirect($invoice_id, $invoice_hash, $attemptReference = null) {
    // Verify the invoice hash bearer token (and the client-login restriction
    // when enabled) before touching the invoice, matching Perfex core gateway
    // controllers. Without this, any visitor can act on any invoice id.
    check_invoice_restrictions($invoice_id, $invoice_hash);

    $this->db->where('id', $invoice_id);
    $invoice = $this->db->get(db_prefix() . 'invoices')->row();

    if (!$invoice) {
      redirect(site_url('invoice/' . $invoice_id . '/' . $invoice_hash));
      return;
    }

    $invoice_id   = $invoice->id;
    $invoice_hash = $invoice->hash;

    $payment = $this->chip_gateway->get_payment($invoice->token);

    // get_payment() returns null when the lookup fails (invalid credential,
    // non-2xx, transport error) or when the invoice has no token yet. Reading
    // $payment['status'] on null is a TypeError on PHP 8, which is not an
    // Exception and escapes the request as an uncaught fatal.
    if (!is_array($payment) || !isset($payment['status'])) {
      set_alert('danger', 'Unable to verify the payment with CHIP. Please try again.');
      redirect(site_url('invoice/' . $invoice_id . '/' . $invoice_hash));
      return;
    }

    if ($payment['status'] == 'paid') {
      set_alert( 'success' , _l( 'online_payment_recorded_success'));

      // The attempt reference in the callback URL is attacker-controlled and
      // is not signed by CHIP. Derive it from the trusted purchase returned by
      // get_payment(): its success_callback was stored by process_payment()
      // when the purchase was created and contains this purchase's attempt.
      $attemptReference = $this->validated_attempt_reference(
        $this->attempt_reference_from_purchase($payment, $invoice),
        $invoice_id
      );

      if (total_rows('invoicepaymentrecords', ['invoiceid' => $invoice_id, 'transactionid' => $payment['id']]) == 0) {

        $this->load->model('chip/chip_model');
        
        if ($this->chip_model->insert($payment)) {

          $this->chip_gateway->addPayment([
            'amount'        => $payment['payment']['amount'] / 100,
            'invoiceid'     => $invoice_id,
            'paymentmethod' => strtoupper($payment['transaction_data']['payment_method']),
            'transactionid' => $payment['id'],
            'payment_attempt_reference' => $attemptReference,
          ]);
        }
      }
    } else {
      set_alert( 'danger', _l( 'online_payment_recorded_success_fail_database'));
    }

    redirect(site_url('invoice/' . $invoice_id . '/' . $invoice_hash));
  }

  public function webhook($invoice_id, $invoice_hash, $attemptReference = null) { 
    if ( !isset( $_SERVER['HTTP_X_SIGNATURE'] ) ) {
      $this->fail_webhook('No X Signature received from headers');
    }
    
    if ( empty($content = $this->raw_webhook_payload()) ) {
      $this->fail_webhook('No input received');
    }

    $payment = json_decode($content, true);

    // A malformed or non-object body decodes to null, and reading
    // $payment['status'] on null is a TypeError on PHP 8 rather than a
    // catchable error. Reject the payload before touching it.
    if ( !is_array($payment) || !isset($payment['status']) ) {
      $this->fail_webhook('Invalid payload', 400, 'Bad Request');
    }

    $public_key = $this->chip_gateway->getSetting('public_key');
    $public_key = str_replace( '\n', "\n", $public_key );

    if ( openssl_verify( $content,  base64_decode($_SERVER['HTTP_X_SIGNATURE']), $public_key, 'sha256WithRSAEncryption' ) != 1 ) {
      $this->fail_webhook('Invalid X Signature', 403, 'Forbidden');
    }

    if ( $payment['status'] != 'paid' ) {
      return;
    }

    $invoice = $this->get_callback_invoice($invoice_id, $invoice_hash);

    if ( !isset($payment['reference']) || (string) $payment['reference'] !== (string) $invoice->id ) {
      $this->fail_webhook('Invalid invoice reference', 400, 'Bad Request');
    }

    $invoice_id = $invoice->id;

    // The signed payload's success_callback is the trusted source for this
    // purchase's attempt reference; the URL-supplied value is ignored.
    $attemptReference = $this->validated_attempt_reference(
      $this->attempt_reference_from_purchase($payment, $invoice),
      $invoice_id
    );

    set_alert( 'success' , _l( 'online_payment_recorded_success'));
    if (total_rows('invoicepaymentrecords', ['invoiceid' => $invoice_id, 'transactionid' => $payment['id']]) == 0) {

      $this->load->model('chip/chip_model');

      if ($this->chip_model->insert($payment)) {
        $this->chip_gateway->addPayment([
            'amount'        => $payment['payment']['amount'] / 100,
            'invoiceid'     => $invoice_id,
            'paymentmethod' => strtoupper($payment['transaction_data']['payment_method']),
            'transactionid' => $payment['id'],
            'payment_attempt_reference' => $attemptReference,
        ]);
      }
    }
  }

  /**
   * Read the raw webhook request body. Separated so the proof harness can
   * drive webhook() without a real HTTP request (php://input is empty in CLI).
   */
  protected function raw_webhook_payload()
  {
    return file_get_contents('php://input');
  }

  /**
   * Terminate a rejected webhook request. Separated so the proof harness can
   * assert rejections without killing the test process.
   */
  protected function fail_webhook($message, $status = null, $reason = '')
  {
    if ($status !== null) {
      header($reason, true, $status);
    }

    die($message);
  }

  /**
   * Validate the invoice id/hash pair from a gateway callback URL.
   *
   * Perfex's check_invoice_restrictions() also redirects guests to login when
   * "view invoice only logged in" is enabled, which would break server-to-
   * server CHIP webhooks. The signed payload is the authentication; the hash
   * still binds this callback to one invoice.
   *
   * @return object Invoice row.
   */
  protected function get_callback_invoice($invoice_id, $invoice_hash) {
    $this->db->where('id', $invoice_id);
    $invoice = $this->db->get(db_prefix() . 'invoices')->row();

    if (!$invoice || !is_string($invoice->hash) || !is_string($invoice_hash) || !hash_equals($invoice->hash, $invoice_hash)) {
      show_404();
    }

    return $invoice;
  }

  /**
   * Extract this purchase's attempt reference from its trusted CHIP
   * success_callback.
   *
   * process_payment() builds success_callback as
   *   .../chip/chip/webhook/{invoice_id}/{invoice_hash}/{attempt_reference}
   * or .../gateways/chip/webhook/{invoice_id}/{invoice_hash}/{attempt_reference}.
   * Both the signed webhook payload and get_payment() return that original
   * URL on the purchase. The callback must match the current invoice id and
   * hash, so a purchase for another invoice cannot contribute its attempt.
   *
   * @return string|null Attempt reference, or null when absent/unrelated.
   */
  protected function attempt_reference_from_purchase($payment, $invoice)
  {
    if (!is_array($payment) || empty($payment['success_callback']) || !is_string($payment['success_callback'])) {
      return null;
    }

    $path = parse_url($payment['success_callback'], PHP_URL_PATH);
    if (!is_string($path) || $path === '') {
      return null;
    }

    $segments = explode('/', trim($path, '/'));
    $count    = count($segments);

    if ($count < 4) {
      return null;
    }

    // ... / webhook / invoice_id / invoice_hash / attempt_reference
    $reference          = rawurldecode($segments[$count - 1]);
    $hash               = $segments[$count - 2];
    $callbackInvoiceId  = $segments[$count - 3];
    $endpoint           = $segments[$count - 4];

    if ($endpoint !== 'webhook') {
      return null;
    }

    if ((string) $callbackInvoiceId !== (string) $invoice->id) {
      return null;
    }

    if (!isset($invoice->hash) || !is_string($invoice->hash) || !hash_equals($invoice->hash, $hash)) {
      return null;
    }

    if ($reference === '') {
      return null;
    }

    return $reference;
  }

  /**
   * Only use an attempt reference that belongs to this invoice and gateway.
   *
   * App_gateway::addPayment() trusts the reference to subtract its fee and
   * delete the payment_attempts row. An unbound value would let a caller
   * consume or re-price another invoice's attempt.
   *
   * @return string|null Reference when it belongs to the invoice, else null.
   */
  protected function validated_attempt_reference($attemptReference, $invoice_id) {
    if (!is_string($attemptReference) || $attemptReference === '') {
      return null;
    }

    $this->load->model('payment_attempts_model');
    $attempt = $this->payment_attempts_model->getByReference($attemptReference, 'chip');

    if (!$attempt || (int) $attempt->invoice_id !== (int) $invoice_id) {
      return null;
    }

    return $attemptReference;
  }
}
