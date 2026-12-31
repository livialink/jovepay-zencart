<?php
/**
 * Receives JOVEpay's signed payment notifications (IPN) and moves orders forward.
 * Belongs in the shop's root folder, next to index.php.
 *
 * @license GPL-2.0-or-later
 */

$loaderPrefix = 'jovepay_ipn';
$current_page_base = 'jovepay_ipn';
require 'includes/application_top.php';

function jovepay_reply($status, $message)
{
  http_response_code($status);
  exit($message);
}

// --- 1. Is it from JOVEpay? ---
$raw_payload = (string) file_get_contents('php://input');
$secret = defined('MODULE_PAYMENT_JOVEPAY_IPN_SECRET') ? trim(MODULE_PAYMENT_JOVEPAY_IPN_SECRET) : '';

// An empty key would let anyone compute a valid signature.
if ($secret === '') {
  jovepay_reply(403, 'IPN secret is not configured');
}
if (!hash_equals(hash_hmac('sha256', $raw_payload, $secret), trim($_SERVER['HTTP_X_JOVEPAY_SIG'] ?? ''))) {
  jovepay_reply(403, 'Invalid signature');
}

$ipn = json_decode($raw_payload, true);
if (!is_array($ipn)) {
  jovepay_reply(400, 'Invalid payload');
}

// --- 2. Is it for one of our orders? ---
if (!preg_match('/^ZEN-(\d+)$/', (string) ($ipn['orderId'] ?? ''), $match)) {
  jovepay_reply(400, 'Invalid orderId');
}
$order_id = (int) $match[1];

$zc_order = $db->Execute('SELECT order_total, orders_status, currency, currency_value, payment_module_code FROM ' . TABLE_ORDERS . ' WHERE orders_id = ' . $order_id . ' LIMIT 1');
if ($zc_order->EOF) {
  jovepay_reply(404, 'Order not found');
}
$zc_order = $zc_order->fields;

// The signature proves who sent the IPN, not that the payment matches the
// order: checkout parameters pass through the customer's browser.
// Zen Cart keeps the total in the shop's default currency.
$total = (float) $currencies->value((float) $zc_order['order_total'], true, $zc_order['currency'], $zc_order['currency_value']);
// The pay page rounds to two decimals, so allow half a cent, up to 1% of the total.
if ($zc_order['payment_module_code'] !== 'jovepay'
    || strtoupper((string) ($ipn['priceCurrency'] ?? '')) !== strtoupper($zc_order['currency'])
    || (float) ($ipn['priceAmount'] ?? 0) + min(0.0051, $total * 0.01) < $total) {
  jovepay_reply(400, 'Payment does not match order');
}

$testnet_mode = defined('MODULE_PAYMENT_JOVEPAY_TESTNET') && MODULE_PAYMENT_JOVEPAY_TESTNET === 'True';
if (filter_var($ipn['isTestnet'] ?? false, FILTER_VALIDATE_BOOLEAN) && !$testnet_mode) {
  jovepay_reply(400, 'Testnet payment refused in mainnet mode');
}

// --- 3. Update the order ---
$payment_id = (string) ($ipn['paymentId'] ?? '');
$received = ($ipn['receivedPayAmount'] ?? 0) . ' ' . ($ipn['payCurrency'] ?? '');
$comments = array(
  'confirming' => 'JOVEpay: payment seen, waiting for confirmation.',
  'finished' => 'JOVEpay: order paid. Received ' . $received . '.',
  'partially_paid' => 'JOVEpay: only part of the payment arrived: ' . $received . ' of ' . ($ipn['payAmount'] ?? 0) . '. The order is not paid.',
  'failed' => 'JOVEpay: the payment failed or was not made in time.',
  'expired' => 'JOVEpay: the payment was not made in time.',
);
$payment_status = (string) ($ipn['paymentStatus'] ?? '');
if (!isset($comments[$payment_status])) {
  jovepay_reply(200, 'OK');
}
$comment = $comments[$payment_status] . ' Payment ID: ' . $payment_id;

// JOVEpay repeats a notification when it misses our answer.
$sql = 'SELECT orders_status_history_id FROM ' . TABLE_ORDERS_STATUS_HISTORY . ' WHERE orders_id = ' . $order_id . ' AND comments = :comment LIMIT 1';
if (!$db->Execute($db->bindVars($sql, ':comment', $comment, 'string'))->EOF) {
  jovepay_reply(200, 'OK');
}

$new_status = (int) $zc_order['orders_status'];
if ($payment_status === 'finished') {
  // Move the order only from the status it was created with: the shop may have
  // cancelled or shipped it since.
  $first = $db->Execute('SELECT orders_status_id FROM ' . TABLE_ORDERS_STATUS_HISTORY . ' WHERE orders_id = ' . $order_id . ' ORDER BY orders_status_history_id LIMIT 1');
  if ($first->EOF || (int) $first->fields['orders_status_id'] === $new_status) {
    $new_status = defined('MODULE_PAYMENT_JOVEPAY_ORDER_FINISHED_STATUS_ID') ? (int) MODULE_PAYMENT_JOVEPAY_ORDER_FINISHED_STATUS_ID : 2;
  }
}

$db->Execute('UPDATE ' . TABLE_ORDERS . ' SET orders_status = ' . $new_status . ', last_modified = now() WHERE orders_id = ' . $order_id);
$sql = 'INSERT INTO ' . TABLE_ORDERS_STATUS_HISTORY . ' (orders_id, orders_status_id, date_added, customer_notified, comments) VALUES (' . $order_id . ', ' . $new_status . ', now(), 0, :comment)';
$db->Execute($db->bindVars($sql, ':comment', $comment, 'string'));

jovepay_reply(200, 'OK');
