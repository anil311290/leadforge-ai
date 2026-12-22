<?php

return [
    // Default Freelancer.com API base (per-account api_url overrides this).
    'api_url' => env('FL_API_URL', 'https://www.freelancer.com'),

    // How often (minutes) the scheduler scans each active account for new projects.
    'scan_interval_minutes' => env('FL_SCAN_INTERVAL_MINUTES', 15),

    // Safety pacing between placing consecutive bids for the same account.
    'delay_min_sec' => env('FL_DELAY_MIN_SEC', 5),
    'delay_max_sec' => env('FL_DELAY_MAX_SEC', 15),

    // When Freelancer says an account has used all its bids, stop bidding for it this long.
    'bid_limit_pause_hours' => env('FL_BID_LIMIT_PAUSE_HOURS', 6),

    // The AI rates each project 0-10 against the account profile; below this, no bid is placed.
    'min_fit_score' => env('FL_MIN_FIT_SCORE', 5),

    // Default filters applied when an account doesn't override them.
    'default_include_keywords' => array_filter(array_map('trim', explode(',', env('FL_INCLUDE_KEYWORDS', 'php,laravel,node.js,javascript,react,python,rest api,mysql,api integration,server setup,vps,server migration,deployment,devops')))),
    'default_exclude_keywords' => array_filter(array_map('trim', explode(',', env('FL_EXCLUDE_KEYWORDS', 'adult,betting,gambling')))),
    'default_exclude_countries' => array_filter(array_map('trim', explode(',', env('FL_EXCLUDE_COUNTRIES', '')))),

    // Proposal generation. Falls back to a template when AI is not configured.
    'proposal' => [
        'use_ai' => env('FL_PROPOSAL_USE_AI', true),
        'profile_title' => env('FL_PROFILE_TITLE', 'Senior Full Stack Developer & Solution Architect (PHP/Laravel/Node.js/Python)'),
        'profile_summary' => env('FL_PROFILE_SUMMARY', '11+ years building SaaS, ERP, CRM and eCommerce platforms with PHP, Laravel, Node.js, Python and MySQL; API and payment gateway integrations; AI-powered automation; and server work: VPS and cloud setup, server migration, Laravel/Node.js/Python deployment, DevOps and ongoing server maintenance.'),
        // Only mentioned in a proposal when the project explicitly asks for a portfolio/past work link.
        'portfolio_url' => env('FL_PORTFOLIO_URL', 'https://logiclooms.in'),
        // Optional stronger model for bids only (e.g. an OpenRouter model id); empty = LF_AI_MODEL.
        'model' => env('FL_PROPOSAL_MODEL'),
    ],
];
