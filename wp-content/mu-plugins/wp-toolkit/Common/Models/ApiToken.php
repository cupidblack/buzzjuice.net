<?php
// Copyright 1999-2026. WebPros International GmbH. All rights reserved.

namespace Webpros\WptkWpPlugin\WpToolkit\Common\Models;

final class ApiToken
{
    /**
     * @var int
     */
    private $installationId;

    /**
     * @var string
     */
    private $apiUrl;

    /**
     * @var ?string
     */
    private $analyticsId;

    /**
     * @var float
     */
    private $notBefore;

    /**
     * @var string[]
     */
    private $hiddenFeatures;

    /**
     * @param int      $installationId
     * @param string   $apiUrl
     * @param ?string  $analyticsId
     * @param float    $notBefore
     * @param string[] $hiddenFeatures
     */
    public function __construct(
        $installationId,
        $apiUrl,
        $analyticsId,
        $notBefore,
        array $hiddenFeatures = []
    ) {
        $this->installationId = $installationId;
        $this->apiUrl = $apiUrl;
        $this->analyticsId = $analyticsId;
        $this->notBefore = $notBefore;
        $this->hiddenFeatures = $hiddenFeatures;
    }

    /**
     * @return int
     */
    public function getInstallationId()
    {
        return $this->installationId;
    }

    /**
     * @return string
     */
    public function getApiUrl()
    {
        return $this->apiUrl;
    }

    /**
     * @return ?string
     */
    public function getAnalyticsId()
    {
        return $this->analyticsId;
    }

    /**
     * @return float
     */
    public function getNotBefore()
    {
        return $this->notBefore;
    }

    /**
     * @return string[]
     */
    public function getHiddenFeatures()
    {
        return $this->hiddenFeatures;
    }
}
