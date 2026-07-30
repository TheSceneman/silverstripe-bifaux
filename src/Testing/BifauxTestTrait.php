<?php

namespace TheSceneman\Bifaux\Testing;

use stdClass;
use TheSceneman\Bifaux\Bifaux;

/**
 * Optional convenience wrappers around the Bifaux facade.
 *
 * You do NOT need this trait: BifauxTestState wires the mock into every SapphireTest, and an
 * un-seeded index auto-seeds itself from your yml config. Use these helpers when a test needs
 * specific documents, simulated failures, or assertions about the outbound request.
 */
trait BifauxTestTrait
{

    public function bifaux(): Bifaux
    {
        return Bifaux::singleton();
    }

    /**
     * Explicit documents (snake_case field arrays), or a path to a .json/.yml fixture file
     *
     * @param array<int, array<string, mixed>>|string $documentsOrPath
     */
    public function seedBifaux(string $index, array|string $documentsOrPath): Bifaux
    {
        return is_string($documentsOrPath)
            ? $this->bifaux()->addDocumentsFromFile($index, $documentsOrPath)
            : $this->bifaux()->addDocuments($index, $documentsOrPath);
    }

    /**
     * Build documents from real DataObjects through Forager's own pipeline (so `property`
     * getters and updateSearchAttributes hooks run). Pass null to use every object of the
     * index's classes in the test database.
     *
     * @param iterable<\SilverStripe\ORM\DataObject>|null $objects
     */
    public function seedBifauxFromDataObjects(string $index = 'main', ?iterable $objects = null): Bifaux
    {
        return $this->bifaux()->seedFromDataObjects($index, $objects);
    }

    /**
     * Deterministic documents generated from the index schema
     */
    public function seedBifauxGenerated(string $index, string $class, int $count): Bifaux
    {
        return $this->bifaux()->generateDocuments($index, $class, $count);
    }

    /**
     * Make the next Bifröst request fail. A non-2xx status exercises the adaptor's HTTP failure
     * path; passing errors makes even a 200 fail validation.
     */
    public function failNextBifauxRequest(int $status = 500, array $errors = []): Bifaux
    {
        return $this->bifaux()->failNext($status, $errors);
    }

    /**
     * The decoded JSON body your site actually sent — assert on filters, sorts, pagination
     */
    public function getLastBifauxRequest(): ?stdClass
    {
        return $this->bifaux()->getLastSearchRequest();
    }

    /**
     * Discard all seeded documents, queued failures and captured requests mid-test
     */
    public function resetBifaux(): void
    {
        $this->bifaux()->reset();
    }

}
