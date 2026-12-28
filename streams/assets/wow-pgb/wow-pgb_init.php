<?php
/**
 * Buzzjuice Payment Gateway Bridge v18.0.0 - Streams entry point.
 *
 * This file intentionally contains no WordPress calls and no HTTP API calls
 * to buzzjuice.net. The browser is redirected to WordPress after a durable
 * payment-intent record has been created.
 */

require_once dirname(__DIR__) . '/init.php';
require_once dirname(__DIR__, 3) . '/shared/payment-gateway/pgb-client-streams.php';

try {
    if (!isset($_POST['payment_type']) && isset($_POST['type'])) {
        $_POST['payment_type'] = $_POST['type'];
    }
    $result = bzj_pgb_streams_make_checkout_handoff();
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($result, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    exit;
} catch (Throwable $e) {
    if (function_exists('bzj_pgb_streams_log')) {
        bzj_pgb_streams_log('handoff_failed', array('error'=>$e->getMessage()));
    }
    http_response_code(500);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(array('status'=>'error','success'=>false,'message'=>'Unable to prepare the payment checkout. Please try again.'), JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    exit;
}
