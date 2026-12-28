<?php
// Copyright 1999-2026. WebPros International GmbH. All rights reserved.

namespace Webpros\WptkWpPlugin\WpToolkit\Common;

/**
 * Cross-module WordPress hook names, so modules stay decoupled from each other.
 */
final class Hooks
{
    /**
     * Fires after the Login module validates and consumes the one-time login
     * token, before the user is authenticated and redirected.
     */
    const LOGIN_TOKEN_VALIDATED = 'wp_toolkit_login_token_validated';
}
