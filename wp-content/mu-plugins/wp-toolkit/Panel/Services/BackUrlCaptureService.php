<?php
// Copyright 1999-2026. WebPros International GmbH. All rights reserved.

namespace Webpros\WptkWpPlugin\WpToolkit\Panel\Services;

use Webpros\WptkWpPlugin\WpToolkit\Common\Services\Session\SessionInterface;

/**
 * Captures the panel "back" link into the session during a validated
 * one-time-token login on wp-login.php.
 *
 * The panel sends the user to wp-login.php?back2wp=<panel-url> together with the
 * one-time login token. capture() runs only after that token is validated (see
 * Hooks::LOGIN_TOKEN_VALIDATED), so persisting the URL in the session lets
 * BackToPanelMenuIntegration return the user to the panel already authenticated,
 * without exposing the session to unauthenticated back2wp values.
 */
final class BackUrlCaptureService
{
    const SESSION_KEY = 'WP_SQ_BACK_URL';

    /**
     * @var SessionInterface
     */
    private $session;

    public function __construct(SessionInterface $session)
    {
        $this->session = $session;
    }

    /**
     * @return void
     */
    public function capture()
    {
        $backUrl = $this->resolveRequestBackUrl();

        // Nothing to store and no existing session to clean: don't spin up an empty one.
        if ($backUrl === null && !$this->session->hasCookie()) {
            return;
        }

        $startedHere = false;
        if (!$this->session->isActive()) {
            if (!$this->session->start()) {
                return;
            }
            $startedHere = true;
        }

        // Each validated login is the source of truth: drop any prior value first.
        $this->session->remove(self::SESSION_KEY);
        if ($backUrl !== null) {
            $this->session->set(self::SESSION_KEY, $backUrl);
        }

        if ($startedHere) {
            $this->session->close();
        }
    }

    /**
     * Reopens the session on the later WP Admin request so the captured value is
     * available by the time the Back to Panel page renders. Skips when no session
     * cookie is present, so ordinary admin requests never spin up an empty session.
     *
     * @return void
     */
    public function hydrateSession()
    {
        if ($this->session->isActive() || !$this->session->hasCookie()) {
            return;
        }

        if ($this->session->start()) {
            $this->session->close();
        }
    }

    /**
     * Returns the current request's back2wp URL when it is a non-empty http(s)
     * string, or null otherwise.
     *
     * @return string|null
     */
    private function resolveRequestBackUrl()
    {
        if (!isset($_GET['back2wp']) || !\is_string($_GET['back2wp'])) {
            return null;
        }

        // $_GET is already URL-decoded by PHP; only strip WordPress' added slashes.
        $candidate = wp_unslash($_GET['back2wp']);
        if ($candidate === '' || !\in_array(parse_url($candidate, PHP_URL_SCHEME), ['http', 'https'], true)) {
            return null;
        }

        return $candidate;
    }
}
