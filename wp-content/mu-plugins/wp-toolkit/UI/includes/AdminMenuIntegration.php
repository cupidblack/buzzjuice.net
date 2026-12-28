<?php
// Copyright 1999-2026. WebPros International GmbH. All rights reserved.

namespace Webpros\WptkWpPlugin\WpToolkit\UI;

use Webpros\WptkWpPlugin\WpToolkit\Common\HiddenFeatures;
use Webpros\WptkWpPlugin\WpToolkit\Common\Services\I18n\TranslatorInterface;

final class AdminMenuIntegration
{
    const PLUGIN_MAIN_PAGE_ID = 'main';
    const PLUGIN_VULNERABILITIES_PAGE_ID = 'vulnerabilities';
    const PLUGIN_SETTINGS_PAGE_ID = 'settings';
    const PLUGIN_AUTO_UPDATES_SETTINGS_PAGE_ID = 'autoUpdatesSettings';
    const PLUGIN_SUBSCRIPTIONS_PAGE_ID = 'subscriptions';
    const PLUGIN_SECURITY_MEASURES_PAGE_ID = 'securityMeasures';
    const PLUGIN_MAINTENANCE_MODE_SETTINGS_PAGE_ID = 'maintenanceModeSettings';
    const PLUGIN_DEBUGGING_MODE_SETTINGS_PAGE_ID = 'debuggingModeSettings';
    const PLUGIN_HOTLINK_PROTECTION_SETTINGS_PAGE_ID = 'hotlinkProtectionSettings';

    /**
     * @var array<string, bool|string>
     */
    private static $pageIds = [];

    /**
     * @var TranslatorInterface
     */
    private $translator;

    public function __construct(TranslatorInterface $translator)
    {
        $this->translator = $translator;
    }

    /**
     * @param string[] $hiddenFeatures
     *
     * @return void
     */
    public function init(Config $config, array $hiddenFeatures = [])
    {
        add_action('admin_menu', function () use ($config, $hiddenFeatures) {
            $menuIcon = $config->getMenuIcon();
            $this->addTopLevelMenuItem(
                esc_html($config->getDisplayName()),
                $config->getMenuPosition(),
                $menuIcon !== null ? $menuIcon : self::getDefaultMenuIcon(),
                $hiddenFeatures
            );
        });
        add_action('admin_enqueue_scripts', function () use ($config) {
            if ($this->isPluginPage()) {
                UIBootstrap::enqueueScripts($config);
                UIBootstrap::enqueueStyles();
            }
        });

        // Remove the update nag message on the plugin's page
        add_action('admin_head', function () {
            if ($this->isPluginPage()) {
                remove_action('admin_notices', 'update_nag', 3);
            }
        }, 10, 0);
    }

    /**
     * @return string
     */
    private static function getDefaultMenuIcon()
    {
        $svgPath = WPMU_PLUGIN_DIR . UIBootstrap::MENU_ICON_SLUG;
        $svgContent = false;
        if (file_exists($svgPath)) {
            $svgContent = file_get_contents($svgPath);
        }
        if ($svgContent === false) {
            return 'dashicons-admin-generic';
        }
        // WordPress renders URL-based icons as <img> and applies opacity:0.6 to inactive menu items.
        // Passing a data URI makes WordPress use background-image instead, avoiding the opacity issue.
        // Also, base64-encoded SVG is the recommended way, see
        // https://developer.wordpress.org/reference/functions/add_menu_page/#parameters
        return 'data:image/svg+xml;base64,' . base64_encode($svgContent);
    }

    /**
     * @return bool
     */
    private function isPluginPage()
    {
        return self::isPageActive(self::PLUGIN_MAIN_PAGE_ID)
            || self::isPageActive(self::PLUGIN_VULNERABILITIES_PAGE_ID)
            || self::isPageActive(self::PLUGIN_SETTINGS_PAGE_ID)
            || self::isPageActive(self::PLUGIN_AUTO_UPDATES_SETTINGS_PAGE_ID)
            || self::isPageActive(self::PLUGIN_SUBSCRIPTIONS_PAGE_ID)
            || self::isPageActive(self::PLUGIN_SECURITY_MEASURES_PAGE_ID)
            || self::isPageActive(self::PLUGIN_MAINTENANCE_MODE_SETTINGS_PAGE_ID)
            || self::isPageActive(self::PLUGIN_DEBUGGING_MODE_SETTINGS_PAGE_ID)
            || self::isPageActive(self::PLUGIN_HOTLINK_PROTECTION_SETTINGS_PAGE_ID);
    }

