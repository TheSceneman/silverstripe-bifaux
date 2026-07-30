<?php

namespace TheSceneman\Bifaux\Tests\Engine;

use SilverStripe\Dev\SapphireTest;
use stdClass;
use TheSceneman\Bifaux\Engine\MockSearchEngine;

class FacetTest extends SapphireTest
{

    private MockSearchEngine $engine;

    public function testValueFacetCountsOverFilteredSet(): void
    {
        $request = $this->request([
            'filters' => ['all' => [['type' => 'fruit']]],
            'facets' => [
                'colour' => [['type' => 'value', 'name' => 'Colour', 'size' => 10]],
            ],
        ]);

        $facets = $this->engine->search('test-main', $request)->getFacets();

        $this->assertArrayHasKey('colour', $facets);
        $this->assertSame('value', $facets['colour'][0]['type']);
        $this->assertSame('Colour', $facets['colour'][0]['name']);
        // 3 fruit docs: red x2, yellow x1 — the vegetable doc is filtered out
        $this->assertSame([
            ['value' => 'red', 'count' => 2],
            ['value' => 'yellow', 'count' => 1],
        ], $facets['colour'][0]['data']);
    }

    public function testValueFacetCountsArrayValuesPerElement(): void
    {
        $request = $this->request([
            'facets' => [
                'tags' => [['type' => 'value']],
            ],
        ]);

        $facets = $this->engine->search('test-main', $request)->getFacets();

        $data = $facets['tags'][0]['data'];
        $counts = array_column($data, 'count', 'value');
        $this->assertSame(3, $counts['sweet']);
        $this->assertSame(1, $counts['sour']);
    }

    public function testValueFacetRespectsSizeLimit(): void
    {
        $request = $this->request([
            'facets' => [
                'colour' => [['type' => 'value', 'size' => 1]],
            ],
        ]);

        $facets = $this->engine->search('test-main', $request)->getFacets();

        $this->assertCount(1, $facets['colour'][0]['data']);
        // Highest count first
        $this->assertSame('red', $facets['colour'][0]['data'][0]['value']);
    }

    public function testRangeFacetBuckets(): void
    {
        $request = $this->request([
            'facets' => [
                'weight' => [
                    [
                        'type' => 'range',
                        'name' => 'Weight',
                        'ranges' => [
                            ['from' => 0, 'to' => 100],
                            ['from' => 100, 'to' => 200],
                            ['from' => 200],
                        ],
                    ],
                ],
            ],
        ]);

        $facets = $this->engine->search('test-main', $request)->getFacets();

        $this->assertSame('range', $facets['weight'][0]['type']);
        $this->assertSame([
            ['from' => 0, 'to' => 100, 'count' => 2],
            ['from' => 100, 'to' => 200, 'count' => 1],
            ['from' => 200, 'count' => 1],
        ], $facets['weight'][0]['data']);
    }

    public function testNoFacetsRequestedYieldsNone(): void
    {
        $result = $this->engine->search('test-main', $this->request([]));

        $this->assertSame([], $result->getFacets());
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->engine = new MockSearchEngine();
        $this->engine->addDocuments('test-main', [
            ['id' => 'a', 'type' => 'fruit', 'colour' => 'red', 'weight' => 50, 'tags' => ['sweet']],
            ['id' => 'b', 'type' => 'fruit', 'colour' => 'red', 'weight' => 80, 'tags' => ['sweet', 'sour']],
            ['id' => 'c', 'type' => 'fruit', 'colour' => 'yellow', 'weight' => 150, 'tags' => ['sweet']],
            ['id' => 'd', 'type' => 'vegetable', 'colour' => 'green', 'weight' => 250, 'tags' => []],
        ]);
    }

    private function request(array $request): stdClass
    {
        return json_decode(json_encode(array_merge(['query' => ''], $request)));
    }

}
