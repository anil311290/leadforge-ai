<?php

namespace Tests\Feature;

use App\Models\FreelancerAccount;
use App\Models\FreelancerBid;
use App\Services\Ai\AiClient;
use App\Services\Freelancer\BidPlacementService;
use App\Services\Freelancer\ProposalGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class FreelancerBiddingTest extends TestCase
{
    use RefreshDatabase;

    protected function account(array $overrides = []): FreelancerAccount
    {
        return FreelancerAccount::create(array_merge([
            'name' => 'Anil Prajapati',
            'oauth_token' => 'test-token',
            'api_url' => 'https://www.freelancer.com',
            'is_active' => true,
            'auto_submit_bids' => true,
            'max_bids_per_day' => 10,
            'include_keywords' => ['laravel'],
            'exclude_keywords' => ['wordpress'],
            'proposal_use_ai' => true,
            'experience_years' => 11,
            'profile_title' => 'Senior Full Stack Developer',
            'profile_summary' => 'Laravel, Node.js and server work.',
            'portfolio_projects' => [
                ['title' => 'Reco', 'url' => 'https://reco.example.test', 'tags' => ['laravel', 'invoicing'], 'description' => 'Accounting and receivables SaaS'],
            ],
        ], $overrides));
    }

    protected function project(int $id, array $overrides = []): array
    {
        return array_merge([
            'id' => $id,
            'title' => "Laravel invoicing module {$id}",
            'description' => 'Add Stripe invoicing to our Laravel 10 app with PDF export and reminders.',
            'seo_url' => "laravel-invoicing-{$id}",
            'language' => 'en',
            'jobs' => [['name' => 'Laravel'], ['name' => 'PHP']],
            'budget' => ['minimum' => 250, 'maximum' => 750],
            'currency' => ['code' => 'USD', 'sign' => '$'],
            'type' => 'fixed',
            'bid_stats' => ['bid_count' => 5],
            'time_submitted' => now()->subHour()->timestamp,
        ], $overrides);
    }

    protected function fakeAi(array $responses, ?array &$prompts = null, ?int $fit = null): void
    {
        $prompts = [];
        $ai = \Mockery::mock(AiClient::class);
        $ai->shouldReceive('isConfigured')->andReturn(true);
        $ai->shouldReceive('complete')->andReturnUsing(function ($system, $prompt) use (&$responses, &$prompts, $fit) {
            if (str_contains($prompt, 'hiring_developer')) {
                return json_encode($fit === null
                    ? ['hiring_developer' => true, 'fit' => 9, 'reason' => 'Laravel work.']
                    : ['hiring_developer' => false, 'fit' => $fit, 'reason' => 'Reselling API access, not development.']);
            }
            $prompts[] = $prompt;

            return json_encode(['proposal' => array_shift($responses) ?? '']);
        });
        $this->app->instance(AiClient::class, $ai);
    }

    public function test_prompt_carries_project_details_and_a_rule_breaking_draft_is_rewritten(): void
    {
        $bad = "Hi,\n\nI am excited to propose my services. **Robust** work. Email me at dev@example.com or +91 90094 34118.\n\nBest regards,\nAnil Prajapati";
        $good = "Hi,\n\nStripe invoicing with PDF export and reminders in your Laravel 10 app is straightforward to add cleanly.\n\n- Map your invoice states first\n- Queue the reminder emails\n\nWhich Stripe account type do you use?\n\nBest regards,\nAnil Prajapati";
        $this->fakeAi([$bad, $good], $prompts);

        $text = app(ProposalGenerator::class)->generate($this->project(1), $this->account(), ['period_days' => 10]);

        $this->assertSame($good, $text);
        $this->assertCount(2, $prompts);
        $this->assertStringContainsString('Skills tagged: Laravel, PHP', $prompts[0]);
        $this->assertStringContainsString('Budget: USD 250-750 (fixed)', $prompts[0]);
        $this->assertStringContainsString('Delivery in our bid: 10 days', $prompts[0]);
        $this->assertStringContainsString('Reco: Accounting and receivables SaaS', $prompts[0]);
        $this->assertStringContainsString('Do not include any URL.', $prompts[0]);
        $this->assertStringContainsString('"i am excited"', $prompts[1]);
    }

    public function test_invented_track_record_is_removed(): void
    {
        $claim = "Hi,\n\nA dating app with personality tests needs careful data handling.\n\nI built a similar app that successfully integrated user feedback.\n\nWhich platforms?\n\nBest regards,\nAnil Prajapati";
        $this->fakeAi([$claim, $claim], $prompts);

        $text = app(ProposalGenerator::class)->generate($this->project(1), $this->account());

        $this->assertStringContainsString('claims a "similar" past project', $prompts[1]);
        $this->assertStringNotContainsString('similar app', $text);
        $this->assertStringContainsString('I have 11+ years of hands-on development experience.', $text);
    }

    public function test_bid_amount_is_a_round_number(): void
    {
        $quote = app(\App\Services\Freelancer\BidQuoteCalculator::class)->calculate($this->project(1), 250, 1500, $this->account(), 'USD');

        $this->assertSame(1200.0, $quote['amount']);
    }

    public function test_sanitizer_strips_markdown_and_contact_details_but_keeps_dates(): void
    {
        $draft = "Hi,\n\n**Stripe** invoicing for your app, live by 2026-12-30.\n\n* Step one\n\nReach me at dev@example.com or +91 90094 34118. Does that work?\n\nBest regards,\nAnil Prajapati";
        $this->fakeAi([$draft]);

        $text = app(ProposalGenerator::class)->generate($this->project(1), $this->account());

        $this->assertStringNotContainsString('**', $text);
        $this->assertStringNotContainsString('dev@example.com', $text);
        $this->assertStringNotContainsString('90094', $text);
        $this->assertStringContainsString('2026-12-30', $text);
        $this->assertStringContainsString("\n- Step one", $text);
    }

    public function test_template_fallback_leads_with_the_project_and_asks_a_question(): void
    {
        $ai = \Mockery::mock(AiClient::class);
        $ai->shouldReceive('isConfigured')->andReturn(false);
        $this->app->instance(AiClient::class, $ai);

        $text = app(ProposalGenerator::class)->generate($this->project(1), $this->account(), ['period_days' => 10]);

        $this->assertStringStartsWith("Hi,\n\n\"Laravel invoicing module 1\"", $text);
        $this->assertStringContainsString('about 10 days', $text);
        $this->assertStringContainsString('?', $text);
        $this->assertLessThanOrEqual(ProposalGenerator::MAX_CHARS, mb_strlen($text));
    }

    public function test_bid_limit_pauses_the_account_and_other_languages_are_skipped(): void
    {
        Sleep::fake();
        $this->fakeAi(array_fill(0, 4, "Hi,\n\nStripe invoicing for your Laravel app.\n\nWhich plan?\n\nBest regards,\nAnil Prajapati"));
        $bidCalls = 0;

        Http::fake(function ($request) use (&$bidCalls) {
            $url = $request->url();
            if (str_contains($url, '/users/0.1/self')) {
                return Http::response(['result' => ['id' => 99]]);
            }
            if (str_contains($url, '/projects/0.1/projects/active')) {
                return Http::response(['result' => ['projects' => [
                    $this->project(1, ['bid_stats' => ['bid_count' => 40]]),
                    $this->project(2, ['bid_stats' => ['bid_count' => 3]]),
                    $this->project(3, ['language' => 'fr']),
                ]]]);
            }
            if (str_contains($url, '/projects/0.1/bids')) {
                $bidCalls++;

                return Http::response(['status' => 'error', 'message' => 'You have used all of your bids.', 'error_code' => 'ProjectExceptionCodes.BID_LIMIT_EXCEEDED'], 400);
            }

            return Http::response([], 404);
        });

        $account = $this->account();
        $summary = app(BidPlacementService::class)->scanAndBid($account);

        $this->assertTrue($summary['bid_limit_reached']);
        $this->assertSame(1, $bidCalls, 'stops after the first bid-limit error');
        // The least-contested project is tried first; the other stays untracked for later.
        $this->assertSame('failed', FreelancerBid::where('project_id', 2)->value('status'));
        $this->assertNull(FreelancerBid::where('project_id', 1)->first());
        $this->assertSame('skipped', FreelancerBid::where('project_id', 3)->value('status'));
        $this->assertTrue(Cache::has("freelancer:bid-limit:{$account->id}"));

        $again = app(BidPlacementService::class)->scanAndBid($account->fresh());
        $this->assertTrue($again['bid_limit_reached']);
        $this->assertSame(1, $bidCalls);
    }

    public function test_consecutive_bids_are_paced(): void
    {
        Sleep::fake();
        $this->fakeAi(array_fill(0, 4, "Hi,\n\nStripe invoicing for your Laravel app.\n\nWhich plan?\n\nBest regards,\nAnil Prajapati"));

        Http::fake([
            '*/users/0.1/self/*' => Http::response(['result' => ['id' => 99]]),
            '*/projects/0.1/projects/active/*' => Http::response(['result' => ['projects' => [$this->project(1), $this->project(2)]]]),
            '*/projects/0.1/bids/*' => Http::response(['result' => ['id' => 1]]),
        ]);

        $summary = app(BidPlacementService::class)->scanAndBid($this->account());

        $this->assertSame(2, $summary['submitted']);
        Sleep::assertSleptTimes(1);
    }

    public function test_low_fit_projects_are_skipped_without_bidding(): void
    {
        Sleep::fake();
        $this->fakeAi(["Hi,\n\nAPI access.\n\nWhich models?\n\nBest regards,\nAnil Prajapati"], $prompts, fit: 7);

        Http::fake([
            '*/users/0.1/self/*' => Http::response(['result' => ['id' => 99]]),
            '*/projects/0.1/projects/active/*' => Http::response(['result' => ['projects' => [$this->project(1)]]]),
            '*/projects/0.1/bids/*' => Http::response(['result' => ['id' => 1]]),
        ]);

        $summary = app(BidPlacementService::class)->scanAndBid($this->account());

        $this->assertSame(0, $summary['submitted']);
        $this->assertSame(1, $summary['low_fit']);
        // hiring_developer=false caps the score at 2 whatever the model said.
        $this->assertStringStartsWith('low fit (2/10)', FreelancerBid::where('project_id', 1)->value('error_message'));
        $this->assertSame([], $prompts, 'no proposal is written for a skipped project');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/bids/'));
    }
}
