<?php

namespace TheSceneman\Bifaux\Tests\Testing;

use Psr\Log\LoggerInterface;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Discoverer\Query\Filter\Criterion;
use SilverStripe\Discoverer\Query\Query;
use SilverStripe\Discoverer\Service\Interfaces\SearchAdaptor as SearchAdaptorInterface;
use SilverStripe\Discoverer\Service\SearchService;
use SilverStripe\DiscovererBifrost\Service\Adaptors\SearchAdaptor as BifrostSearchAdaptor;
use SilverStripe\Forager\Service\IndexConfiguration;
use TheSceneman\Bifaux\Bifaux;
use TheSceneman\Bifaux\Testing\BifauxTestTrait;
use TheSceneman\Bifaux\Testing\CollectingLogger;
use TheSceneman\Bifaux\Tests\Support\TestRecord;

/**
 * The module's public API, exercised the way a consuming project would use it. Note there is no
 * Injector wiring in setUp() — BifauxTestState does all of it.
 */
class BifauxTestTraitTest extends SapphireTest
{

    use BifauxTestTrait;

    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        TestRecord::class,
    ];

    public function testStateWiresBifrostAdaptorsAndLogger(): void
    {
        // Without Bifaux's state these would be discoverer's throwing base adaptors
        $this->assertInstanceOf(
            BifrostSearchAdaptor::class,
            Injector::inst()->get(SearchAdaptorInterface::class)
        );
        $this->assertInstanceOf(
            CollectingLogger::class,
            Injector::inst()->get(LoggerInterface::class . '.errorhandler')
        );
    }

    public function testSeedExplicitDocuments(): void
    {
        $this->seedBifaux('main', [
            ['id' => 'r_1', 'record_id' => '1', 'record_base_class' => 'X', 'title' => 'Apple pie'],
            ['id' => 'r_2', 'record_id' => '2', 'record_base_class' => 'X', 'title' => 'Banana bread'],
        ]);

        $results = SearchService::create()->search(Query::create('apple'), 'main');

        $this->assertTrue($results->isSuccess());
        $this->assertCount(1, $results->getRecords());
        $this->assertSame('Apple pie', $results->getRecords()->first()->Title->getRaw());
    }

    public function testSeedFromFixtureFile(): void
    {
        $this->seedBifaux('main', __DIR__ . '/../Documents/fixtures/documents.json');

        $results = SearchService::create()->search(Query::create('fixture'), 'main');

        $this->assertCount(2, $results->getRecords());
    }

    public function testSeedGeneratedFromSchema(): void
    {
        $this->seedBifauxGenerated('main', TestRecord::class, 3);

        $results = SearchService::create()->search(Query::create('mock'), 'main');

        $this->assertCount(3, $results->getRecords());
        $this->assertStringStartsWith('Mock TestRecord', $results->getRecords()->first()->Title->getRaw());
    }

    public function testSeedFromDataObjectsRunsRealFieldPipeline(): void
    {
        $record = TestRecord::create();
        $record->Title = 'Apple pie recipe';
        $record->Summary = 'Dessert';
        $record->Locale = 'mi_NZ';
        $record->write();

        $this->seedBifauxFromDataObjects('main');

        $query = Query::create('apple');
        // The locale value came from the object's real getLocaleForSearch()
        $query->filter('locale', ['mi_NZ'], Criterion::IN);

        $results = SearchService::create()->search($query, 'main');

        $this->assertCount(1, $results->getRecords());
        $this->assertSame('Apple pie recipe', $results->getRecords()->first()->Title->getRaw());
    }

    public function testCapturedRequestExposesWhatTheSiteSent(): void
    {
        $this->seedBifaux('main', [['id' => 'r_1', 'title' => 'Apple']]);

        $query = Query::create('apple');
        $query->filter('locale', ['en_NZ', 'mi_NZ'], Criterion::IN);
        $query->addSort('title', Query::SORT_ASC);
        $query->setPagination(5, 5);

        SearchService::create()->search($query, 'main');

        $request = $this->getLastBifauxRequest();
        $this->assertSame('apple', $request->query);
        $this->assertSame(['en_NZ', 'mi_NZ'], (array) $request->filters->all[0]->locale);
        $this->assertSame('asc', $request->sort[0]->title);
        $this->assertSame(2, $request->page->current);
        $this->assertSame(5, $request->page->size);
    }

    public function testFailureIsLoggedNotThrown(): void
    {
        $this->seedBifaux('main', [['id' => 'r_1', 'title' => 'Apple']]);
        $this->failNextBifauxRequest(500);

        $results = SearchService::create()->search(Query::create('apple'), 'main');

        $this->assertFalse($results->isSuccess());
        // The vendor adaptor logged rather than threw, and Bifaux kept the message assertable
        $this->assertNotEmpty($this->bifaux()->getLogMessages());
        $this->assertStringContainsString('500', $this->bifaux()->getLogMessages()[0]);
    }

    public function testResetClearsState(): void
    {
        $this->seedBifaux('main', [['id' => 'r_1', 'title' => 'Apple']]);
        SearchService::create()->search(Query::create('apple'), 'main');

        $this->assertNotEmpty($this->bifaux()->getRequests());

        $this->resetBifaux();

        $this->assertSame([], $this->bifaux()->getRequests());
        $this->assertNull($this->getLastBifauxRequest());
    }

    /**
     * Isolation guard, part 1: seed a document and leave it behind
     */
    public function testIsolationFirstTestSeeds(): void
    {
        $this->seedBifaux('main', [['id' => 'leaked', 'title' => 'Leaked document']]);

        $results = SearchService::create()->search(Query::create('leaked'), 'main');
        $this->assertCount(1, $results->getRecords());
    }

    /**
     * Isolation guard, part 2: the previous test's documents must not be visible here. With
     * auto-seeding disabled, a fresh engine means zero results.
     */
    public function testIsolationSecondTestSeesNothing(): void
    {
        Config::modify()->set(Bifaux::class, 'default_documents_per_class', 0);

        $results = SearchService::create()->search(Query::create('leaked'), 'main');

        $this->assertTrue($results->isSuccess());
        $this->assertCount(0, $results->getRecords());
    }

    protected function setUp(): void
    {
        parent::setUp();

        Config::modify()->set(IndexConfiguration::class, 'indexes', [
            'main' => [
                'includeClasses' => [
                    TestRecord::class => [
                        'fields' => [
                            'title' => true,
                            'summary' => ['property' => 'Summary'],
                            'locale' => ['property' => 'getLocaleForSearch'],
                        ],
                    ],
                ],
            ],
        ]);
    }

}
