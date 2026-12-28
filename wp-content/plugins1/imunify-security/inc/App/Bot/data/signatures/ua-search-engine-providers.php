<?php
defined( 'ABSPATH' ) || exit;
// Auto-generated. Do not edit by hand.

return array(
    'source_url' => 'MANUAL (provider docs)',
    'fetched_at' => '2026-09-08T04:03:47+00:00',
    'checksum' => 'sha256:23d1e11c88b1d79a9f4beaed9df9f8794e5f8a5c1f73d22d5b84334f5d259838',
    'note' => 'Binds each ua-search-engines.php token to the bot-ip-ranges provider that owns it. Classifier verifies a search-engine UA only against the ranges of the provider named here; a token absent from this map is still verified against the merged search-engine lookup. Provider keys match the bot-ip-ranges/ file names, and the rDNS provider keys in ua-rdns-suffixes.php.',
    'providers' => array(
        'apple' => array(
            'tokens' => array(
                'Applebot',
                'Applebot-Extended',
            ),
        ),
        'baidu' => array(
            'tokens' => array(
                'Baiduspider',
                'Baiduspider-image',
            ),
        ),
        'bing' => array(
            'tokens' => array(
                'Bingbot',
                'AdIdxBot',
                'BingPreview',
                'MicrosoftPreview',
            ),
        ),
        'duckduckgo' => array(
            'tokens' => array(
                'DuckDuckBot',
            ),
        ),
        'google' => array(
            'tokens' => array(
                'Googlebot',
                'Googlebot-Image',
                'Googlebot-News',
                'Googlebot-Video',
                'AdsBot-Google',
                'Mediapartners-Google',
                'Google-InspectionTool',
                'Storebot-Google',
            ),
        ),
        'meta' => array(
            'tokens' => array(
                'facebookexternalhit',
                'meta-externalads',
                'meta-webindexer',
            ),
        ),
        'mojeek' => array(
            'tokens' => array(
                'MojeekBot',
            ),
        ),
        'naver' => array(
            'tokens' => array(
                'NaverBot',
                'Yeti',
            ),
        ),
        'petal' => array(
            'tokens' => array(
                'PetalBot',
            ),
        ),
        'seznam' => array(
            'tokens' => array(
                'SeznamBot',
            ),
        ),
        'sogou' => array(
            'tokens' => array(
                'Sogou',
                'Sogou web spider',
            ),
        ),
        'yandex' => array(
            'tokens' => array(
                'YandexBot',
                'YandexImages',
                'YandexMobileBot',
            ),
        ),
    ),
);
