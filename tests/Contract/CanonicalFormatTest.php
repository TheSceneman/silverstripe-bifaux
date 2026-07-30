<?php

namespace TheSceneman\Bifaux\Tests\Contract;

use SilverStripe\Dev\SapphireTest;
use SilverStripe\Discoverer\Query\Query;
use SilverStripe\Discoverer\Service\Results\Field;
use SilverStripe\Discoverer\Service\Results\Results;
use SilverStripe\DiscovererBifrost\Processors\SearchResultsProcessor;

/**
 * Baseline: the canonical fixture (taken verbatim from the vendor's own test suite, engine
 * name adjusted) is accepted by the real SearchResultsProcessor. Guards our understanding of
 * the wire format itself, independent of any Bifaux code — if this fails after a vendor
 * upgrade, the Bifröst response contract has changed upstream.
 */
class CanonicalFormatTest extends SapphireTest
{

    public function testCanonicalFixtureAcceptedByVendorProcessor(): void
    {
        $json = file_get_contents(__DIR__ . '/fixtures/canonical-response.json');
        $results = Results::create(200, Query::create('search term'));

        SearchResultsProcessor::singleton()->getProcessedResults($results, json_decode($json));

        $records = $results->getRecords();
        $this->assertCount(1, $records);
        $this->assertSame(100, $records->getTotalItems());
        // Note: PaginatedList::CurrentPage() computes via division and returns a float
        $this->assertEquals(1, $records->CurrentPage());

        $record = $records->first();
        $this->assertInstanceOf(Field::class, $record->Title);
        $this->assertSame('Search term highlighted in title: Record 1', $record->Title->getRaw());
        $this->assertSame(
            '<em>Search</em> <em>term</em> highlighted in title: Record 1',
            $record->Title->getFormatted()
        );
        $this->assertSame('1', $record->RecordId->getRaw());
        $this->assertSame('page_1', $record->Id->getRaw());
        $this->assertCount(1, $results->getFacets());
    }

}
