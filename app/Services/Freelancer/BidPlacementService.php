<?php

namespace App\Services\Freelancer;

use App\Exceptions\FreelancerApiException;
use App\Models\FreelancerAccount;
use App\Models\FreelancerBid;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * Orchestrates one scan-and-bid cycle for a single Freelancer.com account:
 * fetch active projects, filter, generate a proposal, and either submit the
 * bid automatically or save it as a draft awaiting manual approval.
 */
class BidPlacementService
{
    public function __construct(
        protected BidEligibilityService $eligibility,
        protected ProposalGenerator $proposals,
        protected BidQuoteCalculator $quotes,
    ) {
    }

    public function scanAndBid(FreelancerAccount $account): array
    {
        $summary = ['scanned' => 0, 'eligible' => 0, 'submitted' => 0, 'drafted' => 0, 'skipped' => 0, 'errors' => 0];

        $client = new FreelancerApiClient($account);

        try {
            $client->getSelfUser();
            $account->status = 'connected';
            $account->last_error = null;
        } catch (\Throwable $e) {
            $account->status = 'error';
            $account->last_error = $e->getMessage();
            $account->save();
            Log::warning('Freelancer account auth failed', ['account_id' => $account->id, 'error' => $e->getMessage()]);

            $summary['auth_failed'] = true;
            $summary['error'] = $e->getMessage();

            return $summary;
        }

        $remainingToday = max(0, $account->max_bids_per_day - $account->todayBidCount());

        if ($remainingToday <= 0) {
            $account->last_scanned_at = now();
            $account->save();
            $summary['limit_reached'] = true;
            $summary['max_bids_per_day'] = $account->max_bids_per_day;

            return $summary;
        }

        // Freelancer said this account has no bids left: don't spend AI calls or
        // create failed rows until the pause expires.
        if (Cache::has($this->bidLimitKey($account))) {
            $account->last_scanned_at = now();
            $account->save();
            $summary['bid_limit_reached'] = true;

            return $summary;
        }

        $searchFilters = [
            'sort_field' => 'time_updated',
            'project_statuses' => ['open'],
        ];
        $limit = max(20, $remainingToday * 3);
        $projects = [];

        // 1. Keyword searches, rotating through the account's keywords so each
        //    scan looks at a different slice of the market.
        foreach ($this->rotatingQueries($account) as $query) {
            try {
                foreach ($client->searchActiveProjects(array_merge($searchFilters, ['query' => $query]), limit: $limit) as $project) {
                    $projects[(int) ($project['id'] ?? 0)] ??= $project;
                }
            } catch (\Throwable $e) {
                Log::info('Freelancer keyword search query failed', ['account_id' => $account->id, 'query' => $query, 'error' => $e->getMessage()]);
            }
        }
        unset($projects[0]);

        // 2. Fallback to general active project search if keyword search yielded no projects
        if (empty($projects)) {
            try {
                $projects = $client->searchActiveProjects($searchFilters, limit: $limit);
            } catch (\Throwable $e) {
                $account->status = 'error';
                $account->last_error = $e->getMessage();
                $account->save();
                Log::warning('Freelancer project search failed', ['account_id' => $account->id, 'error' => $e->getMessage()]);

                $summary['search_failed'] = true;
                $summary['error'] = $e->getMessage();

                return $summary;
            }
        }

        $summary['scanned'] = count($projects);
        $alreadyTracked = 0;
        $candidates = [];

        foreach ($projects as $project) {
            $projectId = (int) ($project['id'] ?? 0);
            if (! $projectId || FreelancerBid::where('freelancer_account_id', $account->id)->where('project_id', $projectId)->exists()) {
                $alreadyTracked++;
                continue;
            }

            [$eligible, $reason] = $this->eligibility->isEligible($project, $account);

            if (! $eligible) {
                FreelancerBid::create($this->projectFields($account, $project) + [
                    'status' => 'skipped',
                    'error_message' => $reason,
                ]);
                $summary['skipped']++;

                continue;
            }

            $candidates[] = $project;
        }

        $summary['eligible'] = count($candidates);

        // Bids are scarce: spend them where the proposal is most likely to be read,
        // i.e. projects with the fewest bids, newest first. Candidates not reached
        // stay untracked and are reconsidered on the next scan.
        $rank = fn (array $p) => [$this->eligibility->extractBidCount($p), -($this->eligibility->extractPostedAt($p)?->timestamp ?? 0)];
        usort($candidates, fn (array $a, array $b) => $rank($a) <=> $rank($b));

        $submittedThisScan = 0;

        foreach ($candidates as $project) {
            if ($remainingToday <= 0) {
                break;
            }

            $fields = $this->projectFields($account, $project);

            // A poor match for this profile is not worth one of the limited bids.
            $fit = $this->proposals->assessFit($project, $account);
            if ($fit !== null && $fit[0] < (int) config('freelancer.min_fit_score', 5)) {
                FreelancerBid::create($fields + [
                    'status' => 'skipped',
                    'error_message' => "low fit ({$fit[0]}/10): {$fit[1]}",
                ]);
                $summary['skipped']++;
                $summary['low_fit'] = ($summary['low_fit'] ?? 0) + 1;

                continue;
            }

            $quote = $this->quotes->calculate($project, (float) $fields['budget_min'], (float) $fields['budget_max'], $account, (string) $fields['currency_code']);
            $proposal = $this->proposals->generate($project, $account, $quote);

            $bid = FreelancerBid::create($fields + [
                'bid_amount' => $quote['amount'],
                'bid_period_days' => $quote['period_days'],
                'internal_cost' => $quote['internal_cost'],
                'internal_timeline_days' => $quote['internal_timeline_days'],
                'proposal_text' => $proposal,
                'status' => 'pending',
            ]);

            $remainingToday--;

            if (! $account->auto_submit_bids) {
                $summary['drafted']++;

                continue;
            }

            // Freelancer flags back-to-back bids ("bidding too fast"); pace them.
            if ($submittedThisScan > 0) {
                $this->pause();
            }

            $error = $this->submit($bid, $account, $client);
            $submittedThisScan++;

            if ($bid->status === 'submitted') {
                $summary['submitted']++;

                continue;
            }

            $summary['errors']++;

            if ($error instanceof FreelancerApiException && $error->isBidLimit()) {
                $hours = (int) config('freelancer.bid_limit_pause_hours', 6);
                Cache::put($this->bidLimitKey($account), true, now()->addHours($hours));
                $account->last_error = "No bids left on Freelancer.com. Bidding is paused for {$hours} hours, then retried automatically.";
                $summary['bid_limit_reached'] = true;
                break;
            }

            if ($error instanceof FreelancerApiException && $error->isAuth()) {
                $account->status = 'error';
                $account->last_error = $error->getMessage();
                break;
            }

            if ($error instanceof FreelancerApiException && $error->isTooFast()) {
                $summary['too_fast'] = true;
                break;
            }
        }

        $summary['already_tracked'] = $alreadyTracked;

        $account->last_scanned_at = now();
        $account->save();

        return $summary;
    }

