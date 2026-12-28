<?php
defined( 'ABSPATH' ) || exit;
// Auto-generated. Do not edit by hand.

return array(
    'source_url' => 'MANUAL (provider docs)',
    'fetched_at' => '2026-09-08T04:03:47+00:00',
    'checksum' => 'sha256:74154b188a84ec5b5afc139637417987a1ce4efdc1e440eb40c40a85fa32f770',
    'note' => 'Binds ua-ai-crawlers.php tokens to the bot-ip-ranges provider that owns them. Only operators with a published IP list or rDNS namespace are mapped; the rest of the upstream ai.robots.txt list keeps the merged-lookup behaviour until its owner is known.',
    'providers' => array(
        'amazon' => array(
            'tokens' => array(
                'Amazonbot',
                'Amzn-SearchBot',
            ),
        ),
        'anthropic' => array(
            'tokens' => array(
                'ClaudeBot',
                'Claude-Web',
                'Claude-User',
                'Claude-SearchBot',
                'Claude-Code',
                'anthropic-ai',
            ),
        ),
        'bytedance' => array(
            'tokens' => array(
                'Bytespider',
            ),
        ),
        'commoncrawl' => array(
            'tokens' => array(
                'CCBot',
            ),
        ),
        'duckassistbot' => array(
            'tokens' => array(
                'DuckAssistBot',
            ),
        ),
        'google' => array(
            'tokens' => array(
                'Google-Extended',
                'GoogleOther',
                'GoogleOther-Image',
                'GoogleOther-Video',
                'Google-CloudVertexBot',
                'CloudVertexBot',
                'Google-NotebookLM',
                'NotebookLM',
                'Google-Firebase',
                'Google-Agent',
                'GoogleAgent-Mariner',
                'GoogleAgent-URLContext',
                'Gemini-Deep-Research',
                'Google-Gemini-CLI',
            ),
        ),
        'meta' => array(
            'tokens' => array(
                'Meta-ExternalAgent',
                'Meta-ExternalFetcher',
                'FacebookBot',
            ),
        ),
        'openai' => array(
            'tokens' => array(
                'GPTBot',
                'OAI-SearchBot',
                'ChatGPT-User',
                'ChatGPT Agent',
                'OpenAI',
                'Operator',
            ),
        ),
        'perplexity' => array(
            'tokens' => array(
                'PerplexityBot',
                'Perplexity-User',
            ),
        ),
        'you' => array(
            'tokens' => array(
                'YouBot',
            ),
        ),
    ),
);
