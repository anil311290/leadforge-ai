<?php

namespace App\Services\Freelancer;

use App\Models\FreelancerAccount;
use App\Services\Ai\AiClient;
use Illuminate\Support\Facades\Log;

/**
 * Builds a bid proposal (cover letter) for a project. Uses the configured AI
 * provider when available, otherwise falls back to a simple template so bids
 * can still be prepared for manual review.
 */
class ProposalGenerator
{
    /** Freelancer.com rejects longer bid descriptions; we aim well below it. */
    public const MAX_CHARS = 1500;

    /** Phrases that make a bid read as a mass-produced template. */
    public const BANNED_PHRASES = [
        'i am excited', "i'm excited", 'i am thrilled', "i'm thrilled", 'excited to propose', 'propose my services',
        'bring your vision to life', 'look no further', 'perfect fit', 'top-notch', 'cutting-edge', 'seamless',
        'leverage', 'delve', 'i have read your', "i've read your", 'dear hiring manager', 'dear sir', 'to whom it may concern',
        'hope this message finds you', 'i am confident', "i'm confident", 'let’s collaborate', "let's collaborate",
        'look forward to the opportunity', 'bring to fruition', 'elevate', 'robust', 'tailored to your',
        'nuances', 'is essential', 'well-defined', 'effectively', 'seamlessly',
    ];

    /** A sentence claiming unnamed "similar" work or results we cannot back up. */
    protected const UNBACKED_CLAIM = '/[^.!?\n]*\b(similar (app|application|project|platform|system|solution|website|work)s?|successfully (delivered|built|integrated|launched|implemented))\b[^.!?\n]*[.!?]/i';

    /** Filler words swapped for plain ones if the model still uses them. */
    protected const PLAIN_WORDS = [
        '/\bseamlessly\b/i' => 'smoothly', '/\bseamless\b/i' => 'smooth', '/\brobust\b/i' => 'reliable',
        '/\bleverag(e|ing)\b/i' => 'us$1', '/\butiliz(e|ing)\b/i' => 'us$1', '/\bcutting-edge\b/i' => 'modern',
        '/\btop-notch\b/i' => 'high-quality',
    ];

    /** Tags too common to show that two projects are the same kind of work. */
    protected const GENERIC_TAGS = [
        'php', 'laravel', 'mysql', 'api', 'apis', 'rest', 'rest api', 'node', 'node.js', 'nodejs', 'javascript', 'js',
        'react', 'react.js', 'html', 'css', 'bootstrap', 'web', 'website', 'web app', 'backend', 'frontend',
        'full stack', 'admin', 'admin panel', 'dashboard', 'database', 'python', 'jquery', 'ajax', 'vue', 'codeigniter',
    ];


    public function __construct(protected AiClient $ai) {}

