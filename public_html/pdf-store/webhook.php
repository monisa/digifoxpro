<?php
// Digifox PDF Store: Razorpay webhook (optional but recommended).
// If a customer pays and then closes the page before it finishes, Razorpay still calls this,
// so the sale is recorded, info@ is told, and the customer gets their email (if they ticked it).
// Set up in Razorpay Dashboard → Accounts & Settings → Webhooks:
//   URL https://digifoxprosolutions.com/pdf-store/webhook.php, event "order.paid",
//   and the same secret as line 3 of ~/.digifox-razorpay (repository secret RAZORPAY_WEBHOOK_SECRET).
require __DIR__ . '/lib.php';

$k = razorpay_keys();
$raw = (string)file_get_contents('php://input', false, null, 0, 200000);
$sig = (string)($_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '');
if (!$k || $k['webhook'] === '' || !hash_equals(hash_hmac('sha256', $raw, $k['webhook']), $sig)) json_out(['ok' => false], 403);

$ev = json_decode($raw, true);
if (($ev['event'] ?? '') === 'order.paid') {
    $order   = $ev['payload']['order']['entity'] ?? null;
    $payment = $ev['payload']['payment']['entity'] ?? null;
    if (is_array($order) && is_array($payment) && ($order['status'] ?? '') === 'paid') complete_order($order, (string)$payment['id']);
}
json_out(['ok' => true]);
