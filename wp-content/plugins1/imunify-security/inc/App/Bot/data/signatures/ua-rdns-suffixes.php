<?php
defined( 'ABSPATH' ) || exit;
// Auto-generated. Do not edit by hand.

return array(
    'source_url' => 'MANUAL (provider docs — support.apple.com/en-us/119829, yandex.com/support/webmaster, baidu.com/spider help, datadome.co/bots, seznam-napoveda, naver developer docs, mojeek.com/bot.html)',
    'fetched_at' => '2026-09-01T10:03:49+00:00',
    'checksum' => 'sha256:3ef27e625f24e316ee37deee4f3058ac10618c344ffef07c810112a8a185e01f',
    'note' => 'Each provider entry binds a UA-token list (case-insensitive substring match, same semantics as ua-search-engines.php) to the documented PTR suffixes. Classifier consults this map only after the bundled IpRangeLookup misses. For most providers here that means the whole map, because their ranges are deliberately not bundled. Apple is the exception: its ranges are bundled, but its published file omits IPv4 blocks Apple\'s own DNS names as Applebot and carries no IPv6, so the suffix carries those and any prefix added between data refreshes.',
    'providers' => array(
        'apple' => array(
            'tokens' => array(
                'Applebot',
                'Applebot-Extended',
            ),
            'suffixes' => array(
                '.applebot.apple.com',
            ),
        ),
        'baidu' => array(
            'tokens' => array(
                'Baiduspider',
                'Baiduspider-image',
            ),
            'suffixes' => array(
                '.crawl.baidu.com',
                '.baidu.jp',
            ),
        ),
        'mojeek' => array(
            'tokens' => array(
                'MojeekBot',
            ),
            'suffixes' => array(
                '.mojeek.com',
            ),
        ),
        'naver' => array(
            'tokens' => array(
                'NaverBot',
                'Yeti',
            ),
            'suffixes' => array(
                '.naver.com',
            ),
        ),
        'petal' => array(
            'tokens' => array(
                'PetalBot',
            ),
            'suffixes' => array(
                '.petalsearch.com',
            ),
        ),
        'seznam' => array(
            'tokens' => array(
                'SeznamBot',
            ),
            'suffixes' => array(
                '.seznam.cz',
            ),
        ),
        'sogou' => array(
            'tokens' => array(
                'Sogou',
                'Sogou web spider',
            ),
            'suffixes' => array(
                '.crawl.sogou.com',
                '.sogou.com',
            ),
        ),
        'yandex' => array(
            'tokens' => array(
                'YandexBot',
                'YandexImages',
                'YandexMobileBot',
            ),
            'suffixes' => array(
                '.yandex.com',
                '.yandex.ru',
                '.yandex.net',
            ),
        ),
    ),
);
