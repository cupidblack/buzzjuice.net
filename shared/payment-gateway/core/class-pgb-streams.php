<?php
if (!defined('ABSPATH')) {
    exit;
}

final class BZJ_PGB_Streams {
    private $logger;
    private $database;

    public function __construct(BZJ_PGB_Logger $logger, BZJ_PGB_Database $database) {
        $this->logger = $logger;
        $this->database = $database;
    }

    public function fulfill($row, WC_Order $order) {
        if (!empty($row['streams_fulfilled_at']) && $row['streams_fulfilled_at'] !== '0000-00-00 00:00:00') {
            return true;
        }
        $db = $this->database->connection();
        $userId = (int) $row['wo_user_id'];
        if ($userId <= 0) {
            throw new RuntimeException('Missing WoWonder user ID in payment intent.');
        }

        $db->begin_transaction();
        try {
            $this->update_payment_transaction($db, $row, $order);
            $kind = strtoupper((string) $row['transaction_kind']);
            switch ($kind) {
                case 'PRO':
                    $this->fulfill_pro($db, $row, $order);
                    break;
                case 'WALLET':
                    $this->fulfill_wallet($db, $row, $order);
                    break;
                case 'PRODUCT':
                case 'MARKET':
                    $this->fulfill_market_product($db, $row, $order);
                    break;
                case 'DONATE':
                case 'DONATION':
                    $this->logger->log('donation_transaction_marked_paid', array('request_id' => $row['request_id'], 'woo_order_id' => $order->get_id()));
                    break;
                case 'CROWDFUND':
                case 'FUNDING':
                    $this->fulfill_funding($db, $row, $order);
                    break;
                default:
                    $this->logger->log('unknown_transaction_kind', array('request_id' => $row['request_id'], 'transaction_kind' => $kind), true);
                    throw new RuntimeException('Unsupported Buzzjuice transaction kind: ' . $kind);
            }

            $this->database->update_intent($row['request_id'], array(
                'streams_fulfilled_at' => gmdate('Y-m-d H:i:s'),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ));
            $db->commit();
        } catch (Throwable $e) {
            $db->rollback();
            throw $e;
        }

        // WordPress membership-role synchronization is deliberately outside the
        // Streams DB transaction. Financial/account state is already committed.
        if (strtoupper((string)$row['transaction_kind']) === 'PRO') {
            try {
                $this->sync_wp_role((int)$row['wp_user_id'], (int)$row['wow_post_id']);
            } catch (Throwable $e) {
                $this->logger->log('wp_role_sync_failed', array('request_id'=>$row['request_id'],'error'=>$e->getMessage()), true);
            }
        }
        return true;
    }

    private function update_payment_transaction(mysqli $db, array $row, WC_Order $order) {
        if (!$this->table_exists($db, 'Wo_Payment_Transactions')) {
            $this->logger->log('payment_transaction_table_missing', array('request_id' => $row['request_id']));
            return;
        }
        $columns = $this->get_columns($db, 'Wo_Payment_Transactions');
        if (!isset($columns['order_id'])) {
            return;
        }
        $set = array();
        $values = array();
        $types = '';
        if (isset($columns['payment_status'])) { $set[] = 'payment_status=?'; $values[] = 'completed'; $types .= 's'; }
        if (isset($columns['payment_method'])) { $set[] = 'payment_method=?'; $values[] = $order->get_payment_method(); $types .= 's'; }
        if (isset($columns['woo_order_id'])) { $set[] = 'woo_order_id=?'; $values[] = $order->get_id(); $types .= 'i'; }
        if (isset($columns['amount'])) { $set[] = 'amount=?'; $values[] = (float) $row['source_total']; $types .= 'd'; }
        if (isset($columns['transaction_dt'])) { $set[] = 'transaction_dt=NOW()'; }
        if (!$set) return;
        $sql = "UPDATE Wo_Payment_Transactions SET " . implode(', ', $set) . " WHERE order_id=?";
        $values[] = $row['request_id'];
        $types .= 's';
        $this->prepared_exec($db, $sql, $types, $values, 'update_payment_transaction');
    }

