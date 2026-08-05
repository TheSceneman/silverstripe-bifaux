<?php

namespace TheSceneman\Bifaux\Tests\Engine;

use SilverStripe\Dev\SapphireTest;
use stdClass;
use TheSceneman\Bifaux\Engine\MockSearchEngine;

/**
 * Pure-PHP engine mechanics: matching, filters, sorting, pagination. No Silverstripe kernel
 * needed.
 */
class MockSearchEngineTest extends SapphireTest
{

    private MockSearchEngine $engine;

    public function testEmptyQueryMatchesAllDocuments(): void
    {
        $result = $this->engine->search('test-main', $this->request([]));

        $this->assertSame(5, $result->getPage()['total_results']);
        $this->assertCount(5, $result->getDocuments());
    }

    public function testKeywordMatchingIsCaseInsensitiveSubstring(): void
    {
        $result = $this->engine->search('test-main', $this->request(['query' => 'APPLE']));

        // 'Apple pie', 'Apple crumble', and the doc with 'apples' in its summary
        $this->assertSame(3, $result->getPage()['total_results']);

        $result = $this->engine->search('test-main', $this->request(['query' => 'apple pie']));

        // Every token must match somewhere
        $this->assertSame(1, $result->getPage()['total_results']);
    }

    public function testUnknownEngineReturnsNoResults(): void
    {
        $result = $this->engine->search('test-other', $this->request(['query' => 'apple']));

        $this->assertSame(0, $result->getPage()['total_results']);
        $this->assertSame(0, $result->getPage()['total_pages']);
        $this->assertCount(0, $result->getDocuments());
    }

    public function testSearchFieldsRestrictMatching(): void
    {
        // 'apples' only appears in doc 3's summary; restricting search to title excludes it
        $request = $this->request([
            'query' => 'apple',
            'search_fields' => ['title' => []],
        ]);

        $result = $this->engine->search('test-main', $request);

        $this->assertSame(2, $result->getPage()['total_results']);
    }

    public function testAllFilterWithInSemantics(): void
    {
        $request = $this->request([
            'filters' => ['all' => [['locale' => ['en_NZ', 'mi_NZ']]]],
        ]);

        $result = $this->engine->search('test-main', $request);

        // Docs 1, 2 (en_NZ), 3 (array-valued, intersects) — not 4/5 (fr_FR)
        $this->assertSame(3, $result->getPage()['total_results']);
    }

    public function testNoneFilterExcludes(): void
    {
        $request = $this->request([
            'filters' => ['none' => [['locale' => 'fr_FR']]],
        ]);

        $result = $this->engine->search('test-main', $request);

        $this->assertSame(3, $result->getPage()['total_results']);
    }

    public function testAnyFilterMatchesAlternatives(): void
    {
        $request = $this->request([
            'filters' => [
                'any' => [
                    ['num' => 1],
                    ['num' => 5],
                ],
            ],
        ]);

        $result = $this->engine->search('test-main', $request);

        $this->assertSame(2, $result->getPage()['total_results']);
    }

    public function testRangeFilterFromInclusiveToExclusive(): void
    {
        $request = $this->request([
            'filters' => ['all' => [['num' => ['from' => 2, 'to' => 4]]]],
        ]);

        $result = $this->engine->search('test-main', $request);

        // 2 and 3; 4 is excluded (to is exclusive)
        $this->assertSame(2, $result->getPage()['total_results']);
    }

    public function testMissingFilterFieldNeverMatches(): void
    {
        $request = $this->request([
            'filters' => ['all' => [['nonexistent' => 'x']]],
        ]);

        $result = $this->engine->search('test-main', $request);

        $this->assertSame(0, $result->getPage()['total_results']);
    }

    /**
     * A nested Criteria arrives as a clause of {all, any, none} rather than {field: value} — this is what
     * CriteriaAdaptor::prepareCriteria() emits for any Criteria holding other Criteria, so a consumer scoping a
     * listing to a source class and then adding a second filter group lands here
     */
    public function testNestedGroupInAllIsRecursed(): void
    {
        $request = $this->request([
            'filters' => [
                'all' => [
                    ['all' => [['locale' => 'en_NZ']], 'any' => [], 'none' => []],
                    ['num' => ['from' => 2]],
                ],
            ],
        ]);

        $result = $this->engine->search('test-main', $request);

        // en_NZ AND num >= 2 — docs 2 and 3 (3 is array-valued locale, which intersects)
        $this->assertSame(2, $result->getPage()['total_results']);
    }

    /**
     * The nested group carries its own conjunction, so an OR group must not collapse to an AND
     */
    public function testNestedAnyGroupIsAnOrWithinAnAnd(): void
    {
        $request = $this->request([
            'filters' => [
                'all' => [
                    ['all' => [], 'any' => [['num' => 1], ['num' => 4]], 'none' => []],
                    ['locale' => 'en_NZ'],
                ],
            ],
        ]);

        $result = $this->engine->search('test-main', $request);

        // (num 1 OR num 4) AND en_NZ — doc 1 only; doc 4 is fr_FR
        $this->assertSame(1, $result->getPage()['total_results']);
        $this->assertSame([1], $this->column($result->getDocuments(), 'num'));
    }

    public function testNestedGroupNoneExcludesWithinAGroup(): void
    {
        $request = $this->request([
            'filters' => [
                'all' => [
                    ['all' => [], 'any' => [], 'none' => [['locale' => 'fr_FR']]],
                ],
            ],
        ]);

        $result = $this->engine->search('test-main', $request);

        $this->assertSame(3, $result->getPage()['total_results']);
    }

