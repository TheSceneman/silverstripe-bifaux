<?php

namespace TheSceneman\Bifaux\Tests\Engine;

use SilverStripe\Dev\SapphireTest;
use stdClass;
use TheSceneman\Bifaux\Engine\MockSearchEngine;

/**
 * result_fields projection: field selection, raw size truncation, snippet highlighting and
 * fallback.
 */
class SnippetTest extends SapphireTest
{

    private MockSearchEngine $engine;

    public function testOnlyRequestedFieldsAreReturned(): void
    {
        $result = $this->engine->search('test-main', $this->request('apple', [
            'title' => ['raw' => new stdClass()],
        ]));

        $document = $result->getDocuments()[0];
        $this->assertArrayHasKey('title', $document);
        $this->assertArrayNotHasKey('summary', $document);
        $this->assertArrayNotHasKey('id', $document);
    }

    public function testWithoutResultFieldsEverythingIsReturnedRaw(): void
    {
        $result = $this->engine->search('test-main', $this->request('apple', null));

        $document = $result->getDocuments()[0];
        $this->assertSame('Apple pie with apple sauce', $document['title']['raw']);
        $this->assertSame('page_1', $document['id']['raw']);
        $this->assertArrayNotHasKey('snippet', $document['title']);
    }

    public function testRawSizeTruncates(): void
    {
        $result = $this->engine->search('test-main', $this->request('apple', [
            'title' => ['raw' => ['size' => 9]],
        ]));

        $this->assertSame('Apple pie', $result->getDocuments()[0]['title']['raw']);
    }

    public function testSnippetHighlightsMatchedTokens(): void
    {
        $result = $this->engine->search('test-main', $this->request('apple', [
            'title' => ['snippet' => new stdClass()],
        ]));

        $this->assertSame(
            '<em>Apple</em> pie with <em>apple</em> sauce',
            $result->getDocuments()[0]['title']['snippet']
        );
    }

    public function testSnippetTruncatesBeforeHighlighting(): void
    {
        $result = $this->engine->search('test-main', $this->request('apple', [
            'title' => ['snippet' => ['size' => 9]],
        ]));

        $this->assertSame('<em>Apple</em> pie', $result->getDocuments()[0]['title']['snippet']);
    }

    /**
     * A snippet-only field with nothing to highlight is omitted, not returned as null. A null
     * snippet with no raw component would build a discoverer Field(null, null), and
     * Field::forTemplate() is typed to return a string — it throws on render.
     */
    public function testUnmatchedSnippetOnlyFieldIsOmitted(): void
    {
        $result = $this->engine->search('test-main', $this->request('apple', [
            'summary' => ['snippet' => new stdClass()],
        ]));

        // Doc 2 matches on title only; its summary contains no token and no fallback was asked for
        $documents = $result->getDocuments();
        $this->assertArrayNotHasKey('summary', $documents[1]);
    }

    /**
     * The regression that real page content exposed: an empty string field requested as a
     * snippet must not produce a field at all.
     */
    public function testEmptyStringSnippetFieldIsOmitted(): void
    {
        $engine = new MockSearchEngine();
        $engine->addDocuments('test-main', [
            ['id' => 'page_1', 'title' => 'Region landing page', 'elemental_area' => ''],
        ]);

        $result = $engine->search('test-main', $this->request('region', [
            'title' => ['raw' => new stdClass()],
            'elemental_area' => ['snippet' => ['size' => 160]],
        ]));

        $document = $result->getDocuments()[0];
        $this->assertArrayHasKey('title', $document);
        $this->assertArrayNotHasKey('elemental_area', $document);
    }

    public function testNullValuedFieldIsOmitted(): void
    {
        $engine = new MockSearchEngine();
        $engine->addDocuments('test-main', [
            ['id' => 'page_1', 'title' => 'Apple', 'description' => null],
        ]);

        $result = $engine->search('test-main', $this->request('apple', [
            'description' => ['raw' => new stdClass()],
        ]));

        $this->assertArrayNotHasKey('description', $result->getDocuments()[0]);
    }

    public function testSnippetFallsBackToPlainTextWhenRequested(): void
    {
        $result = $this->engine->search('test-main', $this->request('crumble', [
            'summary' => ['snippet' => ['size' => 100, 'fallback' => true]],
        ]));

        // 'crumble' appears only in doc 2's title; summary snippet falls back to plain text
        $this->assertSame('Winter warmer', $result->getDocuments()[0]['summary']['snippet']);
    }

    public function testRawAndSnippetTogether(): void
    {
        $result = $this->engine->search('test-main', $this->request('apple', [
            'title' => ['raw' => new stdClass(), 'snippet' => new stdClass()],
        ]));

        $document = $result->getDocuments()[0];
        $this->assertSame('Apple pie with apple sauce', $document['title']['raw']);
        $this->assertSame('<em>Apple</em> pie with <em>apple</em> sauce', $document['title']['snippet']);
    }

    public function testNonStringValuesNeverSnippet(): void
    {
        $result = $this->engine->search('test-main', $this->request('apple', [
            'num' => ['raw' => new stdClass(), 'snippet' => new stdClass()],
        ]));

        $document = $result->getDocuments()[0];
        $this->assertSame(1, $document['num']['raw']);
        $this->assertArrayNotHasKey('snippet', $document['num']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->engine = new MockSearchEngine();
        $this->engine->addDocuments('test-main', [
            [
                'id' => 'page_1',
                'num' => 1,
                'title' => 'Apple pie with apple sauce',
                'summary' => 'A dessert classic',
            ],
            [
                'id' => 'page_2',
                'num' => 2,
                'title' => 'Apple crumble',
                'summary' => 'Winter warmer',
            ],
        ]);
    }

    private function request(string $query, ?array $resultFields): stdClass
    {
        $request = ['query' => $query];

        if ($resultFields !== null) {
            $request['result_fields'] = $resultFields;
        }

        return json_decode(json_encode($request));
    }

}