    /**
     * Asks the AI, as a separate strict check, whether this project is worth one
     * of the account's limited bids. Returns [score 0-10, reason], or null when
     * AI is off or fails (the caller then bids as before).
     */
    public function assessFit(array $project, FreelancerAccount $account): ?array
    {
        $useAi = $account->proposal_use_ai ?? FreelancerSettings::get('proposal_use_ai');
        if (! $useAi || ! $this->ai->isConfigured()) {
            return null;
        }

        [$profileTitle, $profileSummary] = $this->profile($account);
        $skills = collect((array) ($project['jobs'] ?? []))->pluck('name')->filter()->implode(', ');
        $description = mb_substr(trim((string) (($project['description'] ?? '') ?: ($project['preview_description'] ?? ''))), 0, 2500);
        $profileSummary = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $profileSummary)), 0, 1200);

        $prompt = implode("\n", [
            'Decide if this Freelancer.com project is worth a bid from this freelancer. Bids are limited, so be strict.',
            '',
            'FREELANCER',
            "Title: {$profileTitle}",
            "Background: {$profileSummary}",
            '',
            'PROJECT',
            'Title: ' . ($project['title'] ?? ''),
            $skills !== '' ? "Skills tagged: {$skills}" : 'Skills tagged: none',
            'Description:',
            '---',
            $description,
            '---',
            '',
            'Step 1: is the client hiring someone to build, fix, extend, integrate or deploy software, or to set up, migrate, secure or manage servers, hosting panels (cPanel, WHM, Plesk), cloud or DevOps pipelines? Answer false when they want to buy or rent something instead (API keys or access, accounts, resold servers, traffic, reviews, leads, data), or want data entry, design-only, marketing, writing or academic work.',
            'Step 2: score 0-10. 8-10: development or server work mainly in the freelancer\'s stacks. 5-7: development work they can do, but the main stack or domain is only partly theirs. 0-4: everything else. If step 1 is false the score must be 0-2.',
            '',
            'Respond in valid JSON: {"hiring_developer": true|false, "fit": 0-10, "reason": "one short sentence"}',
        ]);

        try {
            $decoded = json_decode($this->ai->complete('You screen freelance projects for a senior developer and reject anything that is not a real development job in their skills.', $prompt, [
                'temperature' => 0,
                'max_tokens' => 120,
            ]), true);
        } catch (\Throwable $e) {
            Log::info('Project fit check failed; bidding without it', ['account_id' => $account->id, 'error' => $e->getMessage()]);

            return null;
        }

        if (! is_array($decoded) || ! isset($decoded['fit']) || ! is_numeric($decoded['fit'])) {
            return null;
        }

        $score = max(0, min(10, (int) $decoded['fit']));
        if (($decoded['hiring_developer'] ?? true) === false) {
            $score = min($score, 2);
        }

        return [$score, mb_substr(trim((string) ($decoded['reason'] ?? '')), 0, 200)];
    }

    /**
     * @param  array  $quote  The bid that will be placed (amount, period_days), from BidQuoteCalculator.
     */
    public function generate(array $project, FreelancerAccount $account, array $quote = []): string
    {
        // The full description beats the 250-character preview: details win bids.
        $rawTitle = (string) ($project['title'] ?? 'your project');
        $rawDescription = (string) (($project['description'] ?? '') ?: ($project['preview_description'] ?? ''));

        $title = trim(html_entity_decode($rawTitle, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $description = trim(html_entity_decode($rawDescription, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        $useAi = $account->proposal_use_ai ?? FreelancerSettings::get('proposal_use_ai');

        if ($useAi && $this->ai->isConfigured()) {
            try {
                $proposal = $this->aiProposal($project, $account, $title, $description, $quote);
                if ($proposal !== '') {
                    return $proposal;
                }
            } catch (\Throwable $e) {
                Log::warning('AI proposal generation failed; using template fallback', [
                    'account_id' => $account->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $this->template($title, $account, $description, $quote);
    }

    /**
     * Writes the proposal with the AI, checks it, and asks once for a rewrite
     * when it breaks a rule (cliché opener, markdown, too long, no question).
     */
    protected function aiProposal(array $project, FreelancerAccount $account, string $title, string $description, array $quote): string
    {
        $signOff = $this->signOffName($account);
        $experienceYears = (int) ($account->experience_years ?: 5);
        $wantsPortfolio = $this->wantsPortfolioLink($description);
        $wantsAdminDemo = $this->wantsAdminDemoAccess($description);

        $system = "You are {$signOff}, a senior freelance developer with {$experienceYears}+ years of experience, writing your own bid on Freelancer.com. "
            . 'Clients skim dozens of bids and open the ones whose first two lines prove the freelancer understood their exact problem. '
            . 'You write like an experienced engineer talking to a client: specific, calm, confident, no filler and no flattery. '
            . 'You never invent clients, results, numbers, or experience that is not in the background you are given.';

        $prompt = $this->buildPrompt($project, $account, $title, $description, $quote, $wantsPortfolio, $wantsAdminDemo);
        $best = '';
        $bestProblems = PHP_INT_MAX;

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $response = $this->ai->complete($system, $prompt, [
                'temperature' => 0.8,
                'max_tokens' => 900,
                'model' => config('freelancer.proposal.model'),
            ]);
            $decoded = json_decode($response, true);
            $text = is_array($decoded) ? trim((string) ($decoded['proposal'] ?? '')) : '';
            if ($text === '') {
                continue;
            }

            $text = $this->sanitize($text, $account, $wantsPortfolio, $wantsAdminDemo);
            $problems = $this->problems($text);

            if (count($problems) < $bestProblems) {
                [$best, $bestProblems] = [$text, count($problems)];
            }
            if (empty($problems)) {
                break;
            }

            $prompt .= "\n\nYour previous draft broke these rules; rewrite it from scratch and fix them:\n- " . implode("\n- ", $problems)
                . "\n\nPrevious draft:\n{$text}";
        }

        if ($best === '') {
            return '';
        }

        // Last line of defence: never send an invented track record.
        $best = preg_replace(self::UNBACKED_CLAIM, "I have {$experienceYears}+ years of hands-on development experience.", $best) ?? $best;

        return $this->fitLength($best, $signOff);
    }

    protected function buildPrompt(array $project, FreelancerAccount $account, string $title, string $description, array $quote, bool $wantsPortfolio, bool $wantsAdminDemo): string
    {
        [$profileTitle, $profileSummary] = $this->profile($account);
        $signOff = $this->signOffName($account);
        $experienceYears = (int) ($account->experience_years ?: 5);
        $style = $account->proposal_style ?: 'direct';

        $styleGuidelines = match ($style) {
            'technical' => 'architecture-first and technical: data model, APIs, security, scalability.',
            'consultative' => 'consultative: tie the work to the business goal, users, and long-term maintenance.',
            'conversational' => 'warm and conversational, still specific.',
            'agile' => 'high-momentum: first milestone fast, then short iterations.',
            default => 'direct and results-focused.',
        };

        $skills = collect((array) ($project['jobs'] ?? []))->pluck('name')->filter()->implode(', ');
        $budget = $this->budgetLine($project);
        $bidLine = ! empty($quote['period_days']) ? "Delivery in our bid: {$quote['period_days']} days" : '';
        $similar = $this->similarProjects($account, $title . ' ' . $description . ' ' . $skills);
        $description = mb_substr($description, 0, 4000);
        $profileSummary = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $profileSummary)), 0, 1500);

        $lines = [
            'Write my bid for this Freelancer.com project. In the bid list the client sees only about the first 150 characters, so the opening has to show I read THEIR post.',
            '',
            'PROJECT',
            "Title: {$title}",
            $skills !== '' ? "Skills tagged: {$skills}" : null,
            $budget !== '' ? "Budget: {$budget}" : null,
            $bidLine !== '' ? $bidLine : null,
            'Description:',
            '"""',
            $description !== '' ? $description : '(no description given)',
            '"""',
            '',
            'ME (background only: never copy it, never list my skills)',
            "Name: {$signOff}",
            "Experience: {$experienceYears}+ years",
            "Title: {$profileTitle}",
            "Background: {$profileSummary}",
        ];

        if (! empty($similar)) {
            $lines[] = 'Past projects you MAY cite: at most one, and only if it is the same kind of work (same type of system or the same integration). If none is that close, cite only my years of experience. Never describe a past project beyond what is written here. No URL:';
            foreach ($similar as $item) {
                $lines[] = '- ' . $item;
            }
        }

        if ($wantsPortfolio) {
            $lines[] = 'The client asked for past work: include these exact link(s) in one short line: '
                . $this->formatLinksForPrompt($this->relevantLinks($account, $title, $description), $wantsAdminDemo);
        } else {
            $lines[] = 'Do not include any URL.';
        }

        array_push($lines,
            '',
            'STRUCTURE (plain text, 90-170 words in total)',
            '1. "Hi," on its own line.',
            '2. Opening, 1-2 sentences: name the client\'s actual goal using a concrete detail from their description (a feature, technology, integration, number or constraint) and add one specific insight or the first step I would take. No verdicts about their post ("is essential", "is clear", "is well-defined"). Do not start with "I am", "I\'m", "My name", "With over", "As a" or "I have read".',
            '3. How I would do it: 3-4 short lines starting with "- ", each a concrete step specific to their stack and requirements. One of them should cover a detail clients often miss (an edge case, data migration, security, testing or deployment).',
            '4. Proof, one sentence: my years of experience, or "I built <name>, <its description above>" for the one past project you chose. Never call a past project "similar" or claim more than its description says.',
            '5. Delivery, one natural sentence: the timeline from our bid and how I keep them updated (milestones, a demo build or a staging link).',
            '6. One or two specific questions a senior developer would ask before starting. The proposal must contain a question mark.',
            '7. Sign-off on its own lines: "Best regards," then "' . $signOff . '".',
            '',
            'RULES',
            '- If the post asks bidders to do something (start with a word, include a code, answer questions), do it first, exactly.',
            '- Small fix or quick task: 60-110 words, bullets only if they help.',
            '- Vague description: state the assumption you are making and ask the single most important question.',
            '- Plain text only: no markdown (no ** or #), no emojis, no headings. Put a blank line between the opening, the bullet list, the proof and delivery, and the questions.',
            '- No email, phone, WhatsApp, Skype, Telegram or any off-platform contact: Freelancer.com bans it.',
            '- Do not mention the price. Do not promise results you cannot control (rankings, sales, "100%").',
            '- Never use: ' . implode(', ', array_map(fn ($p) => '"' . $p . '"', self::BANNED_PHRASES)) . '.',
            "- Tone: {$styleGuidelines}",
            '- Vary the wording; never reuse a stock opening line.',
            '',
            'Respond in valid JSON: {"proposal": "..."}',
        );

        return implode("\n", array_filter($lines, fn ($line) => $line !== null));
    }

    /**
     * Rule breaks worth one rewrite. Returns readable problem descriptions.
     */
    protected function problems(string $text): array
    {
        $problems = [];
        $lower = mb_strtolower($text);

        foreach (self::BANNED_PHRASES as $phrase) {
            if (str_contains($lower, $phrase)) {
                $problems[] = "uses the stock phrase \"{$phrase}\"";
            }
        }

        $opening = trim((string) preg_replace('/^\s*(hi|hello|hey)[^\n]*\n+/i', '', $text));
        if (preg_match('/^(i am|i\'m|my name|with over|with \d+|as a|i have read|i\'ve read|greetings)\b/i', $opening)) {
            $problems[] = 'the opening is about me instead of the client\'s project';
        }
        if (preg_match(self::UNBACKED_CLAIM, $text)) {
            $problems[] = 'it claims a "similar" past project or a result that is not in the background; cite a listed project by name or only my years of experience';
        }
        if (mb_strlen($text) > 1300) {
            $problems[] = 'too long (' . mb_strlen($text) . ' characters; keep it under 1100)';
        }
        if (! str_contains($text, '?')) {
            $problems[] = 'it asks the client no question';
        }

        return $problems;
    }

    protected function budgetLine(array $project): string
    {
        $min = (float) data_get($project, 'budget.minimum', 0);
        $max = (float) data_get($project, 'budget.maximum', 0);
        if ($min <= 0 && $max <= 0) {
            return '';
        }

        $currency = (string) data_get($project, 'currency.code', '');
        $type = (string) ($project['type'] ?? '');
        $range = $max > $min ? number_format($min) . '-' . number_format($max) : number_format(max($min, $max));

        return trim("{$currency} {$range}" . ($type !== '' ? " ({$type})" : ''));
    }

    /**
     * The account's portfolio projects that share the most keywords with this
     * project, as "Name: what it is" lines for the prompt (no URLs).
     */
    protected function similarProjects(FreelancerAccount $account, string $text): array
    {
        $haystack = mb_strtolower($text);
        $scored = [];

        foreach ($account->portfolio_projects ?? [] as $project) {
            $score = 0;
            foreach (array_unique(array_filter(array_map(fn ($t) => mb_strtolower(trim((string) $t)), $project['tags'] ?? []))) as $tag) {
                if (in_array($tag, self::GENERIC_TAGS, true)) {
                    continue;
                }
                if (mb_strlen($tag) > 2 && preg_match('/\b' . preg_quote($tag, '/') . '\b/u', $haystack)) {
                    $score++;
                }
            }
            if ($score >= 1 && ! empty($project['title'])) {
                $about = trim((string) ($project['description'] ?? '')) ?: implode(', ', array_slice($project['tags'] ?? [], 0, 6));
                $scored[] = [$score, $project['title'] . ($about !== '' ? ': ' . mb_substr($about, 0, 160) : '')];
            }
        }

        usort($scored, fn ($a, $b) => $b[0] <=> $a[0]);

        return array_column(array_slice($scored, 0, 3), 1);
    }

    /**
     * Keeps the proposal inside Freelancer's limit by dropping whole body
     * paragraphs from the end (before the sign-off), never cutting mid-sentence.
     */
    protected function fitLength(string $text, string $signOff): string
    {
        if (mb_strlen($text) <= self::MAX_CHARS) {
            return $text;
        }

        $signature = "Best regards,\n{$signOff}";
        $body = trim(preg_replace('/\n*best regards,?\s*\n.*$/is', '', $text) ?? $text);
        $paragraphs = preg_split('/\n{2,}/', $body);

        while (count($paragraphs) > 2 && mb_strlen(implode("\n\n", $paragraphs) . "\n\n" . $signature) > self::MAX_CHARS) {
            // Keep the closing question paragraph: drop the one before it.
            array_splice($paragraphs, count($paragraphs) - 2, 1);
        }

        $result = implode("\n\n", $paragraphs) . "\n\n" . $signature;

        return mb_strlen($result) > self::MAX_CHARS ? rtrim(mb_substr($result, 0, self::MAX_CHARS - 1)) . '…' : $result;
    }

    /**
     * Removes any placeholder brackets the AI might still slip in, strips an
     * unwanted portfolio/demo-admin link, and makes sure the sign-off uses the
     * account's real name.
     */
    protected function sanitize(string $text, FreelancerAccount $account, bool $wantsPortfolio, bool $wantsAdminDemo): string
    {
        $signOff = $this->signOffName($account);

        // Drop a client-name greeting placeholder entirely (e.g. "Dear [Client's Name],").
        $text = preg_replace('/^(Dear|Hi|Hello)\s*\[[^\]]*\],?\s*/im', 'Hi,' . "\n\n", $text, 1) ?? $text;

        // Replace any remaining "[Your Name]" / "[Name]" style placeholder with the real sign-off.
        $text = preg_replace('/\[(your name|name|client\'?s? name)\]/i', $signOff, $text) ?? $text;

        // Safety net: strip any portfolio/website link that wasn't explicitly offered.
        if (! $wantsPortfolio) {
            foreach ($this->allAccountUrls($account) as $url) {
                $text = preg_replace('/\s*' . preg_quote($url, '/') . '\S*/i', '', $text) ?? $text;
            }
        }

        // Safety net: never leak demo admin URLs/credentials unless explicitly asked for.
        if (! $wantsAdminDemo) {
            foreach ($account->portfolio_projects ?? [] as $project) {
                if (! empty($project['demo_admin_url'])) {
                    $text = preg_replace('/\s*' . preg_quote($project['demo_admin_url'], '/') . '\S*/i', '', $text) ?? $text;
                }
                if (! empty($project['demo_credentials'])) {
                    $text = str_ireplace($project['demo_credentials'], '', $text);
                }
            }
        }

        $text = preg_replace(array_keys(self::PLAIN_WORDS), array_values(self::PLAIN_WORDS), $text) ?? $text;

        // Freelancer shows bids as plain text: drop markdown the model may add.
        $text = preg_replace('/\*\*(.+?)\*\*|__(.+?)__/s', '$1$2', $text) ?? $text;
        $text = preg_replace('/^\s*#{1,6}\s*/m', '', $text) ?? $text;
        $text = preg_replace('/^\s*[*\x{2022}]\s+/mu', '- ', $text) ?? $text;

        // Off-platform contact details get bids removed and accounts flagged.
        $text = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '', $text) ?? $text;
        $text = preg_replace_callback('/(?<![\w\/])\+?\d[\d\s().-]{6,}\d(?![\w\/])/', fn ($m) => preg_match_all('/\d/', $m[0]) >= 9 ? '' : $m[0], $text) ?? $text;

        $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    protected function signOffName(FreelancerAccount $account): string
    {
        return $account->name;
    }

    protected function portfolioUrl(FreelancerAccount $account): string
    {
        return $account->portfolio_url ?: FreelancerSettings::get('portfolio_url');
    }

    /**
     * All URLs an account could ever reference (used to scrub unrequested links).
     */
    protected function allAccountUrls(FreelancerAccount $account): array
    {
        $projects = $account->portfolio_projects ?? [];
        $urls = array_merge(array_column($projects, 'url'), array_column($projects, 'demo_admin_url'));
        $urls[] = $this->portfolioUrl($account);

        return array_values(array_filter($urls));
    }

    /**
     * Finds the account's past-work project(s) that best match this specific
     * project's title/description (by tag/description keyword overlap).
     * Falls back to the account's generic portfolio URL when nothing matches.
     */
    protected function relevantLinks(FreelancerAccount $account, string $title, string $description): array
    {
        $haystack = mb_strtolower($title . ' ' . $description);
        $scored = [];

        foreach ($account->portfolio_projects ?? [] as $project) {
            $keywords = array_merge($project['tags'] ?? [], preg_split('/\s+/', mb_strtolower($project['title'] ?? '')));
            $score = 0;
            foreach (array_unique(array_filter($keywords)) as $keyword) {
                $keyword = trim((string) $keyword);
                if ($keyword !== '' && mb_strlen($keyword) > 2 && str_contains($haystack, mb_strtolower($keyword))) {
                    $score++;
                }
            }
            if ($score > 0) {
                $scored[] = [
                    'score' => $score,
                    'title' => $project['title'] ?? '',
                    'url' => $project['url'] ?? '',
                    'demo_admin_url' => $project['demo_admin_url'] ?? '',
                    'demo_credentials' => $project['demo_credentials'] ?? '',
                ];
            }
        }

        usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);
        $top = array_slice($scored, 0, 2);

        if (empty($top)) {
            return [['title' => 'Similar work', 'url' => $this->portfolioUrl($account), 'demo_admin_url' => '', 'demo_credentials' => '']];
        }

        return array_map(fn($m) => [
            'title' => $m['title'],
            'url' => $m['url'],
            'demo_admin_url' => $m['demo_admin_url'],
            'demo_credentials' => $m['demo_credentials'],
        ], $top);
    }

    protected function formatLinksForPrompt(array $links, bool $includeCredentials = false): string
    {
        return collect($links)->map(function ($l) use ($includeCredentials) {
            $entry = "{$l['title']} ({$l['url']})";
            if ($includeCredentials && ! empty($l['demo_admin_url'])) {
                $entry .= " — demo admin: {$l['demo_admin_url']}";
                if (! empty($l['demo_credentials'])) {
                    $entry .= " (login: {$l['demo_credentials']})";
                }
            }

            return $entry;
        })->implode('; ');
    }

    /**
     * Only mention the portfolio when the project explicitly asks for one.
     */
    protected function wantsPortfolioLink(string $description): bool
    {
        return (bool) preg_match('/\b(portfolio|past work|previous work|sample work|work samples|showcase|github|examples of your work|link to your work)\b/i', $description);
    }

    /**
     * Demo admin credentials are only ever offered when the client explicitly
     * asks to test/access an admin panel or demo login — never automatically.
     */
    protected function wantsAdminDemoAccess(string $description): bool
    {
        return (bool) preg_match('/\b(admin (panel |access )?demo|demo (login|credentials|access)|test (login|credentials|the admin)|access to (the )?admin)\b/i', $description);
    }

    /**
     * Per-account profile overrides the global default when set.
     */
    protected function profile(FreelancerAccount $account): array
    {
        return [
            $account->profile_title ?: FreelancerSettings::get('profile_title'),
            $account->profile_summary ?: FreelancerSettings::get('profile_summary'),
        ];
    }

    protected function template(string $title, FreelancerAccount $account, string $description = '', array $quote = []): string
    {
        $title = html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $description = html_entity_decode($description, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        [$profileTitle,] = $this->profile($account);
        $exp = (int) ($account->experience_years ?: 5);
        $style = $account->proposal_style ?: 'direct';
        $portfolioLine = '';

        if ($this->wantsPortfolioLink($description)) {
            $links = $this->relevantLinks($account, $title, $description);
            $portfolioLine = "\n\nRelevant past work: " . $this->formatLinksForPrompt($links, $this->wantsAdminDemoAccess($description));
        }

        // Lead with the client's project, not with the freelancer.
        $intros = [
            'direct' => "\"{$title}\" is the kind of work I do every week, and I can start on it right away.",
            'technical' => "For \"{$title}\", I would start from the data model and API design so the build stays clean as it grows.",
            'consultative' => "For \"{$title}\", the first thing I would pin down is what the finished system has to achieve for your business.",
            'conversational' => "Your post for \"{$title}\" is clear, and it is a good match for what I build.",
            'agile' => "I can have a first working milestone for \"{$title}\" ready quickly, then iterate with you.",
        ];

        $intro = $intros[$style] ?? $intros['direct'];
        $solution = $this->buildTailoredSolution($title, $description, $profileTitle, $exp);
        $days = (int) ($quote['period_days'] ?? 0);
        $delivery = $days > 0
            ? "I can deliver in about {$days} days, with progress updates at each milestone."
            : 'I share progress at each milestone so you always know where the work stands.';

        $text = "Hi,\n\n{$intro}\n\n"
            . "{$solution} I have {$exp}+ years of experience as a {$profileTitle}.{$portfolioLine}\n\n"
            . "{$delivery}\n\n"
            . "Could you share any existing code, designs or documents for this, so I can confirm the exact scope?\n\n"
            . "Best regards,\n{$this->signOffName($account)}";

        return trim(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    protected function buildTailoredSolution(string $title, string $description, string $profileTitle, int $exp): string
    {
        $combined = strtolower($title . ' ' . $description);
        $highlights = [];

        if (str_contains($combined, 'api') || str_contains($combined, 'rest') || str_contains($combined, 'integration') || str_contains($combined, 'webhook')) {
            $highlights[] = 'secure API integrations with clear error handling';
        }
        if (str_contains($combined, 'database') || str_contains($combined, 'mysql') || str_contains($combined, 'sql') || str_contains($combined, 'data')) {
            $highlights[] = 'optimized database schema and query performance';
        }
        if (str_contains($combined, 'app') || str_contains($combined, 'mobile') || str_contains($combined, 'flutter') || str_contains($combined, 'react native')) {
            $highlights[] = 'responsive, high-performance mobile application workflows';
        }
        if (str_contains($combined, 'shop') || str_contains($combined, 'ecommerce') || str_contains($combined, 'e-commerce') || str_contains($combined, 'store') || str_contains($combined, 'payment')) {
            $highlights[] = 'seamless payment processing and secure transaction management';
        }
        if (str_contains($combined, 'crm') || str_contains($combined, 'erp') || str_contains($combined, 'dashboard') || str_contains($combined, 'admin')) {
            $highlights[] = 'intuitive administrative management tools and business reporting dashboards';
        }
        if (str_contains($combined, 'bug') || str_contains($combined, 'fix') || str_contains($combined, 'issue') || str_contains($combined, 'refactor')) {
            $highlights[] = 'thorough code auditing, quick bug resolution, and system stabilization';
        }

        if (! empty($highlights)) {
            $focus = implode(', ', $highlights);

            return "For your requirements, my technical focus will be on {$focus}. I ensure all deliverables are well-tested, documented, and easy to maintain.";
        }

        return "My technical approach focuses on clean architecture, efficient execution, and delivering production-ready software aligned with your specific project scope.";
    }
}