    /**
     * Up to three search queries for this scan, taken in turn from the account's
     * include keywords (one keyword per query; multi-word queries narrow results).
     */
    protected function rotatingQueries(FreelancerAccount $account): array
    {
        $keywords = array_values(array_unique(array_filter(array_map('trim', (array) $account->include_keywords))));
        if (empty($keywords)) {
            return [];
        }

        $perScan = min(3, count($keywords));
        $interval = max(1, (int) FreelancerSettings::get('scan_interval_minutes', 15));
        $slot = intdiv(now()->timestamp, $interval * 60);
        $queries = [];

        for ($i = 0; $i < $perScan; $i++) {
            $queries[] = $keywords[($slot * $perScan + $i) % count($keywords)];
        }

        return array_values(array_unique($queries));
    }

    protected function projectFields(FreelancerAccount $account, array $project): array
    {
        [$budgetMin, $budgetMax] = $this->eligibility->extractBudget($project);
        [$currencyCode, $currencySign] = $this->eligibility->extractCurrency($project);

        return [
            'freelancer_account_id' => $account->id,
            'project_id' => (int) $project['id'],
            'project_title' => $project['title'] ?? null,
            'project_url' => $this->projectUrl($account, $project),
            'budget_min' => $budgetMin,
            'budget_max' => $budgetMax,
            'currency_code' => $currencyCode,
            'currency_sign' => $currencySign,
            'client_country' => $this->eligibility->extractCountry($project),
        ];
    }

    protected function pause(): void
    {
        $min = max(0, (int) FreelancerSettings::get('delay_min_sec', 5));
        $max = max($min, (int) FreelancerSettings::get('delay_max_sec', 15));

        Sleep::for(random_int($min, $max))->seconds();
    }

    protected function bidLimitKey(FreelancerAccount $account): string
    {
        return "freelancer:bid-limit:{$account->id}";
    }

    /**
     * Places the bid and records the outcome on it. Returns the error, if any.
     */
    public function submit(FreelancerBid $bid, ?FreelancerAccount $account = null, ?FreelancerApiClient $client = null): ?\Throwable
    {
        $error = null;
        $account ??= $bid->account;
        $client ??= new FreelancerApiClient($account);

        try {
            $client->placeBid(
                $bid->project_id,
                (float) $bid->bid_amount,
                (int) $bid->bid_period_days,
                (string) $bid->proposal_text,
            );

            $bid->status = 'submitted';
            $bid->submitted_at = now();
            $bid->error_message = null;
        } catch (\Throwable $e) {
            $bid->status = 'failed';
            $bid->error_message = $e->getMessage();
            $error = $e;
        }

        $bid->save();

        return $error;
    }

    protected function projectUrl(FreelancerAccount $account, array $project): ?string
    {
        $seoUrl = $project['seo_url'] ?? null;

        return $seoUrl ? rtrim((string) $account->api_url, '/').'/projects/'.$seoUrl : null;
    }
}