    private function fulfill_pro(mysqli $db, array $row, WC_Order $order) {
        if (!$this->table_exists($db, 'Wo_Users')) {
            throw new RuntimeException('Wo_Users table was not found in the configured WoWonder database.');
        }
        $columns = $this->get_columns($db, 'Wo_Users');
        if (!isset($columns['user_id'])) {
            throw new RuntimeException('Wo_Users.user_id was not found.');
        }
        $postId = (int) $row['wow_post_id'];
        if (!in_array($postId, array(1,2,3,4), true)) {
            throw new RuntimeException('Invalid Streams PRO membership type.');
        }
        $set = array();
        $values = array();
        $types = '';
        if (isset($columns['pro_time'])) { $set[] = 'pro_time=?'; $values[] = time(); $types .= 'i'; }
        if (isset($columns['is_pro'])) { $set[] = 'is_pro=?'; $values[] = '1'; $types .= 's'; }
        if (isset($columns['pro_type'])) { $set[] = 'pro_type=?'; $values[] = $postId; $types .= 'i'; }
        if (!$set) throw new RuntimeException('Wo_Users has no PRO membership columns to update.');
        $values[] = (int) $row['wo_user_id'];
        $types .= 'i';
        $this->prepared_exec($db, 'UPDATE Wo_Users SET ' . implode(', ', $set) . ' WHERE user_id=? LIMIT 1', $types, $values, 'fulfill_pro');
        $this->log_activity($db, (int) $row['wo_user_id'], $row, $order);
    }

    private function fulfill_wallet(mysqli $db, array $row, WC_Order $order) {
        $columns = $this->get_columns($db, 'Wo_Users');
        if (!isset($columns['wallet'])) {
            throw new RuntimeException('Wo_Users.wallet was not found.');
        }
        $amount = (float) $row['source_total'];
        $sql = 'UPDATE Wo_Users SET wallet = wallet + ? WHERE user_id=? LIMIT 1';
        $this->prepared_exec($db, $sql, 'di', array($amount, (int) $row['wo_user_id']), 'fulfill_wallet');
    }

    private function fulfill_market_product(mysqli $db, array $row, WC_Order $order) {
        if (!$this->table_exists($db, 'Wo_Purchases') && !$this->table_exists($db, 'Wo_UserOrders')) {
            $this->logger->log('market_tables_missing', array('request_id' => $row['request_id']));
            return;
        }
        $payload = !empty($row['payload_json']) ? json_decode($row['payload_json'], true) : array();
        if (!is_array($payload)) $payload = array();
        $finalPrice = (float) $row['source_total'];
        $price = (float) $row['source_unit_price'];
        $qty = max(1, (int) $row['quantity']);
        $ownerId = (int) ($row['product_owner_id'] ?? 0);
        $productId = (int) ($payload['market_product_id'] ?? ($row['wow_post_id'] ?? 0));
        $commission = (float) ($payload['commission'] ?? 0);
        $addressId = (int) ($row['address_id'] ?? 0);
        $hashId = !empty($row['request_id']) ? $row['request_id'] : hash('sha256', $order->get_id() . '|buzzjuice');
        $data = wp_json_encode(array(
            'woo_order_id' => $order->get_id(),
            'request_id' => $row['request_id'],
            'product_id' => $productId,
            'quantity' => $qty,
            'currency' => $row['source_currency'],
        ));

        try {
            if ($this->table_exists($db, 'Wo_Purchases')) {
                $cols = $this->get_columns($db, 'Wo_Purchases');
                $insertCols = array(); $placeholders = array(); $values = array(); $types = '';
                $candidates = array(
                    'user_id' => array((int)$row['wo_user_id'], 'i'),
                    'order_hash_id' => array($hashId, 's'),
                    'owner_id' => array($ownerId, 'i'),
                    'data' => array($data, 's'),
                    'final_price' => array($finalPrice, 'd'),
                    'commission' => array($commission, 'd'),
                    'price' => array($price, 'd'),
                    'timestamp' => array(time(), 'i'),
                    'time' => array(time(), 'i'),
                );
                foreach ($candidates as $column => $pair) {
                    if (isset($cols[$column])) {
                        $insertCols[] = '`' . $column . '`'; $placeholders[] = '?'; $values[] = $pair[0]; $types .= $pair[1];
                    }
                }
                if ($insertCols) {
                    $already = false;
                    if (isset($cols['order_hash_id'])) {
                        $check = $db->prepare('SELECT 1 FROM Wo_Purchases WHERE order_hash_id=? LIMIT 1');
                        if ($check) { $check->bind_param('s', $hashId); $check->execute(); $r=$check->get_result(); $already=($r && $r->num_rows>0); if($r)$r->free(); $check->close(); }
                    }
                    if (!$already) {
                        $sql = 'INSERT INTO Wo_Purchases (' . implode(',', $insertCols) . ') VALUES (' . implode(',', $placeholders) . ')';
                        $this->prepared_exec($db, $sql, $types, $values, 'insert_purchase');
                    }
                }
            }
            if ($this->table_exists($db, 'Wo_UserOrders')) {
                $cols = $this->get_columns($db, 'Wo_UserOrders');
                $insertCols = array(); $placeholders = array(); $values = array(); $types = '';
                $candidates = array(
                    'hash_id' => array($hashId, 's'),
                    'user_id' => array((int)$row['wo_user_id'], 'i'),
                    'product_owner_id' => array($ownerId, 'i'),
                    'product_id' => array($productId, 'i'),
                    'address_id' => array($addressId, 'i'),
                    'price' => array($price, 'd'),
                    'commission' => array($commission, 'd'),
                    'final_price' => array($finalPrice, 'd'),
                    'units' => array($qty, 'i'),
                    'status' => array('completed', 's'),
                    'time' => array(time(), 'i'),
                );
                foreach ($candidates as $column => $pair) {
                    if (isset($cols[$column])) {
                        $insertCols[] = '`' . $column . '`'; $placeholders[] = '?'; $values[] = $pair[0]; $types .= $pair[1];
                    }
                }
                if ($insertCols) {
                    $already = false;
                    if (isset($cols['hash_id'])) {
                        $check = $db->prepare('SELECT 1 FROM Wo_UserOrders WHERE hash_id=? LIMIT 1');
                        if ($check) { $check->bind_param('s', $hashId); $check->execute(); $r=$check->get_result(); $already=($r && $r->num_rows>0); if($r)$r->free(); $check->close(); }
                    }
                    if (!$already) {
                        $sql = 'INSERT INTO Wo_UserOrders (' . implode(',', $insertCols) . ') VALUES (' . implode(',', $placeholders) . ')';
                        $this->prepared_exec($db, $sql, $types, $values, 'insert_user_order');
                    }
                }
            }
        } catch (Throwable $e) {
            throw $e;
        }
    }

