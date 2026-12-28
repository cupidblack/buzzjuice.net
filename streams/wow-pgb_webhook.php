<?php
/**
 * RETIRED: Buzzjuice Payment Gateway Bridge v18.0.0.
 *
 * WooCommerce webhooks must no longer point to this endpoint. Payment
 * fulfillment is now handled inside WordPress by woocommerce_payment_complete
 * with status/cron retry hooks. This endpoint intentionally performs no
 * financial or user-account mutations.
 */
http_response_code(410);
header('Content-Type: application/json; charset=UTF-8');
echo json_encode(array(
    'status' => 'retired',
    'message' => 'Buzzjuice Payment Gateway Bridge webhook endpoint retired. Use the WordPress-local v18 fulfillment hooks.'
));
exit;
