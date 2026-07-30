<?php

namespace TheSceneman\Bifaux\Engine;

use SilverStripe\Dev\TestOnly;

/**
 * The computed outcome of one mock search: projected documents for the requested page, page
 * metadata, and any computed facets. Consumed by ResponseBuilder.
 */
class EngineResult implements TestOnly
{

    private string $engineName;

    /**
     * @var array<int, array<string, array<string, mixed>>>
     */
    private array $documents;

    /**
     * @var array{current: int, size: int, total_pages: int, total_results: int}
     */
    private array $page;

    /**
     * @var array<string, array<int, array<string, mixed>>>
     */
    private array $facets;

    /**
     * @param array<int, array<string, array<string, mixed>>> $documents projected documents,
     *        each field as ['raw' => ..., 'snippet' => ...]
     * @param array{current: int, size: int, total_pages: int, total_results: int} $page
     * @param array<string, array<int, array<string, mixed>>> $facets
     */
    public function __construct(string $engineName, array $documents, array $page, array $facets = [],)
    {
        $this->engineName = $engineName;
        $this->documents = $documents;
        $this->page = $page;
        $this->facets = $facets;
    }

    public function getEngineName(): string
    {
        return $this->engineName;
    }

    /**
     * @return array<int, array<string, array<string, mixed>>>
     */
    public function getDocuments(): array
    {
        return $this->documents;
    }

    /**
     * @return array{current: int, size: int, total_pages: int, total_results: int}
     */
    public function getPage(): array
    {
        return $this->page;
    }

    /**
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function getFacets(): array
    {
        return $this->facets;
    }

}
