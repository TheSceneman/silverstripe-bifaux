<?php

namespace TheSceneman\Bifaux\Response;

use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Dev\TestOnly;
use stdClass;
use TheSceneman\Bifaux\Engine\EngineResult;

/**
 * Builds a complete Bifröst SearchResponse JSON document from an EngineResult. Every field
 * required by discoverer-bifrost's SearchResultsProcessor::validateResponse() is always
 * present: meta.request_id, meta.engine.name, and the full meta.page block.
 */
class ResponseBuilder implements TestOnly
{

    use Injectable;

    private static int $sequence = 0;

    public function build(EngineResult $result, ?string $requestId = null): string
    {
        if ($requestId === null) {
            self::$sequence++;
            $requestId = sprintf('mock-request-%d', self::$sequence);
        }

        $results = [];

        foreach ($result->getDocuments() as $document) {
            // A document with no projected fields must still encode as a JSON object
            $results[] = $document ?: new stdClass();
        }

        $payload = [
            'meta' => [
                'alerts' => [],
                'warnings' => [],
                'precision' => 2,
                'engine' => [
                    'name' => $result->getEngineName(),
                    'type' => 'default',
                ],
                'page' => $result->getPage(),
                'request_id' => $requestId,
            ],
            'results' => $results,
        ];

        if ($result->getFacets()) {
            $payload['facets'] = $result->getFacets();
        }

        return json_encode($payload, JSON_THROW_ON_ERROR);
    }

    public static function resetSequence(): void
    {
        self::$sequence = 0;
    }

}
