<?php
if (!defined('ABSPATH')) {
    exit;
}

final class BZJ_PGB_Logger {
    private $component;
    private $enabled;
    private $directory;
    private $maxBytes = 5242880;

    public function __construct($component) {
        $this->component = preg_replace('/[^A-Za-z0-9_\-\.]/', '-', basename((string) $component));
        $this->enabled = (bool) BZJ_PGB_Config::get('debug_logging', false);
        $this->directory = trailingslashit(BZJ_PGB_Config::path()) . 'log';
    }

    public function is_enabled() {
        return $this->enabled;
    }

    public function set_enabled($enabled) {
        $this->enabled = (bool) $enabled;
    }

    public function log($event, array $context = array(), $force = false) {
        if (!$this->enabled && !$force) {
            return;
        }
        if (!is_dir($this->directory)) {
            wp_mkdir_p($this->directory);
        }
        if (!is_dir($this->directory) || !is_writable($this->directory)) {
            return;
        }

        $context = $this->sanitize_context($context);
        $entry = array(
            'time' => gmdate('c'),
            'component' => $this->component,
            'event' => (string) $event,
            'context' => $context,
        );
        $line = wp_json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
        $file = trailingslashit($this->directory) . $this->component . '.log';

        clearstatcache(true, $file);
        if (file_exists($file) && filesize($file) > $this->maxBytes) {
            @rename($file, $file . '.' . gmdate('YmdHis'));
        }
        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    }

    private function sanitize_context(array $context) {
        $blocked = array('token','sig','signature','secret','api_key','api_secret','consumer_key','consumer_secret','cookie','cookies','auth','authorization','jwt','refresh_token','access_token','php_session_id');
        $out = array();
        foreach ($context as $key => $value) {
            $keyString = strtolower((string) $key);
            $blockedKey = false;
            foreach ($blocked as $needle) {
                if ($keyString === $needle || strpos($keyString, $needle) !== false) {
                    $blockedKey = true;
                    break;
                }
            }
            if ($blockedKey) {
                $out[$key] = '[redacted]';
                continue;
            }
            if (is_scalar($value) || $value === null) {
                $out[$key] = $value;
            } elseif (is_array($value)) {
                $out[$key] = $this->sanitize_context($value);
            } else {
                $out[$key] = gettype($value);
            }
        }
        return $out;
    }
}