    /**
     * @param string   $productDisplayName
     * @param ?int     $menuPosition
     * @param string   $menuIcon
     * @param string[] $hiddenFeatures
     *
     * @return void
     */
    public function addTopLevelMenuItem($productDisplayName, $menuPosition, $menuIcon, array $hiddenFeatures = [])
    {
        $renderCallback =
            /**
             * @return void
             */
            function () {
                $this->renderApp();
            };

        self::$pageIds[self::PLUGIN_MAIN_PAGE_ID] = add_menu_page(
            $productDisplayName,
            $productDisplayName,
            'manage_options',
            UIBootstrap::PLUGIN_MAIN_PAGE_SLUG,
            $renderCallback,
            $menuIcon,
            $menuPosition
        );

        add_submenu_page(
            UIBootstrap::PLUGIN_MAIN_PAGE_SLUG,
            $this->translator->translate('menu.item.home'),
            $this->translator->translate('menu.item.home'),
            'manage_options',
            UIBootstrap::PLUGIN_MAIN_PAGE_SLUG
        );

        if (!\in_array(HiddenFeatures::VULNERABILITIES, $hiddenFeatures, true)) {
            self::$pageIds[self::PLUGIN_VULNERABILITIES_PAGE_ID] = add_submenu_page(
                UIBootstrap::PLUGIN_MAIN_PAGE_SLUG,
                $this->translator->translate('menu.item.vulnerabilities'),
                $this->translator->translate('menu.item.vulnerabilities'),
                'manage_options',
                UIBootstrap::PLUGIN_VULNERABILITIES_PAGE_SLUG,
                $renderCallback
            );
        }

        if (!\in_array(HiddenFeatures::AUTO_UPDATE_SETTINGS, $hiddenFeatures, true)) {
            self::$pageIds[self::PLUGIN_AUTO_UPDATES_SETTINGS_PAGE_ID] = add_submenu_page(
                UIBootstrap::PLUGIN_MAIN_PAGE_SLUG,
                $this->translator->translate('menu.item.autoUpdatesSettings'),
                $this->translator->translate('menu.item.autoUpdatesSettings'),
                'manage_options',
                UIBootstrap::PLUGIN_AUTO_UPDATES_SETTINGS_PAGE_SLUG,
                $renderCallback
            );
        }

        self::$pageIds[self::PLUGIN_SETTINGS_PAGE_ID] = add_submenu_page(
            UIBootstrap::PLUGIN_MAIN_PAGE_SLUG,
            $this->translator->translate('menu.item.settings'),
            $this->translator->translate('menu.item.settings'),
            'manage_options',
            UIBootstrap::PLUGIN_SETTINGS_PAGE_SLUG,
            $renderCallback
        );

        if (!\in_array(HiddenFeatures::VULNERABILITIES, $hiddenFeatures, true)) {
            self::$pageIds[self::PLUGIN_SUBSCRIPTIONS_PAGE_ID] = add_submenu_page(
                UIBootstrap::PLUGIN_MAIN_PAGE_SLUG,
                $this->translator->translate('menu.item.subscriptions'),
                $this->translator->translate('menu.item.subscriptions'),
                'manage_options',
                UIBootstrap::PLUGIN_SUBSCRIPTIONS_PAGE_SLUG,
                $renderCallback
            );
        }

        if (!\in_array(HiddenFeatures::SECURITY, $hiddenFeatures, true)) {
            self::$pageIds[self::PLUGIN_SECURITY_MEASURES_PAGE_ID] = add_submenu_page(
                UIBootstrap::PLUGIN_MAIN_PAGE_SLUG,
                $this->translator->translate('menu.item.securityMeasures'),
                $this->translator->translate('menu.item.securityMeasures'),
                'manage_options',
                UIBootstrap::PLUGIN_SECURITY_MEASURES_PAGE_SLUG,
                $renderCallback
            );
        }

        if (!\in_array(HiddenFeatures::MAINTENANCE_MODE, $hiddenFeatures, true)) {
            self::$pageIds[self::PLUGIN_MAINTENANCE_MODE_SETTINGS_PAGE_ID] = add_submenu_page(
                UIBootstrap::PLUGIN_MAIN_PAGE_SLUG,
                $this->translator->translate('menu.item.maintenanceModeSettings'),
                $this->translator->translate('menu.item.maintenanceModeSettings'),
                'manage_options',
                UIBootstrap::PLUGIN_MAINTENANCE_MODE_SETTINGS_PAGE_SLUG,
                $renderCallback
            );
        }

        if (!\in_array(HiddenFeatures::DEBUG_MODE, $hiddenFeatures, true)) {
            self::$pageIds[self::PLUGIN_DEBUGGING_MODE_SETTINGS_PAGE_ID] = add_submenu_page(
                UIBootstrap::PLUGIN_MAIN_PAGE_SLUG,
                $this->translator->translate('menu.item.debuggingModeSettings'),
                $this->translator->translate('menu.item.debuggingModeSettings'),
                'manage_options',
                UIBootstrap::PLUGIN_DEBUGGING_MODE_SETTINGS_PAGE_SLUG,
                $renderCallback
            );
        }

        if (!\in_array(HiddenFeatures::HOTLINK_PROTECTION, $hiddenFeatures, true)) {
            self::$pageIds[self::PLUGIN_HOTLINK_PROTECTION_SETTINGS_PAGE_ID] = add_submenu_page(
                UIBootstrap::PLUGIN_MAIN_PAGE_SLUG,
                $this->translator->translate('menu.item.hotlinkProtectionSettings'),
                $this->translator->translate('menu.item.hotlinkProtectionSettings'),
                'manage_options',
                UIBootstrap::PLUGIN_HOTLINK_PROTECTION_SETTINGS_PAGE_SLUG,
                $renderCallback
            );
        }
    }

    /**
     * @return void
     */
    public function renderApp()
    {
        $text = $this->translator->translate('plugin.noJsText');
        echo <<<HTML
            <div class="wrap">
                <noscript>{$text}</noscript>
                <div id="wp-toolkit-root"></div>
            </div>
HTML;
    }

    /**
     * @param string $pageId
     *
     * @return bool
     */
    public static function isPageActive($pageId)
    {
        $current_screen = get_current_screen();
        return $current_screen !== null
            && isset(self::$pageIds[$pageId])
            && $current_screen->id === self::$pageIds[$pageId];
    }
}
