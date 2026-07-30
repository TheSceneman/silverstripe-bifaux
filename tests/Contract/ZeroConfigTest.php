<?php

namespace TheSceneman\Bifaux\Tests\Contract;

use SilverStripe\Dev\SapphireTest;
use SilverStripe\Discoverer\Query\Query;
use SilverStripe\Discoverer\Service\SearchService;

/**
 * The drop-in promise: with Bifaux installed and NOTHING else — no trait, no seeding, no
 * module configuration, no setUp() — a search through the real SearchService returns results
 * auto-seeded from the project's own IndexConfiguration yml.
 *
 * Deliberately has no setUp(): the wiring must come from BifauxTestState alone.
 */
class ZeroConfigTest extends SapphireTest
{

    public function testSearchReturnsAutoSeededResults(): void
    {
        $results = SearchService::create()->search(Query::create('mock'), 'main');

        $this->assertTrue($results->isSuccess());

        $records = $results->getRecords();
        $this->assertNotEmpty($records->toArray());
        $this->assertGreaterThan(0, $records->getTotalItems());

        $record = $records->first();
        $this->assertNotEmpty($record->Id->getRaw());
        $this->assertNotEmpty($record->RecordBaseClass->getRaw());
        $this->assertStringStartsWith('Mock ', $record->Title->getRaw());
    }

    public function testEmptyQueryMatchesAllDocuments(): void
    {
        $results = SearchService::create()->search(Query::create(''), 'main');

        $this->assertTrue($results->isSuccess());
        $this->assertNotEmpty($results->getRecords()->toArray());
    }

}
