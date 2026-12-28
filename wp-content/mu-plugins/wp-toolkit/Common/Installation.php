<?php
// Copyright 1999-2026. WebPros International GmbH. All rights reserved.

namespace Webpros\WptkWpPlugin\WpToolkit\Common;

use Webpros\WptkWpPlugin\WpToolkit\Common\Services\ApiTokenParser;

final class Installation
{
    /**
     * @var int|null
     */
    private $installationId;

    /**
     * @var float|null
     */
    private $tokenIssuedAt;

    /**
     * @var string|null
     */
    private $analyticsId;

    /**
     * @var string[]
     */
    private $hiddenFeatures;

    /**
     * @var Installation|null
     */
    private static $instance = null;

    private function __construct()
    {
        try {
            $token = (new ApiTokenParser())->parse(ApiTokenParser::getTokenFromConfig());
            $this->installationId = $token->getInstallationId();
            $this->tokenIssuedAt = $token->getNotBefore();
            $this->analyticsId = $token->getAnalyticsId();
            $this->hiddenFeatures = $token->getHiddenFeatures();
        } catch (\RuntimeException $e) {
            $this->installationId = null;
            $this->tokenIssuedAt = null;
            $this->analyticsId = null;
            $this->hiddenFeatures = [];
            if (\defined('WP_TOOLKIT_API_TOKEN')) {
                error_log($e->getMessage());
            }
        }
    }

    /**
     * @return Installation
     */
    public static function getInstance()
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * @return int|null
     */
    public function getInstallationId()
    {
        return $this->installationId;
    }

    /**
     * @return float|null
     */
    public function getTokenIssuedAt()
    {
        return $this->tokenIssuedAt;
    }

    /**
     * @return string|null
     */
    public function getAnalyticsId()
    {
        return $this->analyticsId;
    }

    /**
     * @return string[]
     */
    public function getHiddenFeatures()
    {
        return $this->hiddenFeatures;
    }
}
