<?php

namespace TheSceneman\Bifaux;

use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Discoverer\Service\SearchService;
use stdClass;
use TheSceneman\Bifaux\Dev\BifauxDevMode;
use TheSceneman\Bifaux\Documents\DataObjectDocumentSource;
use TheSceneman\Bifaux\Documents\FixtureDocumentSource;
use TheSceneman\Bifaux\Documents\GeneratedDocumentSource;
use TheSceneman\Bifaux\Engine\MockSearchEngine;
use TheSceneman\Bifaux\Response\FailureQueue;
use TheSceneman\Bifaux\Schema\IndexSchemaService;
use TheSceneman\Bifaux\Testing\CollectingLogger;

/**
 * The Bifaux facade: one object holding the mock engine, the failure queue and every captured
 * request. Registered as an Injector singleton, so SapphireTest's per-test Injector reset gives
 * test isolation for free.
 *
 * Seeding methods take the INDEX SUFFIX from your yml config (e.g. 'main'), not the
 * environmentized engine name.
 *
 * Primarily a testing tool, but not TestOnly: BifauxDevMode can also put it in front of a dev
 * browser session, for prototyping against a Bifröst that does not exist yet.
 */
class Bifaux
{

    use Configurable;
    use Injectable;

    /**
     * Documents auto-generated per includeClasses entry when an un-seeded engine is searched
     * (the zero-config path). Set to 0 to disable auto-seeding entirely.
     */
    private static int $default_documents_per_class = 10;

    private MockSearchEngine $engine;

    private FailureQueue $failureQueue;

    private ?CollectingLogger $logger = null;

    /**
     * @var array<int, array{method: string, path: string, engine: ?string, endpoint: ?string, body: ?stdClass}>
     */
    private array $requests = [];

    /**
     * Engine names that were explicitly seeded (even with zero documents) — suppresses
     * auto-seeding for those engines
     *
     * @var array<string, bool>
     */
    private array $seeded = [];

    public function __construct()
    {
        $this->engine = new MockSearchEngine();
        $this->failureQueue = new FailureQueue();
    }

    /**
     * Seed explicit documents (snake_case field arrays) into an index
     *
     * @param array<int, array<string, mixed>> $documents
     */
    public function addDocuments(string $index, array $documents): static
    {
        $engineName = $this->resolveEngineName($index);
        $this->engine->addDocuments($engineName, FixtureDocumentSource::create()->fromArray($documents));
        $this->seeded[$engineName] = true;

        return $this;
    }

    /**
     * Seed documents from a .json or .yml fixture file
     */
    public function addDocumentsFromFile(string $index, string $path): static
    {
        $engineName = $this->resolveEngineName($index);
        $this->engine->addDocuments($engineName, FixtureDocumentSource::create()->fromFile($path));
        $this->seeded[$engineName] = true;

        return $this;
    }

    /**
     * Seed documents built from real DataObjects through Forager's own document pipeline.
     * Pass specific objects, or null to seed every object of the index's included classes
     * currently in the (test) database.
     *
     * @param iterable<\SilverStripe\ORM\DataObject>|null $objects
     */
    public function seedFromDataObjects(string $index = 'main', ?iterable $objects = null): static
    {
        $source = DataObjectDocumentSource::create();

        $documents = $objects === null
            ? $source->fromAllInIndex(IndexSchemaService::create()->getSchema($index))
            : $source->fromDataObjects($objects);

        $engineName = $this->resolveEngineName($index);
        $this->engine->addDocuments($engineName, $documents);
        $this->seeded[$engineName] = true;

        return $this;
    }

    /**
     * Seed deterministic generated documents for one class, straight from the index schema
     */
    public function generateDocuments(string $index, string $class, int $count): static
    {
        $schema = IndexSchemaService::create()->getSchema($index);
        $engineName = $this->resolveEngineName($index);

        $this->engine->addDocuments(
            $engineName,
            GeneratedDocumentSource::create()->generate($schema, $class, $count)
        );
        $this->seeded[$engineName] = true;

        return $this;
    }

    /**
     * Queue a simulated failure for the next request: a non-2xx HTTP status, and/or a Bifröst
     * `errors` payload (which makes the vendor processor reject even a 200)
     */
    public function failNext(int $status = 500, array $errors = []): static
    {
        $this->failureQueue->push($status, $errors);

        return $this;
    }

    /**
     * @return array<int, array{method: string, path: string, engine: ?string, endpoint: ?string, body: ?stdClass}>
     */
    public function getRequests(): array
    {
        return $this->requests;
    }

    /**
     * The decoded JSON body of the most recent search request — assert on what your site
     * actually sent (filters, sorts, pagination, result fields)
     */
    public function getLastSearchRequest(): ?stdClass
    {
        foreach (array_reverse($this->requests) as $request) {
            if ($request['endpoint'] === 'search') {
                return $request['body'];
            }
        }

        return null;
    }

    public function reset(): void
    {
        $this->engine->reset();
        $this->failureQueue->reset();
        $this->requests = [];
        $this->seeded = [];
        $this->logger?->reset();
    }

    public function setLogger(CollectingLogger $logger): static
    {
        $this->logger = $logger;

        return $this;
    }

    /**
     * Warnings the vendor adaptor logged instead of throwing — assert on these when testing
     * failure handling
     *
     * @return array<int, array{level: mixed, message: string, context: array}>
     */
    public function getLogRecords(): array
    {
        return $this->logger?->getRecords() ?? [];
    }

    /**
     * @return string[]
     */
    public function getLogMessages(): array
    {
        return $this->logger?->getMessages() ?? [];
    }

    public function getEngine(): MockSearchEngine
    {
        return $this->engine;
    }

    public function getFailureQueue(): FailureQueue
    {
        return $this->failureQueue;
    }

    public function captureRequest(
        string $method,
        string $path,
        ?string $engine,
        ?string $endpoint,
        ?stdClass $body,
    ): void {
        $this->requests[] = [
            'method' => $method,
            'path' => $path,
            'engine' => $engine,
            'endpoint' => $endpoint,
            'body' => $body,
        ];
    }

    /**
     * Zero-config support: when a search hits an engine nothing has seeded, generate documents
     * for every class in the matching index's schema
     */
    public function autoSeedIfEmpty(string $engineName): void
    {
        if (isset($this->seeded[$engineName]) || $this->engine->hasDocuments($engineName)) {
            return;
        }

        $index = $this->resolveIndexSuffix($engineName);

        if ($index === null) {
            return;
        }

        // In dev mock mode, prefer the project's own content (database or fixture files) over
        // placeholders. No-ops — and falls through to generation below — outside dev mode.
        if (BifauxDevMode::create()->seed($this, $index)) {
            return;
        }

        $count = (int) static::config()->get('default_documents_per_class');

        if ($count < 1) {
            return;
        }

        $schema = IndexSchemaService::create()->getSchema($index);
        $source = GeneratedDocumentSource::create();

        foreach ($schema->getClasses() as $class) {
            $this->engine->addDocuments($engineName, $source->generate($schema, $class, $count));
        }
    }

    public function resolveEngineName(string $index): string
    {
        return SearchService::singleton()->environmentizeIndex($index);
    }

    private function resolveIndexSuffix(string $engineName): ?string
    {
        foreach (IndexSchemaService::create()->getIndexSuffixes() as $suffix) {
            if ($this->resolveEngineName($suffix) === $engineName) {
                return $suffix;
            }
        }

        return null;
    }

}
