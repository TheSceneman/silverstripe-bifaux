<?php

namespace TheSceneman\Bifaux\Testing;

use Psr\Log\AbstractLogger;
use SilverStripe\Dev\TestOnly;
use Stringable;

/**
 * Keeps adaptor warnings out of test output while still making them assertable. The vendor
 * SearchAdaptor never throws — it logs a warning and returns an unsuccessful Results — so a
 * test verifying failure handling usually wants to check that the warning happened.
 */
class CollectingLogger extends AbstractLogger implements TestOnly
{

    /**
     * @var array<int, array{level: mixed, message: string, context: array}>
     */
    private array $records = [];

    /**
     * @param mixed $level
     */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = [
            'level' => $level,
            'message' => (string) $message,
            'context' => $context,
        ];
    }

    /**
     * @return array<int, array{level: mixed, message: string, context: array}>
     */
    public function getRecords(): array
    {
        return $this->records;
    }

    /**
     * @return string[]
     */
    public function getMessages(): array
    {
        return array_column($this->records, 'message');
    }

    public function reset(): void
    {
        $this->records = [];
    }

}
