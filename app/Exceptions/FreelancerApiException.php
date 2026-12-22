<?php

namespace App\Exceptions;

use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * Thrown for any Freelancer.com API failure, carrying a short, user-friendly
 * message suitable for display in the UI (the raw API response is logged separately).
 */
class FreelancerApiException extends RuntimeException
{
    /** Freelancer's machine-readable code, e.g. "ProjectExceptionCodes.BID_LIMIT_EXCEEDED". */
    public string $apiErrorCode = '';

    public static function fromResponse(Response $response, string $action): self
    {
        $status = $response->status();
        $body = (array) $response->json();
        $apiMessage = (string) ($body['message'] ?? $body['error']['message'] ?? '');
        $lower = mb_strtolower($apiMessage);

        $friendly = match (true) {
            $status === 401 || $status === 403 => 'This Freelancer.com account key is invalid or expired. Please update the OAuth token in Freelancer Accounts.',
            $status === 429 => 'Freelancer.com is rate-limiting this account right now. It will retry automatically on the next scan.',
            str_contains($lower, 'already placed a bid') => 'A bid was already placed on this project from this account.',
            str_contains($lower, 'insufficient') => "This account doesn't have enough bid tokens left on Freelancer.com.",
            str_contains($lower, 'closed') || str_contains($lower, 'expired') => 'This project is no longer accepting bids.',
            $status >= 500 => 'Freelancer.com is temporarily unavailable. It will retry automatically on the next scan.',
            $apiMessage !== '' => $apiMessage,
            default => "Could not {$action} on Freelancer.com. Please try again later.",
        };

        $exception = new self($friendly, $status);
        $exception->apiErrorCode = (string) ($body['error_code'] ?? '');

        return $exception;
    }

    /**
     * The account has no bids left this period: further bids in this scan will fail too.
     */
    public function isBidLimit(): bool
    {
        return str_contains($this->apiErrorCode, 'BID_LIMIT_EXCEEDED')
            || str_contains(mb_strtolower($this->getMessage()), 'used all of your bids');
    }

    /**
     * Freelancer asked the account to slow down.
     */
    public function isTooFast(): bool
    {
        return $this->getCode() === 429
            || str_contains(mb_strtolower($this->getMessage()), 'bidding too fast');
    }

    /**
     * The token is invalid: nothing else will work until it is replaced.
     */
    public function isAuth(): bool
    {
        return in_array($this->getCode(), [401, 403], true);
    }
}
