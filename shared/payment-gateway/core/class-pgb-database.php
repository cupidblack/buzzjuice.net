<?php
if (!defined('ABSPATH')) {
    exit;
}

final class BZJ_PGB_Database {
    private $logger;
    private $table;
    private $db;
    private static $schema_checked = false;

    public function __construct(BZJ_PGB_Logger $logger) {
        $this->logger = $logger;
        $this->table = BZJ_PGB_Config::streams_table();
    }

    public function table_name() {
        return $this->table;
    }

    public function connection() {
        if ($this->db instanceof mysqli && $this->db->ping()) {
            return $this->db;
        }
        if (!function_exists('get_wowonder_db')) {
            require_once ABSPATH . 'shared/db_helpers.php';
        }
        $this->db = get_wowonder_db();
        if (!($this->db instanceof mysqli)) {
            throw new RuntimeException('WoWonder database connection is unavailable.');
        }
        return $this->db;
    }

    public function ensure_integrity($force = false) {
        if (self::$schema_checked && !$force) {
            return true;
        }
        $db = $this->connection();
        bzj_pgb_ensure_streams_table($db, $this->table, function($event, $ctx) {
            $this->logger->log($event, $ctx);
        });
        self::$schema_checked = true;
        $this->logger->log('schema_integrity_ok', array('table' => $this->table));
        return true;
    }

    public function get_by_request($requestId) {
        $db = $this->connection();
        $stmt = $db->prepare("SELECT * FROM `{$this->table}` WHERE request_id=? LIMIT 1");
        if (!$stmt) {
            throw new RuntimeException('Unable to prepare bridge intent lookup: ' . $db->error);
        }
        $stmt->bind_param('s', $requestId);
        if (!$stmt->execute()) {
            $error = $stmt->error;
            $stmt->close();
            throw new RuntimeException('Unable to execute bridge intent lookup: ' . $error);
        }
        $result = $stmt->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        if ($result) {
            $result->free();
        }
        $stmt->close();
        return $row ?: null;
    }

    public function get_by_id($id) {
        $db = $this->connection();
        $stmt = $db->prepare("SELECT * FROM `{$this->table}` WHERE id=? LIMIT 1");
        if (!$stmt) {
            throw new RuntimeException('Unable to prepare bridge id lookup: ' . $db->error);
        }
        $id = (int) $id;
        $stmt->bind_param('i', $id);
        if (!$stmt->execute()) {
            $error = $stmt->error;
            $stmt->close();
            throw new RuntimeException('Unable to execute bridge id lookup: ' . $error);
        }
        $result = $stmt->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        if ($result) {
            $result->free();
        }
        $stmt->close();
        return $row ?: null;
    }

    public function insert_intent(array $data) {
        $db = $this->connection();
        $columns = array(
            'request_id','token_hash','signature_hash','wp_user_id','wo_user_id','transaction_kind',
            'product_id','variation_id','product_name','quantity','source_unit_price','source_total',
            'source_currency','product_owner_id','wow_post_id','qdw_order_id','address_id',
            'status','payment_status','fulfillment_status','attempts','payload_json','expires_at','created_at','updated_at'
        );
        $values = array();
        foreach ($columns as $column) {
            $values[$column] = array_key_exists($column, $data) ? $data[$column] : null;
        }

        $sql = "INSERT INTO `{$this->table}` (`" . implode('`,`', $columns) . "`) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)";
        $stmt = $db->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('Unable to prepare bridge intent insert: ' . $db->error);
        }

        $types = 'sssiisii sidddsiiisssiissss';
        $types = preg_replace('/\s+/', '', $types);
        $types .= ''; // keep explicit construction below for readability/compatibility
        $bindTypes = 'sssiisiisiddsiisisssissss';
        $bindValues = array(
            $values['request_id'], $values['token_hash'], $values['signature_hash'],
            (int)$values['wp_user_id'], (int)$values['wo_user_id'], $values['transaction_kind'],
            $values['product_id'] !== null ? (int)$values['product_id'] : null,
            $values['variation_id'] !== null ? (int)$values['variation_id'] : null,
            $values['product_name'], (int)$values['quantity'], (float)$values['source_unit_price'], (float)$values['source_total'],
            $values['source_currency'],
            $values['product_owner_id'] !== null ? (int)$values['product_owner_id'] : null,
            $values['wow_post_id'] !== null ? (int)$values['wow_post_id'] : null,
            $values['qdw_order_id'], $values['address_id'] !== null ? (int)$values['address_id'] : null,
            $values['status'], $values['payment_status'], $values['fulfillment_status'], (int)$values['attempts'],
            $values['payload_json'], $values['expires_at'], $values['created_at'], $values['updated_at'],
        );
        $refs = array();
        foreach ($bindValues as $index => $value) {
            $refs[$index] = &$bindValues[$index];
        }
        array_unshift($refs, $bindTypes);
        call_user_func_array(array($stmt, 'bind_param'), $refs);

