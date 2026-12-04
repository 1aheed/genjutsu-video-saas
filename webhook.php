<?php
declare(strict_types=1);
require __DIR__ . '/config.php';

// Stripe calls this URL after a payment. No session, no CSRF: the signature is the proof.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit('POST only');
}
$payload = (string) file_get_contents('php://input');
$sig     = (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '');

if (strlen($payload) > 1_000_000 || !stripe_verify_signature($payload, $sig, setting('stripe_webhook_secret'))) {
    http_response_code(400);
    exit('Bad signature');
}
$event = json_decode($payload, true);
$type  = (string) ($event['type'] ?? '');

if (in_array($type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
    $session = $event['data']['object'] ?? [];
    if (is_array($session)) {
        $done = stripe_fulfill($session);
        log_line('stripe webhook ' . $type . ' ' . ($session['id'] ?? '?') . ($done ? ' credited' : ' ignored'));
    }
}
http_response_code(200);
echo 'ok';