    public function testNestedGroupsRecurseMoreThanOneLevelDeep(): void
    {
        $request = $this->request([
            'filters' => [
                'all' => [
                    [
                        'all' => [
                            ['all' => [['locale' => 'fr_FR']], 'any' => [], 'none' => []],
                            ['num' => ['from' => 5]],
                        ],
                        'any' => [],
                        'none' => [],
                    ],
                ],
            ],
        ]);

        $result = $this->engine->search('test-main', $request);

        $this->assertSame(1, $result->getPage()['total_results']);
        $this->assertSame([5], $this->column($result->getDocuments(), 'num'));
    }

    /**
     * An empty group constrains nothing rather than rejecting everything — Criteria emits all three keys always, so
     * the unused ones arrive empty on every nested clause
     */
    public function testAnEmptyNestedGroupMatchesEverything(): void
    {
        $request = $this->request([
            'filters' => ['all' => [['all' => [], 'any' => [], 'none' => []]]],
        ]);

        $result = $this->engine->search('test-main', $request);

        $this->assertSame(5, $result->getPage()['total_results']);
    }

    /**
     * all/any/none are reserved words in the filter format at every level, so a nested group is recognised by its
     * keys. A criterion whose value is a list must still read as IN, not as a malformed group.
     */
    public function testACriterionWithAListValueIsNotMistakenForAGroup(): void
    {
        $request = $this->request([
            'filters' => ['all' => [['locale' => ['en_NZ', 'mi_NZ']]]],
        ]);

        $result = $this->engine->search('test-main', $request);

        $this->assertSame(3, $result->getPage()['total_results']);
    }

    public function testExplicitSortAscending(): void
    {
        $request = $this->request([
            'sort' => [['num' => 'desc']],
        ]);

        $result = $this->engine->search('test-main', $request);

        $nums = $this->column($result->getDocuments(), 'num');
        $this->assertSame([5, 4, 3, 2, 1], $nums);
    }

    public function testMultiKeySort(): void
    {
        $request = $this->request([
            'sort' => [
                ['locale' => 'asc'],
                ['num' => 'desc'],
            ],
        ]);

        $result = $this->engine->search('test-main', $request);

        $nums = $this->column($result->getDocuments(), 'num');
        // en_NZ docs (2, 1) before the array-locale doc (3, compared as joined string) etc. —
        // asserting the two deterministic leaders is enough without over-specifying array-value order
        $this->assertSame(2, $nums[0]);
        $this->assertSame(1, $nums[1]);
    }

    public function testDefaultOrderingIsScoreDescending(): void
    {
        $engine = new MockSearchEngine();
        $engine->addDocuments('test-main', [
            ['id' => 'a', 'title' => 'cherry'],
            ['id' => 'b', 'title' => 'cherry cherry cherry'],
            ['id' => 'c', 'title' => 'cherry cherry'],
        ]);

        $result = $engine->search('test-main', $this->request(['query' => 'cherry']));

        $ids = $this->column($result->getDocuments(), 'id');
        $this->assertSame(['b', 'c', 'a'], $ids);
    }

    public function testPaginationSlicesAndReportsTotals(): void
    {
        $request = $this->request([
            'page' => ['current' => 2, 'size' => 2],
            'sort' => [['num' => 'asc']],
        ]);

        $result = $this->engine->search('test-main', $request);

        $this->assertSame(
            ['current' => 2, 'size' => 2, 'total_pages' => 3, 'total_results' => 5],
            $result->getPage()
        );

        $nums = $this->column($result->getDocuments(), 'num');
        $this->assertSame([3, 4], $nums);
    }

    public function testPaginationClampsToApiLimits(): void
    {
        $request = $this->request([
            'page' => ['current' => 0, 'size' => 5000],
        ]);

        $result = $this->engine->search('test-main', $request);

        $this->assertSame(1, $result->getPage()['current']);
        $this->assertSame(1000, $result->getPage()['size']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->engine = new MockSearchEngine();
        $this->engine->addDocuments('test-main', [
            [
                'id' => 'page_1',
                'num' => 1,
                'title' => 'Apple pie',
                'summary' => 'Dessert classic',
                'locale' => 'en_NZ',
            ],
            [
                'id' => 'page_2',
                'num' => 2,
                'title' => 'Apple crumble',
                'summary' => 'Winter warmer',
                'locale' => 'en_NZ',
            ],
            [
                'id' => 'page_3',
                'num' => 3,
                'title' => 'Fruit bowl',
                'summary' => 'Contains apples and more',
                'locale' => ['en_NZ', 'mi_NZ'],
            ],
            [
                'id' => 'page_4',
                'num' => 4,
                'title' => 'Banana bread',
                'summary' => 'A loaf',
                'locale' => 'fr_FR',
            ],
            [
                'id' => 'page_5',
                'num' => 5,
                'title' => 'Cherry tart',
                'summary' => 'Stone fruit',
                'locale' => 'fr_FR',
            ],
        ]);
    }

    private function request(array $request): stdClass
    {
        $decoded = json_decode(json_encode(array_merge(['query' => ''], $request)));

        // json_decode(json_encode([])) for an empty query-only request yields stdClass already;
        // guard for the empty-array edge where the payload has no keys at all
        return $decoded instanceof stdClass ? $decoded : new stdClass();
    }

    /**
     * Raw values of one field across projected documents
     */
    private function column(array $documents, string $field): array
    {
        $values = [];

        foreach ($documents as $document) {
            $values[] = $document[$field]['raw'];
        }

        return $values;
    }

}
