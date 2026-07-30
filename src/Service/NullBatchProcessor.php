<?php

namespace TheSceneman\Bifaux\Service;

use SilverStripe\Dev\TestOnly;
use SilverStripe\Forager\DataObject\DataObjectBatchProcessor;

/**
 * Swallows write-time indexing. Forager's SearchServiceExtension::onAfterWrite() queues an
 * IndexJob unconditionally (there is no `enabled` check on that hook), so writing a fixture
 * whose class is indexable would otherwise queue real indexing work — and fail, because the
 * suffix it resolves may not exist in the test's index configuration.
 *
 * Bifaux mocks the query side of search; indexing is out of scope. A test that deliberately
 * exercises indexing can re-register the real processor after parent::setUp().
 */
class NullBatchProcessor extends DataObjectBatchProcessor implements TestOnly
{

    public function addDocuments(string $indexSuffix, array $documents): array
    {
        return [];
    }

    public function removeDocuments(string $indexSuffix, array $documents): array
    {
        return [];
    }

}
