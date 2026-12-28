<?php
// Copyright 1999-2026. WebPros International GmbH. All rights reserved.

namespace Webpros\WptkWpPlugin\WpToolkit\UI;

final class Config implements \JsonSerializable
{
    const CONFIG_CUSTOMIZATIONS_FILE_NAME = 'customizations.json';
    const CHAPTER_BRANDING = 'branding';
    const OPTION_BRANDING_DISPLAY_NAME = 'displayName';
    const OPTION_BRANDING_DISPLAY_NAME_DEFAULT = 'WP Toolkit';
    const OPTION_BRANDING_DISPLAY_NAME_IS_CUSTOMIZED = 'isDisplayNameCustomized';
    const OPTION_BRANDING_MENU_ICON = 'menuIcon';
    const CHAPTER_MENU = 'menu';
    const OPTION_MENU_POSITION = 'position';
    const OPTION_MENU_POSITION_DEFAULT = 3;

    /**
     * @var Config|null
     */
    private static $instance = null;

    /**
     * @var array<string, array<string, mixed>>
     */
    private static $data = [
        self::CHAPTER_BRANDING => [
            self::OPTION_BRANDING_DISPLAY_NAME => self::OPTION_BRANDING_DISPLAY_NAME_DEFAULT,
            self::OPTION_BRANDING_DISPLAY_NAME_IS_CUSTOMIZED => false,
            self::OPTION_BRANDING_MENU_ICON => null,
        ],
        self::CHAPTER_MENU => [
            self::OPTION_MENU_POSITION => self::OPTION_MENU_POSITION_DEFAULT,
        ],
    ];

    private function __construct()
    {
        $this->loadCustomizations();
    }

    /**
     * @return Config
     */
    public static function getInstance()
    {
        if (self::$instance === null) {
            self::$instance = new Config();
        }
        return self::$instance;
    }

    /**
     * @return string[][]
     */
    #[\ReturnTypeWillChange]
    public function jsonSerialize()
    {
        $data = self::$data;
        // Don't need to serialize this for the frontend
        unset($data[self::CHAPTER_BRANDING][self::OPTION_BRANDING_MENU_ICON]);
        return $data;
    }

    /**
     * @return string
     */
    public function getDisplayName()
    {
        return self::$data[self::CHAPTER_BRANDING][self::OPTION_BRANDING_DISPLAY_NAME];
    }

    /**
     * @return int|null
     */
    public function getMenuPosition()
    {
        return self::$data[self::CHAPTER_MENU][self::OPTION_MENU_POSITION];
    }

    /**
     * @return string|null
     */
    public function getMenuIcon()
    {
        return self::$data[self::CHAPTER_BRANDING][self::OPTION_BRANDING_MENU_ICON];
    }

    /**
     * @param mixed $value
     *
     * @return string
     */
    public static function sanitizeDisplayName($value)
    {
        return sanitize_text_field($value);
    }

    /**
     * @param mixed $value
     *
     * @return int|null
     */
    public static function sanitizeMenuPosition($value)
    {
        if ($value === null || (is_numeric($value) && $value >= 0 && $value <= PHP_INT_MAX)) {
            return $value === null ? null : (int) $value;
        }
        return self::OPTION_MENU_POSITION_DEFAULT;
    }

    /**
     * @param mixed $value
     *
     * @return string|null
     */
    public static function sanitizeMenuIcon($value)
    {
        if (!\is_string($value)) {
            return null;
        }
        $dataUriPrefix = 'data:image/svg+xml;base64,';
        if (strncmp($value, $dataUriPrefix, \strlen($dataUriPrefix)) !== 0) {
            return null;
        }
        $decoded = base64_decode(substr($value, \strlen($dataUriPrefix)), true);
        if ($decoded === false || $decoded === '') {
            return null;
        }
        return $value;
    }

    /**
     * @param array<string, mixed>                $customizations Decoded JSON
     * @param array<string, array<string, mixed>> $data           Current config data
     *
     * @return array<string, array<string, mixed>>
     */
    public static function applyCustomizations(array $customizations, array $data)
    {
        $dataSanitizers = [
            self::CHAPTER_BRANDING => [
                self::OPTION_BRANDING_DISPLAY_NAME => [self::class, 'sanitizeDisplayName'],
                self::OPTION_BRANDING_MENU_ICON     => [self::class, 'sanitizeMenuIcon'],
            ],
            self::CHAPTER_MENU => [
                self::OPTION_MENU_POSITION => [self::class, 'sanitizeMenuPosition'],
            ],
        ];

        foreach ($data as $chapter => $options) {
            foreach ($options as $option => $value) {
                if (isset($customizations[$chapter]) && \is_array($customizations[$chapter]) && \array_key_exists($option, $customizations[$chapter])) {
                    $data[$chapter][$option] = isset($dataSanitizers[$chapter][$option])
                        ? $dataSanitizers[$chapter][$option]($customizations[$chapter][$option])
                        : $customizations[$chapter][$option];
                }
            }
        }

        $currentDisplayName = $data[self::CHAPTER_BRANDING][self::OPTION_BRANDING_DISPLAY_NAME];
        $data[self::CHAPTER_BRANDING][self::OPTION_BRANDING_DISPLAY_NAME_IS_CUSTOMIZED]
            = ($currentDisplayName !== self::OPTION_BRANDING_DISPLAY_NAME_DEFAULT);

        return $data;
    }

    /**
     * Errors are intentionally not logged here: customizations are managed by WP Toolkit,
     * which is responsible for validating and logging issues on its side.
     *
     * @return void
     */
    private function loadCustomizations()
    {
        $customizationsFilePath = WPMU_PLUGIN_DIR
            . UIBootstrap::MODULE_PATH_SLUG . DIRECTORY_SEPARATOR
            . self::CONFIG_CUSTOMIZATIONS_FILE_NAME;
        if (!file_exists($customizationsFilePath)) {
            return;
        }
        $jsonData = file_get_contents($customizationsFilePath);
        if ($jsonData === false) {
            return;
        }
        $customizations = json_decode($jsonData, true);
        if (!\is_array($customizations)) {
            return;
        }
        self::$data = self::applyCustomizations($customizations, self::$data);
    }
}
