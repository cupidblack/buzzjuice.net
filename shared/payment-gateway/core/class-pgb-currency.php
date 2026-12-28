<?php
if (!defined('ABSPATH')) {
    exit;
}

final class BZJ_PGB_Currency {
    private $logger;

    public function __construct(BZJ_PGB_Logger $logger) {
        $this->logger = $logger;
    }

    public function get_current_currency() {
        if (function_exists('get_woocommerce_currency')) {
            return strtoupper((string) get_woocommerce_currency());
        }
        return strtoupper((string) get_option('woocommerce_currency', 'USD'));
    }

    public function convert($amount, $sourceCurrency, $targetCurrency) {
        $amount = (float) $amount;
        $sourceCurrency = strtoupper((string) $sourceCurrency);
        $targetCurrency = strtoupper((string) $targetCurrency);

        if ($sourceCurrency === '' || $targetCurrency === '') {
            throw new RuntimeException('Currency conversion requires both source and target currencies.');
        }
        if ($sourceCurrency === $targetCurrency || !BZJ_PGB_Config::get('currency_conversion', true)) {
            return $amount;
        }

        $rates = $this->get_woocs_rates();
        if (!isset($rates[$sourceCurrency], $rates[$targetCurrency])) {
            $this->logger->log('currency_rate_missing', array('source_currency' => $sourceCurrency, 'target_currency' => $targetCurrency));
            throw new RuntimeException("WOOCS rate not found for {$sourceCurrency} -> {$targetCurrency}.");
        }
        $sourceRate = (float) $rates[$sourceCurrency];
        $targetRate = (float) $rates[$targetCurrency];
        if ($sourceRate <= 0 || $targetRate <= 0) {
            throw new RuntimeException('WOOCS returned a non-positive exchange rate.');
        }

        $converted = $amount * ($targetRate / $sourceRate);
        $converted = (float) apply_filters('bzj_pgb_convert_amount', $converted, $amount, $sourceCurrency, $targetCurrency, $rates);
        return $converted;
    }

    public function get_woocs_rates() {
        global $WOOCS;
        $raw = null;
        if (is_object($WOOCS) && method_exists($WOOCS, 'get_currencies')) {
            $raw = $WOOCS->get_currencies();
        }
        if (!$raw && function_exists('woocs_get_currencies')) {
            $raw = woocs_get_currencies();
        }

        $rates = array();
        if (!is_array($raw)) {
            return $rates;
        }
        foreach ($raw as $key => $item) {
            if (is_numeric($item)) {
                $rates[strtoupper((string) $key)] = (float) $item;
                continue;
            }
            if (!is_array($item)) {
                continue;
            }
            $code = '';
            foreach (array('name','currency','code','iso') as $codeKey) {
                if (!empty($item[$codeKey])) {
                    $code = strtoupper((string) $item[$codeKey]);
                    break;
                }
            }
            if ($code === '') {
                $code = strtoupper((string) $key);
            }
            foreach (array('rate','rate_float','value') as $rateKey) {
                if (isset($item[$rateKey]) && is_numeric($item[$rateKey])) {
                    $rates[$code] = (float) $item[$rateKey];
                    break;
                }
            }
        }
        return $rates;
    }
}