        if (!$stmt->execute()) {
            $error = $stmt->error;
            $stmt->close();
            throw new RuntimeException('Unable to insert bridge intent: ' . $error);
        }
        $id = $stmt->insert_id;
        $stmt->close();
        return (int) $id;
    }

    public function update_intent($requestId, array $fields) {
        $allowed = array(
            'target_currency','target_total','woo_order_id','woo_subscription_id','checkout_url','status',
            'payment_status','fulfillment_status','attempts','last_error','streams_fulfilled_at',
            'affiliate_fulfilled_at','jewel_fulfilled_at','updated_at'
        );
        $set = array();
        $values = array();
        $types = '';
        foreach ($fields as $key => $value) {
            if (!in_array($key, $allowed, true)) {
                continue;
            }
            $set[] = "`{$key}`=?";
            $values[] = $value;
            if (in_array($key, array('target_total'), true)) {
                $types .= 'd';
                $values[count($values) - 1] = (float) $value;
            } elseif (in_array($key, array('woo_order_id','woo_subscription_id','attempts'), true)) {
                $types .= 'i';
                $values[count($values) - 1] = $value === null ? null : (int) $value;
            } else {
                $types .= 's';
            }
        }
        if (!$set) {
            return true;
        }
        $db = $this->connection();
        $sql = "UPDATE `{$this->table}` SET " . implode(',', $set) . " WHERE request_id=? LIMIT 1";
        $stmt = $db->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('Unable to prepare bridge intent update: ' . $db->error);
        }
        $values[] = $requestId;
        $types .= 's';
        $refs = array();
        foreach ($values as $index => $value) {
            $refs[$index] = &$values[$index];
        }
        array_unshift($refs, $types);
        call_user_func_array(array($stmt, 'bind_param'), $refs);
        if (!$stmt->execute()) {
            $error = $stmt->error;
            $stmt->close();
            throw new RuntimeException('Unable to update bridge intent: ' . $error);
        }
        $stmt->close();
        return true;
    }

    public function acquire_lock($requestId) {
        $db = $this->connection();
        $lockName = 'bzj_pgb:' . hash('sha256', (string) $requestId);
        $stmt = $db->prepare('SELECT GET_LOCK(?, 2) AS acquired');
        if (!$stmt) {
            throw new RuntimeException('Unable to prepare bridge lock query: ' . $db->error);
        }
        $stmt->bind_param('s', $lockName);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        if ($result) $result->free();
        $stmt->close();
        return !empty($row['acquired']);
    }

    public function release_lock($requestId) {
        $db = $this->connection();
        $lockName = 'bzj_pgb:' . hash('sha256', (string) $requestId);
        $stmt = $db->prepare('SELECT RELEASE_LOCK(?)');
        if ($stmt) {
            $stmt->bind_param('s', $lockName);
            $stmt->execute();
            $stmt->close();
        }
    }

    public function increment_attempts($requestId) {
        $db = $this->connection();
        $stmt = $db->prepare("UPDATE `{$this->table}` SET attempts=attempts+1, updated_at=UTC_TIMESTAMP() WHERE request_id=? LIMIT 1");
        if (!$stmt) {
            throw new RuntimeException('Unable to prepare bridge attempt increment: ' . $db->error);
        }
        $stmt->bind_param('s', $requestId);
        if (!$stmt->execute()) {
            $error = $stmt->error;
            $stmt->close();
            throw new RuntimeException('Unable to increment bridge attempts: ' . $error);
        }
        $stmt->close();
    }

    public function find_pending_retry_rows($limit = 20) {
        $db = $this->connection();
        $limit = max(1, min(100, (int) $limit));
        $sql = "SELECT * FROM `{$this->table}` WHERE fulfillment_status IN ('pending','failed','processing') AND woo_order_id IS NOT NULL AND attempts < " . (int) BZJ_PGB_Config::get('retry_max_attempts', 10) . " AND (updated_at < UTC_TIMESTAMP() - INTERVAL 1 MINUTE OR status='processing') ORDER BY id ASC LIMIT {$limit}";
        $result = $db->query($sql);
        $rows = array();
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $rows[] = $row;
            }
            $result->free();
        }
        return $rows;
    }
}
