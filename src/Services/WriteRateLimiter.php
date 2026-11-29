<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services;

use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Exceptions\ThrottleRequestsException;

final readonly class WriteRateLimiter
{
    public function __construct(
        private RateLimiter $limiter,
        private Repository $config,
    ) {}

    public function consume(Authenticatable $actor): void
    {
        $key = 'timesheet:write:'.(string) $actor->getAuthIdentifier();
        $limit = (int) $this->config->get('timesheet.write_limits.attempts');
        $seconds = (int) $this->config->get('timesheet.write_limits.decay_seconds');

        if ($this->limiter->tooManyAttempts($key, $limit) || $this->limiter->hit($key, $seconds) > $limit) {
            throw new ThrottleRequestsException((string) __('timesheet::validation.rate_limit'), null, [
                'Retry-After' => (string) $this->limiter->availableIn($key),
            ]);
        }
    }
}
