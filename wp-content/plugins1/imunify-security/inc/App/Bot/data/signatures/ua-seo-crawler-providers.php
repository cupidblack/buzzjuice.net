<?php
defined( 'ABSPATH' ) || exit;
// Auto-generated. Do not edit by hand.

return array(
    'source_url' => 'MANUAL (provider docs)',
    'fetched_at' => '2026-09-08T04:03:47+00:00',
    'checksum' => 'sha256:15657579f4daa6dc7addc9726db83b4154eff36db732913ee1190d6b5f310e9f',
    'note' => 'Binds ua-seo-crawlers.php tokens to the bot-ip-ranges provider that owns them. Only ahrefs and barkrowler publish ranges; majestic, moz and semrush are mapped so their crawlers cannot verify against someone else\'s list.',
    'providers' => array(
        'ahrefs' => array(
            'tokens' => array(
                'AhrefsBot',
            ),
        ),
        'barkrowler' => array(
            'tokens' => array(
                'Barkrowler',
            ),
        ),
        'majestic' => array(
            'tokens' => array(
                'MJ12bot',
            ),
        ),
        'moz' => array(
            'tokens' => array(
                'DotBot',
            ),
        ),
        'semrush' => array(
            'tokens' => array(
                'SemrushBot',
            ),
        ),
    ),
);
