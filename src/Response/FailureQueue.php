<?php

namespace TheSceneman\Bifaux\Response;

use SilverStripe\Dev\TestOnly;

/**
 * Queued simulated failures, consumed one per request by BifauxClient. Lets tests exercise
 * the vendor adaptor's failure paths: non-2xx statuses (Results(500), warning log) and
 * Bifröst-level `errors` payloads on a 200 (processor throws, adaptor swallows).
 */
class FailureQueue implements TestOnly
{

    /**
     * @var array<int, array{status: int, errors: array}>
     */
    private array $queue = [];

    public function push(int $status = 500, array $errors = []): void
    {
        $this->queue[] = [
            'status' => $status,
            'errors' => $errors ?: ['Bifaux simulated failure'],
        ];
    }

    /**
     * @return array{status: int, errors: array}|null
     */
    public function pop(): ?array
    {
        return array_shift($this->queue);
    }

    public function reset(): void
    {
        $this->queue = [];
    }

}
