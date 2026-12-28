<?php
/**
 * Buzzjuice Payment Gateway Bridge client for WoWonder/Streams.
 *
 * No WordPress bootstrap. No WordPress functions. No cURL to buzzjuice.net.
 */

defined('WO_PGB_CLIENT_STREAMS') || define('WO_PGB_CLIENT_STREAMS', true);

require_once dirname(__FILE__) . '/pgb-client.php';
require_once dirname(__DIR__) . '/db_helpers.php';

if (!function_exists('bzj_pgb_streams_log')) {
    function bzj_pgb_streams_log($event, array $context = array()) {
        global $wo;
        $configured = isset($wo['config']['wow_pgb_debug']) ? $wo['config']['wow_pgb_debug'] : null;
        if ($configured !== null) {
            $enabled = in_array(strtolower((string)$configured), array('1','true','yes','on'), true);
        } else {
            $env = getenv('BZJ_PGB_STREAMS_DEBUG');
            $enabled = ($env !== false && in_array(strtolower((string)$env), array('1','true','yes','on'), true));
        }
        if (!$enabled) {
            return;
        }
        $dir = dirname(__DIR__) . '/payment-gateway/log';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        if (!is_dir($dir) || !is_writable($dir)) return;
        $entry = array('time'=>gmdate('c'),'component'=>'pgb-client-streams','event'=>(string)$event,'context'=>bzj_pgb_streams_sanitize_log($context));
        @file_put_contents($dir . '/pgb-client-streams.log', json_encode($entry, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND|LOCK_EX);
    }
}

if (!function_exists('bzj_pgb_streams_sanitize_log')) {
    function bzj_pgb_streams_sanitize_log(array $context) {
        $blocked = array('token','sig','secret','api_key','api_secret','cookie','password');
        $out = array();
        foreach ($context as $k=>$v) {
            if (in_array(strtolower((string)$k), $blocked, true)) $out[$k]='[redacted]';
            elseif (is_scalar($v) || $v === null) $out[$k]=$v;
        }
        return $out;
    }
}

if (!function_exists('bzj_pgb_streams_db')) {
    function bzj_pgb_streams_db() {
        global $sqlConnect;
        if ($sqlConnect instanceof mysqli) return $sqlConnect;
        if (function_exists('get_wowonder_db')) return get_wowonder_db();
        throw new RuntimeException('WoWonder database connection is unavailable.');
    }
}

if (!function_exists('bzj_pgb_streams_config')) {
    function bzj_pgb_streams_config($key, $default = '') {
        global $wo;
        if (isset($wo['config'][$key]) && $wo['config'][$key] !== '') return $wo['config'][$key];
        return $default;
    }
}

if (!function_exists('bzj_pgb_streams_request_id')) {
    function bzj_pgb_streams_request_id() {
        return gmdate('YmdHis') . '-' . bin2hex(random_bytes(10));
    }
}

if (!function_exists('bzj_pgb_streams_get_wp_user_id')) {
    function bzj_pgb_streams_get_wp_user_id($woUserId, $email = '') {
        $woUserId = (int)$woUserId;
        if ($woUserId <= 0) return 0;
        try {
            $wpDb = get_wp_db_conn();
            $prefix = getenv('WP_DB_PREFIX');
            if ($prefix === false || $prefix === '') {
                $prefix = 'wp_';
            }
            $prefix = preg_replace('/[^A-Za-z0-9_]/', '', (string)$prefix);
            if ($prefix === '') $prefix = 'wp_';
            $userMetaTable = $prefix . 'usermeta';
            $usersTable = $prefix . 'users';
            $stmt = $wpDb->prepare("SELECT user_id FROM `{$userMetaTable}` WHERE meta_key IN ('wo_user_id','ww_user_id') AND meta_value=? ORDER BY umeta_id DESC LIMIT 1");
            if ($stmt) {
                $value = (string)$woUserId;
                $stmt->bind_param('s', $value);
                if ($stmt->execute()) {
                    $result = $stmt->get_result();
                    $row = $result ? $result->fetch_assoc() : null;
                    if ($result) $result->free();
                    $stmt->close();
                    if ($row && !empty($row['user_id'])) return (int)$row['user_id'];
                } else {
                    $stmt->close();
                }
            }
            if ($email !== '') {
                $stmt = $wpDb->prepare("SELECT ID FROM `{$usersTable}` WHERE user_email=? LIMIT 1");
                if ($stmt) {
                    $stmt->bind_param('s', $email);
                    if ($stmt->execute()) {
                        $result = $stmt->get_result();
                        $row = $result ? $result->fetch_assoc() : null;
                        if ($result) $result->free();
                        $stmt->close();
                        if ($row && !empty($row['ID'])) return (int)$row['ID'];
                    } else $stmt->close();
                }
            }
        } catch (Throwable $e) {
            bzj_pgb_streams_log('wp_user_lookup_failed', array('wo_user_id'=>$woUserId,'error'=>$e->getMessage()));
        }
        return 0;
    }
}

if (!function_exists('bzj_pgb_streams_get_user')) {
    function bzj_pgb_streams_get_user($woUserId) {
        global $sqlConnect;
        $db = bzj_pgb_streams_db();
        $stmt = $db->prepare('SELECT user_id, username, name, email FROM Wo_Users WHERE user_id=? LIMIT 1');
        if (!$stmt) throw new RuntimeException('Wo_Users lookup failed: ' . $db->error);
        $woUserId = (int)$woUserId;
        $stmt->bind_param('i', $woUserId);
        if (!$stmt->execute()) { $error=$stmt->error; $stmt->close(); throw new RuntimeException('Wo_Users lookup failed: '.$error); }
        $result=$stmt->get_result();
        $row=$result ? $result->fetch_assoc() : null;
        if ($result) $result->free();
        $stmt->close();
        return $row ?: null;
    }
}

if (!function_exists('bzj_pgb_streams_pick_numeric')) {
    function bzj_pgb_streams_pick_numeric(array $source, array $keys) {
        foreach ($keys as $key) {
            if (isset($source[$key]) && is_numeric($source[$key]) && (int)$source[$key] > 0) return (int)$source[$key];
        }
        return 0;
    }
}

if (!function_exists('bzj_pgb_streams_kind')) {
    function bzj_pgb_streams_kind(array $post) {
        $kind = strtoupper(trim((string)($post['transaction_kind'] ?? $post['payment_kind'] ?? $post['kind'] ?? '')));
        $aliases = array('WOW_PAYMENT'=>'PRO','PRO_PACKAGE'=>'PRO','PRO'=>'PRO','WALLET'=>'WALLET','WALLET_TOPUP'=>'WALLET','DONATION'=>'DONATE','DONATE'=>'DONATE','CROWDFUND'=>'CROWDFUND','WOW_CROWDFUND'=>'CROWDFUND','FUNDING'=>'CROWDFUND','DONATE'=>'DONATE','WOW_DONATE'=>'DONATE','PRODUCT'=>'PRODUCT','MARKET'=>'PRODUCT','WOW_MARKET'=>'PRODUCT','MARKET_PRODUCT'=>'PRODUCT');
        return $aliases[$kind] ?? $kind;
    }
}

if (!function_exists('bzj_pgb_streams_resolve_product')) {
    function bzj_pgb_streams_resolve_product(array $post, $kind, $wowPostId) {
        global $wo;
        $configured = 0;
        if ($kind === 'PRO') {
            $map = array(
                1 => 'wow_pro_package_id',
                2 => 'wow_pro_package_id_2',
                3 => 'wow_pro_package_id_3',
                4 => 'wow_pro_package_id_4',
            );
            $configured = isset($map[$wowPostId]) ? bzj_pgb_streams_pick_numeric($wo['config'] ?? array(), array($map[$wowPostId])) : 0;
        } elseif ($kind === 'WALLET') {
            $configured = bzj_pgb_streams_pick_numeric($wo['config'] ?? array(), array('wow_wallet_topup_id'));
        } elseif ($kind === 'CROWDFUND') {
            $configured = bzj_pgb_streams_pick_numeric($wo['config'] ?? array(), array('wow_crowdfund_id'));
        } else {
            $configured = bzj_pgb_streams_pick_numeric($post, array('woo_product_id','product_id','wow_product_id','wow_market_product_id','wow_market_id'));
            if ($configured <= 0) {
                $configured = bzj_pgb_streams_pick_numeric($wo['config'] ?? array(), array('wow_market_id'));
            }
        }
        if ($configured <= 0) {
            $configured = bzj_pgb_streams_pick_numeric($post, array('wow_woo_product_id','woo_product_id','product_id'));
        }
        return $configured;
    }
}

if (!function_exists('bzj_pgb_streams_insert_intent')) {
    function bzj_pgb_streams_insert_intent(array $intent) {
        $db = bzj_pgb_streams_db();
        $table = 'Wo_BZJ_PGB_Orders';
        bzj_pgb_ensure_streams_table($db, $table, function($event,$ctx){ bzj_pgb_streams_log($event,$ctx); });

        $columns = array('request_id','token_hash','signature_hash','wp_user_id','wo_user_id','transaction_kind','product_id','variation_id','product_name','quantity','source_unit_price','source_total','source_currency','product_owner_id','wow_post_id','qdw_order_id','address_id','status','payment_status','fulfillment_status','attempts','payload_json','expires_at','created_at','updated_at');
        $sql = "INSERT INTO `{$table}` (`" . implode('`,`',$columns) . "`) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)";
        $stmt = $db->prepare($sql);
        if (!$stmt) throw new RuntimeException('Payment intent insert prepare failed: ' . $db->error);
        $values = array(
            $intent['request_id'],$intent['token_hash'],$intent['signature_hash'],(int)$intent['wp_user_id'],(int)$intent['wo_user_id'],$intent['transaction_kind'],
            $intent['product_id'] !== null ? (int)$intent['product_id'] : null,
            $intent['variation_id'] !== null ? (int)$intent['variation_id'] : null,
            $intent['product_name'],(int)$intent['quantity'],(float)$intent['source_unit_price'],(float)$intent['source_total'],$intent['source_currency'],
            $intent['product_owner_id'] !== null ? (int)$intent['product_owner_id'] : null,
            $intent['wow_post_id'] !== null ? (int)$intent['wow_post_id'] : null,
            $intent['qdw_order_id'], $intent['address_id'] !== null ? (int)$intent['address_id'] : null,
            'pending','pending','pending',0,$intent['payload_json'],$intent['expires_at'],$intent['created_at'],$intent['updated_at']
        );
        $types='sssiisiisiddsiisisssissss';
        $refs=array(); foreach($values as $i=>$v){$refs[$i]=&$values[$i];} array_unshift($refs,$types); call_user_func_array(array($stmt,'bind_param'),$refs);
        if (!$stmt->execute()) { $error=$stmt->error; $stmt->close(); throw new RuntimeException('Payment intent insert failed: '.$error); }
        $id=$stmt->insert_id; $stmt->close(); return (int)$id;
    }
}

if (!function_exists('bzj_pgb_streams_make_checkout_handoff')) {
    function bzj_pgb_streams_make_checkout_handoff() {
        global $wo, $sqlConnect;
        $db = bzj_pgb_streams_db();
        $woUserId = !empty($wo['user']['user_id']) ? (int)$wo['user']['user_id'] : (int)($_SESSION['user_id'] ?? 0);
        if ($woUserId <= 0) throw new RuntimeException('Unable to determine the logged-in WoWonder user.');
        $user = bzj_pgb_streams_get_user($woUserId);
        if (!$user) throw new RuntimeException('WoWonder user record could not be found.');
        $wpUserId = bzj_pgb_streams_get_wp_user_id($woUserId, (string)$user['email']);
        if ($wpUserId <= 0) throw new RuntimeException('Unable to map the Streams user to a WordPress user.');

        $post = $_POST;
        $kind = bzj_pgb_streams_kind($post);
        $wowPostId = bzj_pgb_streams_pick_numeric($post, array('wow_post_id','qdw_membershipType','pro_type','pro_type_id','membership_type'));
        $productId = bzj_pgb_streams_resolve_product($post, $kind, $wowPostId);
        $variationId = bzj_pgb_streams_pick_numeric($post, array('variation_id','woo_variation_id','variation','pro_variation_id'));
        $quantity = max(1, bzj_pgb_streams_pick_numeric($post, array('quantity','units')) ?: 1);
        $unitPrice = (float)($post['product_price'] ?? $post['price'] ?? $post['amount'] ?? 0);
        $total = (float)($post['amount'] ?? $post['final_price'] ?? $post['total'] ?? 0);
        if ($unitPrice <= 0 && $total > 0) $unitPrice = $total / $quantity;
        if ($total <= 0 && $unitPrice > 0) $total = $unitPrice * $quantity;
        if ($total <= 0) throw new RuntimeException('Payment amount must be greater than zero.');

        $currency = bzj_pgb_normalize_currency($post['currency'] ?? $post['currency_code'] ?? $post['wow_currency_code'] ?? bzj_pgb_streams_config('currency','USD'));
        if ($currency === '') throw new RuntimeException('Payment currency is missing.');
        $storeUrl = trim((string)bzj_pgb_streams_config('wow_store_url',''));
        if ($storeUrl === '') throw new RuntimeException('WooCommerce store URL is not configured in Streams payment settings.');
        $secret = getenv('BZJ_PGB_HANDOFF_SECRET');
        if ($secret === false || trim((string)$secret) === '') throw new RuntimeException('BZJ_PGB_HANDOFF_SECRET is missing from the environment.');

        $requestId = bzj_pgb_streams_request_id();
        $token = bzj_pgb_random_token(32);
        $sig = bzj_pgb_sign_handoff($requestId, $token, $secret);
        $now = gmdate('Y-m-d H:i:s');
        $ttl = max(60, min(7200, (int)(getenv('BZJ_PGB_HANDOFF_TTL') ?: 900)));
        $expires = gmdate('Y-m-d H:i:s', time()+$ttl);
        $productName = trim((string)($post['product_name'] ?? $post['name'] ?? $post['pro_name'] ?? ''));
        $ownerId = bzj_pgb_streams_pick_numeric($post, array('product_owner_id','owner_id','user_id_owner'));
        $qdwOrderId = isset($post['qdw_order_id']) ? bzj_pgb_normalize_string($post['qdw_order_id'],128) : null;
        $addressId = bzj_pgb_streams_pick_numeric($post, array('address_id','shipping_address_id')) ?: null;

        $safePayload = array(
            'billing' => array(
                'first_name' => bzj_pgb_normalize_string($post['billing_first_name'] ?? $user['name'] ?? '',100),
                'last_name' => bzj_pgb_normalize_string($post['billing_last_name'] ?? '',100),
                'email' => bzj_pgb_normalize_string($post['billing_email'] ?? $user['email'] ?? '',190),
                'phone' => bzj_pgb_normalize_string($post['billing_phone'] ?? '',50),
                'address_1' => bzj_pgb_normalize_string($post['billing_address_1'] ?? '',190),
                'address_2' => bzj_pgb_normalize_string($post['billing_address_2'] ?? '',190),
                'city' => bzj_pgb_normalize_string($post['billing_city'] ?? '',100),
                'state' => bzj_pgb_normalize_string($post['billing_state'] ?? '',100),
                'postcode' => bzj_pgb_normalize_string($post['billing_postcode'] ?? '',40),
                'country' => bzj_pgb_normalize_string($post['billing_country'] ?? '',10),
            ),
            'market_product_id' => bzj_pgb_streams_pick_numeric($post, array('market_product_id','wow_market_id','wow_product_id')),
            'commission' => isset($post['commission']) && is_numeric($post['commission']) ? (float)$post['commission'] : 0,
            'source' => 'streams',
        );
        $payloadJson = json_encode($safePayload, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);

        $intent = array(
            'request_id'=>$requestId,
            'token_hash'=>bzj_pgb_hash_token($token),
            'signature_hash'=>hash('sha256',$sig),
            'wp_user_id'=>$wpUserId,
            'wo_user_id'=>$woUserId,
            'transaction_kind'=>$kind,
            'product_id'=>$productId ?: null,
            'variation_id'=>$variationId ?: null,
            'product_name'=>$productName !== '' ? $productName : null,
            'quantity'=>$quantity,
            'source_unit_price'=>$unitPrice,
            'source_total'=>$total,
            'source_currency'=>$currency,
            'product_owner_id'=>$ownerId ?: null,
            'wow_post_id'=>$wowPostId ?: null,
            'qdw_order_id'=>$qdwOrderId,
            'address_id'=>$addressId,
            'payload_json'=>$payloadJson,
            'expires_at'=>$expires,
            'created_at'=>$now,
            'updated_at'=>$now,
        );
        bzj_pgb_streams_insert_intent($intent);

        // Keep WoWonder's payment transaction ledger pending until WooCommerce confirms payment.
        if (isset($sqlConnect) && $sqlConnect instanceof mysqli) {
            $columns = array();
            $result = $sqlConnect->query("SHOW COLUMNS FROM Wo_Payment_Transactions");
            if ($result) { while($c=$result->fetch_assoc()) $columns[$c['Field']]=true; $result->free(); }
            if (isset($columns['order_id'])) {
                $fields=array('order_id','user_id','amount','payment_status'); $values=array($requestId,$woUserId,$total,'pending'); $types='sids';
                if(isset($columns['payment_type'])){ $fields[]='payment_type'; $values[]='wow_payment'; $types.='s'; }
                if(isset($columns['payment_method'])){ $fields[]='payment_method'; $values[]='woocommerce'; $types.='s'; }
                $sql='INSERT INTO Wo_Payment_Transactions (`'.implode('`,`',$fields).'`) VALUES ('.implode(',',array_fill(0,count($fields),'?')).')';
                $stmt=$sqlConnect->prepare($sql); if($stmt){$refs=array();foreach($values as $i=>$v)$refs[$i]=&$values[$i];array_unshift($refs,$types);call_user_func_array(array($stmt,'bind_param'),$refs);$stmt->execute();$stmt->close();}
            }
        }

        $checkoutUrl = rtrim($storeUrl,'/') . '/?bzj_pgb=checkout&request_id=' . rawurlencode($requestId) . '&token=' . rawurlencode($token) . '&sig=' . rawurlencode($sig);
        bzj_pgb_streams_log('handoff_created',array('request_id'=>$requestId,'wo_user_id'=>$woUserId,'wp_user_id'=>$wpUserId,'transaction_kind'=>$kind,'product_id'=>$productId,'variation_id'=>$variationId,'source_currency'=>$currency,'amount'=>$total));
        return array('status'=>200,'success'=>true,'request_id'=>$requestId,'url'=>$checkoutUrl,'expires_at'=>$expires);
    }
}
