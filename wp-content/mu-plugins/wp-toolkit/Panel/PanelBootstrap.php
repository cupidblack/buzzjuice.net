<?php
// Copyright 1999-2026. WebPros International GmbH. All rights reserved.

namespace Webpros\WptkWpPlugin\WpToolkit\Panel;

use Webpros\WptkWpPlugin\WpToolkit\Common\Clients\HttpClientFactory;
use Webpros\WptkWpPlugin\WpToolkit\Common\CliHelper;
use Webpros\WptkWpPlugin\WpToolkit\Common\Hooks;
use Webpros\WptkWpPlugin\WpToolkit\Common\Services\ApiTokenParser;
use Webpros\WptkWpPlugin\WpToolkit\Common\Services\I18n\FallbackFormatter;
use Webpros\WptkWpPlugin\WpToolkit\Common\Services\I18n\IntlFormatter;
use Webpros\WptkWpPlugin\WpToolkit\Common\Services\I18n\LocaleLoader;
use Webpros\WptkWpPlugin\WpToolkit\Common\Services\I18n\Translator;
use Webpros\WptkWpPlugin\WpToolkit\Common\Services\Session\PhpSession;
use Webpros\WptkWpPlugin\WpToolkit\Panel\Services\BackUrlCaptureService;
use Webpros\WptkWpPlugin\WpToolkit\Panel\Services\PanelInfoService;
use Webpros\WptkWpPlugin\WpToolkit\Panel\UI\BackToPanelMenuIntegration;

class PanelBootstrap
{
    const MODULE_STATUS_OPTION = 'wp-toolkit_panel_status';

    /**
     * @return void
     */
    public static function init()
    {
        if (CliHelper::is_cli() && class_exists(\WP_CLI::class)) {
            \WP_CLI::add_command('wp-toolkit panel', PanelCommand::class);
            return;
        }

        if (!get_option(self::MODULE_STATUS_OPTION, false)) {
            return;
        }

        $localeContainer = LocaleLoader::loadLocale(get_locale(), __DIR__ . '/locales');
        try {
            $messageFormatter = new IntlFormatter();
        } catch (\Exception $e) {
            $messageFormatter = new FallbackFormatter();
        }
        $translator = new Translator($localeContainer, $messageFormatter);

        $session = new PhpSession();
        $backUrlCapture = new BackUrlCaptureService($session);
        // Persist the panel back URL only after the Login module validated the
        // one-time token, so an attacker cannot plant an arbitrary back2wp value
        // in a victim's session via an unauthenticated wp-login.php request.
        add_action(Hooks::LOGIN_TOKEN_VALIDATED, function () use ($backUrlCapture) {
            $backUrlCapture->capture();
        });
        // Reopen the session early on the admin request so the captured value is
        // available in $_SESSION by the time the Back to Panel page renders.
        add_action('admin_init', function () use ($backUrlCapture) {
            $backUrlCapture->hydrateSession();
        });

        $panelInfoService = new PanelInfoService(new HttpClientFactory(), new ApiTokenParser(), $session);

        $menuIntegration = new BackToPanelMenuIntegration($translator, $panelInfoService);
        add_action('admin_menu', function () use ($menuIntegration) {
            $menuIntegration->register();
        });
    }
}
