<?php

namespace TheSceneman\Bifaux\Testing;

use Psr\Log\LoggerInterface;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Dev\State\TestState;
use SilverStripe\Discoverer\Query\Facet\FacetAdaptor as FacetAdaptorInterface;
use SilverStripe\Discoverer\Query\Filter\CriteriaAdaptor as CriteriaAdaptorInterface;
use SilverStripe\Discoverer\Query\Filter\CriterionAdaptor as CriterionAdaptorInterface;
use SilverStripe\Discoverer\Service\Interfaces\ProcessAnalyticsAdaptor as ProcessAnalyticsAdaptorInterface;
use SilverStripe\Discoverer\Service\Interfaces\QuerySuggestionAdaptor as QuerySuggestionAdaptorInterface;
use SilverStripe\Discoverer\Service\Interfaces\SearchAdaptor as SearchAdaptorInterface;
use SilverStripe\Discoverer\Service\Interfaces\SpellingSuggestionAdaptor as SpellingSuggestionAdaptorInterface;
use SilverStripe\DiscovererBifrost\Query\Facet\FacetAdaptor;
use SilverStripe\DiscovererBifrost\Query\Filter\CriteriaAdaptor;
use SilverStripe\DiscovererBifrost\Query\Filter\CriterionAdaptor;
use SilverStripe\DiscovererBifrost\Service\Adaptors\ProcessAnalyticsAdaptor;
use SilverStripe\DiscovererBifrost\Service\Adaptors\QuerySuggestionAdaptor;
use SilverStripe\DiscovererBifrost\Service\Adaptors\SearchAdaptor;
use SilverStripe\DiscovererBifrost\Service\Adaptors\SpellingSuggestionAdaptor;
use SilverStripe\Forager\DataObject\DataObjectBatchProcessor;
use SilverStripe\Forager\Interfaces\IndexingInterface;
use SilverStripe\Forager\Service\IndexConfiguration;
use Silverstripe\Search\Client\Client;
use TheSceneman\Bifaux\Bifaux;
use TheSceneman\Bifaux\Client\BifauxClientFactory;
use TheSceneman\Bifaux\Dev\BifauxDevMode;
use TheSceneman\Bifaux\Service\NullBatchProcessor;
use TheSceneman\Bifaux\Service\NullIndexingService;

/**
 * Wires Bifaux into every SapphireTest automatically — this is what makes the module a drop-in.
 *
 * Registration happens in PHP rather than yml on purpose: the vendor's own Injector blocks for
 * these adaptors and for the search client are gated behind `Only: envvarset:
 * BIFROST_QUERY_API_KEY`, which is never set in CI. Without re-declaring them here you'd get
 * discoverer's base adaptors, which throw BadMethodCallException on any search.
 *
 * Isolation is free: SapphireTest nests the kernel (and Injector) per test before state setUp
 * runs, so every registration below is discarded on tear down.
 */
class BifauxTestState implements TestState
{

    /**
     * Bifröst adaptor implementations, keyed by the discoverer interface they satisfy. These
     * mirror discoverer-bifrost's _config/adaptors.yml exactly.
     */
    private const array ADAPTORS = [
        SearchAdaptorInterface::class => SearchAdaptor::class,
        QuerySuggestionAdaptorInterface::class => QuerySuggestionAdaptor::class,
        SpellingSuggestionAdaptorInterface::class => SpellingSuggestionAdaptor::class,
        ProcessAnalyticsAdaptorInterface::class => ProcessAnalyticsAdaptor::class,
        CriteriaAdaptorInterface::class => CriteriaAdaptor::class,
        CriterionAdaptorInterface::class => CriterionAdaptor::class,
        FacetAdaptorInterface::class => FacetAdaptor::class,
    ];

    public function setUp(SapphireTest $test): void
    {
        $injector = Injector::inst();

        // Dev mock mode is gated on `environment: dev`, which does NOT exclude test runs — a
        // developer's machine runs its tests in the dev environment type. Left on, its seeding
        // would reach into the developer's own database from inside a test. SapphireTest nests
        // config per test, so this is restored on tear down like everything else here.
        Config::modify()->set(BifauxDevMode::class, 'enabled', false);

        // Deterministic engine names without requiring any env file. Bifaux and the vendor
        // adaptor both derive engine names from SearchService, so they always agree.
        Environment::setEnv('BIFROST_ENGINE_PREFIX', 'test');

        // Warnings from the vendor adaptor are collected rather than printed, and stay
        // assertable via Bifaux::getLogRecords()
        $logger = new CollectingLogger();
        $injector->registerService($logger, LoggerInterface::class . '.errorhandler');

        // Lets Forager build documents from real DataObjects with no Bifröst credentials
        $injector->registerService(new NullIndexingService(), IndexingInterface::class);

        // Writing a fixture whose class is indexable would otherwise queue real indexing jobs.
        // Bifaux mocks the query side only — see NullBatchProcessor.
        $injector->registerService(
            new NullBatchProcessor(IndexConfiguration::singleton()),
            DataObjectBatchProcessor::class
        );

        $injector->registerService(
            (new BifauxClientFactory())->create(Client::class . '.searchClient'),
            Client::class . '.searchClient'
        );

        // Adaptors are created through the Injector so the client/logger above are injected
        foreach (self::ADAPTORS as $interface => $implementation) {
            $injector->registerService($injector->create($implementation), $interface);
        }

        Bifaux::singleton()->setLogger($logger);
    }

    public function tearDown(SapphireTest $test): void
    {
        // Kernel un-nesting discards the Injector, and with it every service above
    }

    /**
     * Native parameter types are omitted deliberately: TestState declares these untyped, and
     * narrowing a parameter type in an implementation is a fatal error.
     *
     * @param string $class
     */
    public function setUpOnce($class): void
    {
    }

    /**
     * @param string $class
     */
    public function tearDownOnce($class): void
    {
    }

}
