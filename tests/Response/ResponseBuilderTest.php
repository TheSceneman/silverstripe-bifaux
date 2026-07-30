<?php

namespace TheSceneman\Bifaux\Tests\Response;

use SilverStripe\Dev\SapphireTest;
use SilverStripe\Discoverer\Query\Query;
use SilverStripe\Discoverer\Service\Results\Results;
use SilverStripe\DiscovererBifrost\Processors\SearchResultsProcessor;
use TheSceneman\Bifaux\Engine\EngineResult;
use TheSceneman\Bifaux\Response\FailureQueue;
use TheSceneman\Bifaux\Response\ResponseBuilder;

class ResponseBuilderTest extends SapphireTest
{

    public function testEmitsAllRequiredMetaFields(): void
    {
        $result = new EngineResult('test-main', [], [
            'current' => 1,
            'size' => 10,
            'total_pages' => 0,
            'total_results' => 0,
        ]);

        $response = json_decode(ResponseBuilder::create()->build($result));

        $this->assertSame('test-main', $response->meta->engine->name);
        $this->assertSame('default', $response->meta->engine->type);
        $this->assertSame('mock-request-1', $response->meta->request_id);
        $this->assertSame(2, $response->meta->precision);
        $this->assertSame([], $response->meta->alerts);
        $this->assertSame([], $response->meta->warnings);
        $this->assertSame(1, $response->meta->page->current);
        $this->assertSame(10, $response->meta->page->size);
        $this->assertSame(0, $response->meta->page->total_pages);
        $this->assertSame(0, $response->meta->page->total_results);
        $this->assertSame([], $response->results);
        $this->assertFalse(property_exists($response, 'facets'));
        $this->assertFalse(property_exists($response, 'errors'));
    }

    public function testRequestIdSequenceIsDeterministic(): void
    {
        $result = new EngineResult('test-main', [], [
            'current' => 1,
            'size' => 10,
            'total_pages' => 0,
            'total_results' => 0,
        ]);

        $builder = ResponseBuilder::create();

        $first = json_decode($builder->build($result))->meta->request_id;
        $second = json_decode($builder->build($result))->meta->request_id;

        $this->assertSame('mock-request-1', $first);
        $this->assertSame('mock-request-2', $second);
        $this->assertSame('explicit-id', json_decode($builder->build($result, 'explicit-id'))->meta->request_id);
    }

    /**
     * The heart of the contract: builder output for zero-result, multi-page and faceted
     * engine outcomes is accepted by the REAL vendor results processor.
     */
    public function testOutputsPassRealResultsProcessor(): void
    {
        $scenarios = [
            'zero results' => new EngineResult('test-main', [], [
                'current' => 1,
                'size' => 10,
                'total_pages' => 0,
                'total_results' => 0,
            ]),
            'multi-page' => new EngineResult('test-main', [
                [
                    'id' => ['raw' => 'page_11'],
                    'title' => ['raw' => 'Record 11', 'snippet' => '<em>Record</em> 11'],
                ],
            ], [
                'current' => 2,
                'size' => 1,
                'total_pages' => 25,
                'total_results' => 25,
            ]),
            'faceted' => new EngineResult(
                'test-main',
                [
                    ['id' => ['raw' => 'page_1'], 'locale' => ['raw' => ['en_NZ', 'mi_NZ']]],
                ],
                [
                    'current' => 1,
                    'size' => 10,
                    'total_pages' => 1,
                    'total_results' => 1,
                ],
                [
                    'locale' => [
                        [
                            'type' => 'value',
                            'name' => 'Locale',
                            'data' => [
                                ['value' => 'en_NZ', 'count' => 1],
                                ['value' => 'mi_NZ', 'count' => 1],
                            ],
                        ],
                    ],
                ]
            ),
        ];

        foreach ($scenarios as $label => $engineResult) {
            $json = ResponseBuilder::create()->build($engineResult);
            $results = Results::create(200, Query::create('record'));

            // Throws (failing this test) if the vendor processor rejects the document
            SearchResultsProcessor::singleton()->getProcessedResults($results, json_decode($json));

            $this->assertCount(
                count($engineResult->getDocuments()),
                $results->getRecords(),
                sprintf('Scenario "%s" record count', $label)
            );
        }

        // Faceted scenario surfaced its facet through the vendor pipeline
        $json = ResponseBuilder::create()->build($scenarios['faceted']);
        $results = Results::create(200, Query::create('record'));
        SearchResultsProcessor::singleton()->getProcessedResults($results, json_decode($json));
        $this->assertCount(1, $results->getFacets());

        // Array-valued raw field survives the round trip
        $record = $results->getRecords()->first();
        $this->assertSame(['en_NZ', 'mi_NZ'], $record->Locale->getRaw());
    }

    public function testFailureQueueIsFifoAndConsumable(): void
    {
        $queue = new FailureQueue();

        $this->assertNull($queue->pop());

        $queue->push(500);
        $queue->push(200, ['Custom error']);

        $first = $queue->pop();
        $this->assertSame(500, $first['status']);
        $this->assertSame(['Bifaux simulated failure'], $first['errors']);

        $second = $queue->pop();
        $this->assertSame(200, $second['status']);
        $this->assertSame(['Custom error'], $second['errors']);

        $this->assertNull($queue->pop());

        $queue->push(503);
        $queue->reset();
        $this->assertNull($queue->pop());
    }

    protected function setUp(): void
    {
        parent::setUp();

        ResponseBuilder::resetSequence();
    }

}