    private function fulfill_funding(mysqli $db, array $row, WC_Order $order) {
        if (!$this->table_exists($db, 'Wo_Funding_Raise')) {
            throw new RuntimeException('Wo_Funding_Raise table was not found.');
        }
        $cols = $this->get_columns($db, 'Wo_Funding_Raise');
        $required = array('funding_id','user_id','amount','time');
        foreach ($required as $column) {
            if (!isset($cols[$column])) {
                throw new RuntimeException("Wo_Funding_Raise.{$column} is missing.");
            }
        }
        $this->prepared_exec(
            $db,
            'INSERT INTO Wo_Funding_Raise (funding_id,user_id,amount,time) VALUES (?,?,?,?)',
            'iidi',
            array((int)$row['wow_post_id'], (int)$row['wo_user_id'], (float)$row['source_total'], time()),
            'fulfill_funding'
        );
    }

    private function sync_wp_role($wpUserId, $membershipType) {
        if (!BZJ_PGB_Config::get('sync_wp_role', false)) {
            return;
        }
        $map = array(
            1 => 'classic_lifestyle',
            2 => 'silver_lifestyle',
            3 => 'rockstar_lifestyle',
            4 => 'premium_lifestyle',
        );
        if (!isset($map[$membershipType])) return;
        $user = new WP_User($wpUserId);
        if (!$user->exists()) return;
        $user->set_role($map[$membershipType]);
    }

    private function log_activity(mysqli $db, $userId, array $row, WC_Order $order) {
        if (!function_exists('bzj_log_activity')) {
            return;
        }
        $labelMap = array(1 => 'Classic Lifestyle', 2 => 'Silver Lifestyle', 3 => 'RockStar Lifestyle', 4 => 'Premium Lifestyle');
        $label = $labelMap[(int)$row['wow_post_id']] ?? 'Lifestyle';
        try {
            bzj_log_activity($userId, $label, $row['request_id'], 'purchase', (float)$row['source_total'], 'Wo_Payment_Transactions');
        } catch (Throwable $e) {
            $this->logger->log('activity_log_failed', array('request_id' => $row['request_id'], 'error' => $e->getMessage()));
        }
    }

    private function table_exists(mysqli $db, $table) {
        $safe = $db->real_escape_string($table);
        $result = $db->query("SHOW TABLES LIKE '{$safe}'");
        $exists = $result && $result->num_rows > 0;
        if ($result) $result->free();
        return $exists;
    }

    private function get_columns(mysqli $db, $table) {
        $columns = array();
        $safe = preg_replace('/[^A-Za-z0-9_]/', '', $table);
        $result = $db->query("SHOW COLUMNS FROM `{$safe}`");
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $columns[$row['Field']] = $row;
            }
            $result->free();
        }
        return $columns;
    }

    private function prepared_exec(mysqli $db, $sql, $types, array $values, $event) {
        $stmt = $db->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException("{$event}: prepare failed: " . $db->error);
        }
        $refs = array();
        foreach ($values as $i => $value) {
            $refs[$i] = &$values[$i];
        }
        array_unshift($refs, $types);
        call_user_func_array(array($stmt, 'bind_param'), $refs);
        if (!$stmt->execute()) {
            $error = $stmt->error;
            $stmt->close();
            throw new RuntimeException("{$event}: execute failed: {$error}");
        }
        $stmt->close();
    }
}
