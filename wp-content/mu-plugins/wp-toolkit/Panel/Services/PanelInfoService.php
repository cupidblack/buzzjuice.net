<?php
// Copyright 1999-2026. WebPros International GmbH. All rights reserved.

namespace Webpros\WptkWpPlugin\WpToolkit\Panel\Services;

use Webpros\WptkWpPlugin\WpToolkit\Common\Clients\HttpClientFactoryInterface;
use Webpros\WptkWpPlugin\WpToolkit\Common\Clients\HttpClientInterface;
use Webpros\WptkWpPlugin\WpToolkit\Common\Models\WpToolkitRequest;
use Webpros\WptkWpPlugin\WpToolkit\Common\Services\ApiTokenParser;
use Webpros\WptkWpPlugin\WpToolkit\Common\Services\Session\SessionInterface;

class PanelInfoService
{
    /**
     * Maps WP Toolkit API ports to panel UI ports.
     * cPanel WP Toolkit API runs on 2087, but the panel UI is on 2083.
     * All other known ports (e.g. Plesk 8443) are identical for API and UI.
     *
     * @var array<int, int>
     */
    private static $apiPortToPanelPort = [
        2087 => 2083,
    ];

    /**
     * @var HttpClientFactoryInterface
     */
    private $httpClientFactory;

    /**
     * @var ApiTokenParser
     */
    private $apiTokenParser;

    /**
     * @var SessionInterface
     */
    private $session;

    public function __construct(
        HttpClientFactoryInterface $httpClientFactory,
        ApiTokenParser $apiTokenParser,
        SessionInterface $session
    ) {
        $this->httpClientFactory = $httpClientFactory;
        $this->apiTokenParser = $apiTokenParser;
        $this->session = $session;
    }

    /**
     * Resolves the URL to send the user back to when leaving WP Admin.
     *
     * @return string|null
     */
    public function getPanelUrl()
    {
        $sessionUrl = $this->getSessionBackUrl();
        if ($sessionUrl !== null) {
            return $sessionUrl;
        }

        $apiUrl = $this->fetchPanelUrl();
        if ($apiUrl !== null) {
            return $apiUrl;
        }

        return $this->buildFallbackUrl();
    }

    /**
     * Returns the panel back URL captured on the login request by
     * BackUrlCaptureService, when present and pointing at an http(s) location.
     *
     * The session is opened and closed earlier in the request (see
     * BackUrlCaptureService::hydrateSession), so the value is already available.
     *
     * @return string|null
     */
    private function getSessionBackUrl()
    {
        $url = $this->session->get(BackUrlCaptureService::SESSION_KEY);
        if (!\is_string($url) || $url === '') {
            return null;
        }

        if (!\in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
            return null;
        }

        return $url;
    }

    /**
     * @return string|null
     */
    private function fetchPanelUrl()
    {
        try {
            $response = $this->httpClientFactory->getClient()->request(
                new WpToolkitRequest('/v1/panel-info', HttpClientInterface::METHOD_GET)
            );
        } catch (\Exception $e) {
            error_log('WP Toolkit: Failed to fetch panel info: ' . $e->getMessage());
            return null;
        }

        if ($response->getCode() !== 200) {
            return null;
        }

        $body = $response->getBody();
        if (!\is_array($body) || empty($body['url']) || !\is_string($body['url'])) {
            return null;
        }

        $url = rtrim($body['url'], '/') . '/';

        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (!\in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        return $url;
    }

    /**
     * @return string|null
     */
    private function buildFallbackUrl()
    {
        try {
            $apiToken = $this->apiTokenParser->parse(ApiTokenParser::getTokenFromConfig());
        } catch (\Exception $e) {
            return null;
        }

        $apiUrl = $apiToken->getApiUrl();
        $port = (int)parse_url($apiUrl, PHP_URL_PORT);
        if ($port <= 0) {
            return null;
        }

        $panelPort = isset(self::$apiPortToPanelPort[$port])
            ? self::$apiPortToPanelPort[$port]
            : $port;

        $host = parse_url(home_url(), PHP_URL_HOST);
        if (!\is_string($host) || $host === '') {
            return null;
        }

        $scheme = parse_url($apiUrl, PHP_URL_SCHEME) === 'https' ? 'https' : 'http';

        return $scheme . '://' . $host . ':' . $panelPort . '/';
    }
}
