<?php

namespace TheSceneman\Bifaux\Tests\Contract;

use SilverStripe\Dev\SapphireTest;
use SilverStripe\Discoverer\Query\Filter\Criterion;
use SilverStripe\Discoverer\Query\Query;
use SilverStripe\Discoverer\Service\Results\Results;
use SilverStripe\Discoverer\Service\SearchService;
use SilverStripe\DiscovererBifrost\Processors\SearchResultsProcessor;
use TheSceneman\Bifaux\Bifaux;
use TheSceneman\Bifaux\Engine\MockSearchEngine;
use TheSceneman\Bifaux\Response\ResponseBuilder;

/**
 * The Bifaux fidelity contract: everything this module emits must be accepted by the REAL
 * discoverer-bifrost response pipeline. If these tests fail after a vendor upgrade, the wire
 * format has changed upstream.
 */
class BifrostContractTest extends SapphireTest
{

    private ?Bifaux $bifaux = null;

    public function testBuilderOutputPassesRealResultsProcessor(): void
    {
        $engine = new MockSearchEngine();
        $engine->addDocuments('test-main', [
            [
                'id' => 'page_1',
                'record_id' => '1',
                'record_base_class' => 'App\\Pages\\FakePage',
                'source_class' => 'App\\Pages\\FakePage',
                'title' => 'Apple pie recipe',
                'description' => 'A tasty apple dessert',
            ],
            [
                'id' => 'page_2',
                'record_id' => '2',
                'record_base_class' => 'App\\Pages\\FakePage',
                'source_class' => 'App\\Pages\\FakePage',
                'title' => 'Apple crumble guide',
                'description' => 'Winter warmer',
            ],
            [
                'id' => 'page_3',
                'record_id' => '3',
                'record_base_class' => 'App\\Pages\\FakePage',
                'source_class' => 'App\\Pages\\FakePage',
                'title' => 'Banana bread',
                'description' => 'A loaf guide',
            ],
        ]);

        // The decoded shape of a real outbound SearchRequest (see SearchRequestProcessor)
        $request = json_decode(json_encode([
            'query' => 'apple',
            'page' => [
                'current' => 1,
                'size' => 10,
            ],
            'result_fields' => [
                'record_base_class' => ['raw' => []],
                'record_id' => ['raw' => []],
                'id' => ['raw' => []],
                'title' => ['raw' => [], 'snippet' => ['size' => 100]],
            ],
            'record_analytics' => true,
        ]));

        $json = ResponseBuilder::create()->build($engine->search('test-main', $request));

        $results = Results::create(200, Query::create('apple'));
        SearchResultsProcessor::singleton()->getProcessedResults($results, json_decode($json));

        $records = $results->getRecords();
        $this->assertCount(2, $records);
        $this->assertSame(2, $records->getTotalItems());
        $this->assertEquals(1, $records->CurrentPage());

        $ids = [];

        foreach ($records as $record) {
            $ids[] = $record->Id->getRaw();
            // The three implicit fields must be present on every record
            $this->assertNotEmpty($record->RecordId->getRaw());
            $this->assertSame('App\\Pages\\FakePage', $record->RecordBaseClass->getRaw());
            // Snippet requested for title: matched term is highlighted
            $this->assertStringContainsString('<em>Apple</em>', $record->Title->getFormatted());
        }

        $this->assertEqualsCanonicalizing(['page_1', 'page_2'], $ids);
    }

    public function testFullStackThroughSearchService(): void
    {
        $documents = [];

        for ($i = 1; $i <= 25; $i++) {
            $inDefaultLocale = $i <= 15;

            $documents[] = [
                'id' => sprintf('page_%d', $i),
                'record_id' => (string) $i,
                'record_base_class' => 'App\\Pages\\FakePage',
                'title' => sprintf('Record %d', $i),
                'num' => $i,
                // Every third default-locale doc is multi-locale (array-valued field)
                'locale' => $inDefaultLocale
                    ? ($i % 3 === 0 ? ['en_NZ', 'mi_NZ'] : 'en_NZ')
                    : 'fr_FR',
            ];
        }

        $this->bifaux->addDocuments('main', $documents);

        $query = Query::create('record');
        $query->filter('locale', ['en_NZ', 'mi_NZ'], Criterion::IN);
        $query->addSort('num', Query::SORT_ASC);
        $query->setPagination(10, 10);
        $query->addResultField('title');
        $query->addResultField('title', 0, true);
        $query->addResultField('num');

        $results = SearchService::create()->search($query, 'main');

        $this->assertTrue($results->isSuccess());

        // Docs 1-15 match the locale filter (including the array-valued ones); page 2 of 10 = docs 11-15
        $records = $results->getRecords();
        $this->assertCount(5, $records);
        $this->assertSame(15, $records->getTotalItems());
        $this->assertEquals(2, $records->CurrentPage());
        $this->assertSame('11', $records->first()->RecordId->getRaw());

        // The captured outbound request is a real SearchRequest serialisation
        $lastRequest = $this->bifaux->getLastSearchRequest();
        $this->assertNotNull($lastRequest);
        $this->assertSame('record', $lastRequest->query);
        $this->assertSame(['en_NZ', 'mi_NZ'], (array) $lastRequest->filters->all[0]->locale);
        $this->assertSame(2, $lastRequest->page->current);
        $this->assertSame(10, $lastRequest->page->size);
    }

    public function testErrorResponseSurfacesAsUnsuccessfulResults(): void
    {
        $this->bifaux->addDocuments('main', [
            [
                'id' => 'page_1',
                'record_id' => '1',
                'record_base_class' => 'App\\Pages\\FakePage',
                'title' => 'Record 1',
            ],
        ]);

        // HTTP-level failure: vendor SearchAdaptor logs and returns Results(500) without throwing
        $this->bifaux->failNext(500);
        $results = SearchService::create()->search(Query::create('record'), 'main');
        $this->assertFalse($results->isSuccess());

        // Bifröst-level errors property on a 200: vendor processor throws, adaptor swallows
        $this->bifaux->failNext(200, ['Something went wrong']);
        $results = SearchService::create()->search(Query::create('record'), 'main');
        $this->assertFalse($results->isSuccess());

        // The failure queue is consumed: next search succeeds again
        $results = SearchService::create()->search(Query::create('record'), 'main');
        $this->assertTrue($results->isSuccess());
        $this->assertCount(1, $results->getRecords());
    }

    protected function setUp(): void
    {
        parent::setUp();

        // No Injector wiring: BifauxTestState did it all during parent::setUp()
        $this->bifaux = Bifaux::singleton();
    }

}
