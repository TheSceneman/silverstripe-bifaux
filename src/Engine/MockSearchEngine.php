<?php

namespace TheSceneman\Bifaux\Engine;

use stdClass;

/**
 * In-memory stand-in for a Bifröst search engine. Consumes the decoded JSON of a real outbound
 * SearchRequest and computes matches, filters, sorts, pagination, projection, snippets and
 * facets over seeded documents.
 *
 * Format fidelity is the contract; relevance fidelity is deliberately approximate — matching is
 * naive case-insensitive substring containment, scored by occurrence count. Don't write tests
 * that depend on Bifröst's real ranking.
 */
class MockSearchEngine
{

    // openapi.json limits for /{engine_name}/search
    private const int MAX_PAGE_SIZE = 1000;
    private const int MAX_CURRENT_PAGE = 100;

    // Reserved clause keys denoting a nested criteria group rather than a {field: value} criterion
    private const array GROUP_KEYS = ['all', 'any', 'none'];

    /**
     * @var array<string, array<int, array<string, mixed>>> documents keyed by engine name
     */
    private array $documents = [];

    /**
     * @param array<int, array<string, mixed>> $documents
     */
    public function addDocuments(string $engineName, array $documents): void
    {
        $this->documents[$engineName] = array_merge(
            $this->documents[$engineName] ?? [],
            array_values($documents)
        );
    }

    public function hasDocuments(string $engineName): bool
    {
        return (bool) ($this->documents[$engineName] ?? []);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getDocuments(string $engineName): array
    {
        return $this->documents[$engineName] ?? [];
    }

    public function reset(): void
    {
        $this->documents = [];
    }

    public function search(string $engineName, stdClass $request): EngineResult
    {
        $documents = $this->documents[$engineName] ?? [];
        $tokens = $this->tokenize($request->query ?? '');
        $searchFields = isset($request->search_fields) ? array_keys((array) $request->search_fields) : null;

        // Match + score
        $matched = [];

        foreach ($documents as $index => $document) {
            if (!$this->matchesFilters($document, $request->filters ?? null)) {
                continue;
            }

            $score = $this->score($document, $tokens, $searchFields);

            if ($score === null) {
                continue;
            }

            $matched[] = [
                'document' => $document,
                'score' => $score,
                'index' => $index,
            ];
        }

        $this->sort($matched, $request->sort ?? null);

        // Facets are computed over the full filtered set, before pagination
        $facets = $this->computeFacets($matched, $request->facets ?? null);

        // Pagination (openapi: size 1-1000 default 10, current 1-100 default 1)
        $size = max(1, min(self::MAX_PAGE_SIZE, (int) ($request->page->size ?? 10)));
        $current = max(1, min(self::MAX_CURRENT_PAGE, (int) ($request->page->current ?? 1)));
        $totalResults = count($matched);
        $totalPages = (int) ceil($totalResults / $size);
        $pageOfMatches = array_slice($matched, ($current - 1) * $size, $size);

        $projected = [];

        foreach ($pageOfMatches as $match) {
            $projected[] = $this->project($match['document'], $request->result_fields ?? null, $tokens);
        }

        return new EngineResult(
            $engineName,
            $projected,
            [
                'current' => $current,
                'size' => $size,
                'total_pages' => $totalPages,
                'total_results' => $totalResults,
            ],
            $facets
        );
    }

    /**
     * @return string[]
     */
    private function tokenize(string $query): array
    {
        $tokens = [];

        foreach (preg_split('/\s+/', trim(mb_strtolower($query))) ?: [] as $token) {
            if ($token === '') {
                continue;
            }

            $tokens[] = $token;
        }

        return $tokens;
    }

    /**
     * Score a document against query tokens: every token must appear (as a case-insensitive
     * substring) somewhere in the searchable text; the score is the total occurrence count.
     * Returns null for "no match". An empty query matches everything with score 0.
     *
     * @param string[] $tokens
     * @param string[]|null $searchFields
     */
    private function score(array $document, array $tokens, ?array $searchFields): ?int
    {
        if (!$tokens) {
            return 0;
        }

        $haystack = mb_strtolower($this->searchableText($document, $searchFields));
        $score = 0;

        foreach ($tokens as $token) {
            $occurrences = substr_count($haystack, $token);

            if ($occurrences === 0) {
                return null;
            }

            $score += $occurrences;
        }

        return $score;
    }

    /**
     * @param string[]|null $searchFields
     */
    private function searchableText(array $document, ?array $searchFields): string
    {
        $parts = [];

        foreach ($document as $fieldName => $value) {
            if ($searchFields !== null && !in_array($fieldName, $searchFields, true)) {
                continue;
            }

            if (is_array($value)) {
                $parts[] = implode(' ', array_filter($value, 'is_scalar'));
            } elseif (is_scalar($value)) {
                $parts[] = (string) $value;
            }
        }

        return implode(' ', $parts);
    }

    private function matchesFilters(array $document, ?stdClass $filters): bool
    {
        if (!$filters) {
            return true;
        }

        foreach ($filters->all ?? [] as $clause) {
            if (!$this->matchesClause($document, $clause)) {
                return false;
            }
        }

        foreach ($filters->none ?? [] as $clause) {
            if ($this->matchesClause($document, $clause)) {
                return false;
            }
        }

        $anyClauses = $filters->any ?? [];

        if ($anyClauses) {
            foreach ($anyClauses as $clause) {
                if ($this->matchesClause($document, $clause)) {
                    return true;
                }
            }

            return false;
        }

        return true;
    }

    /**
     * One prepared criterion: a single-key object of {field: value}, where value is a scalar
     * (equality), an array (IN), or a {from, to} object (range: from inclusive, to exclusive).
     *
     * A nested Criteria arrives here instead as a group of {all, any, none} — that is what
     * CriteriaAdaptor::prepareCriteria() emits for a Criteria holding other Criteria — so a group
     * recurses rather than being read as a field name.
     */
    private function matchesClause(array $document, stdClass $clause): bool
    {
        if ($this->isGroup($clause)) {
            return $this->matchesFilters($document, $clause);
        }

        foreach ((array) $clause as $fieldName => $expected) {
            $actual = $document[$fieldName] ?? null;

            if ($actual === null) {
                return false;
            }

            if (!$this->matchesValue($actual, $expected)) {
                return false;
            }
        }

        return true;
    }

    /**
     * all/any/none are reserved at every level of the filter format, so a clause built only from
     * those keys is a nested group. A document field of one of those names is consequently not
     * filterable — a limitation of the format itself, not of this mock.
     */
    private function isGroup(stdClass $clause): bool
    {
        $keys = array_keys((array) $clause);

        return $keys !== [] && !array_diff($keys, self::GROUP_KEYS);
    }

    private function matchesValue(mixed $actual, mixed $expected): bool
    {
        // Range: {from, to} — from inclusive, to exclusive (AppSearch semantics)
        if ($expected instanceof stdClass) {
            $from = $expected->from ?? null;
            $to = $expected->to ?? null;

            foreach (is_array($actual) ? $actual : [$actual] as $value) {
                $fromOk = $from === null || $this->compare($value, $from) >= 0;
                $toOk = $to === null || $this->compare($value, $to) < 0;

                if ($fromOk && $toOk) {
                    return true;
                }
            }

            return false;
        }

        $expectedValues = is_array($expected) ? $expected : [$expected];
        $actualValues = is_array($actual) ? $actual : [$actual];

        // IN semantics; array-valued document fields match on non-empty intersection
        foreach ($actualValues as $actualValue) {
            foreach ($expectedValues as $expectedValue) {
                if ($this->looselyEquals($actualValue, $expectedValue)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function looselyEquals(mixed $a, mixed $b): bool
    {
        if (is_numeric($a) && is_numeric($b)) {
            return (float) $a === (float) $b;
        }

        return (string) $a === (string) $b;
    }

    /**
     * @param array<int, array{document: array, score: int, index: int}> $matched
     * @param array<int, stdClass>|null $sorts array of single-key {field: direction} objects
     */
    private function sort(array &$matched, ?array $sorts): void
    {
        // Default ordering: score desc, then insertion order (stable)
        $sortSpecs = [];

        foreach ($sorts ?? [] as $sortItem) {
            foreach ((array) $sortItem as $fieldName => $direction) {
                $sortSpecs[] = [$fieldName, strtolower((string) $direction) === 'desc' ? -1 : 1];
            }
        }

        if (!$sortSpecs) {
            $sortSpecs[] = ['_score', -1];
        }

        usort($matched, function (array $a, array $b) use ($sortSpecs): int {
            foreach ($sortSpecs as [$fieldName, $direction]) {
                $aValue = $fieldName === '_score' ? $a['score'] : ($a['document'][$fieldName] ?? null);
                $bValue = $fieldName === '_score' ? $b['score'] : ($b['document'][$fieldName] ?? null);
                $comparison = $this->compare($aValue, $bValue);

                if ($comparison !== 0) {
                    return $comparison * $direction;
                }
            }

            return $a['index'] <=> $b['index'];
        });
    }

    private function compare(mixed $a, mixed $b): int
    {
        // Array-valued fields (e.g. multi-locale) sort by their joined string form
        $a = is_array($a) ? implode(' ', array_filter($a, 'is_scalar')) : $a;
        $b = is_array($b) ? implode(' ', array_filter($b, 'is_scalar')) : $b;

        if (is_numeric($a) && is_numeric($b)) {
            return (float) $a <=> (float) $b;
        }

        return strcasecmp((string) $a, (string) $b);
    }

    /**
     * Project a document through the requested result_fields: only requested fields are
     * returned; `raw` honours size truncation; `snippet` highlights matched tokens in <em>
     * tags (falling back to plain truncated text when `fallback` is set).
     *
     * With no result_fields in the request, every document field is returned raw.
     *
     * @param string[] $tokens
     * @return array<string, array<string, mixed>>
     */
    private function project(array $document, ?stdClass $resultFields, array $tokens): array
    {
        $projected = [];

        if ($resultFields === null) {
            foreach ($document as $fieldName => $value) {
                $projected[$fieldName] = ['raw' => $value];
            }

            return $projected;
        }

        foreach ((array) $resultFields as $fieldName => $spec) {
            if (!array_key_exists($fieldName, $document)) {
                continue;
            }

            $value = $document[$fieldName];

            if ($value === null) {
                continue;
            }

            $wantsRaw = isset($spec->raw);
            $wantsSnippet = isset($spec->snippet);

            // A field requested with neither raw nor snippet spec still returns raw
            if (!$wantsRaw && !$wantsSnippet) {
                $projected[$fieldName] = ['raw' => $value];

                continue;
            }

            $projectedField = [];

            if ($wantsRaw) {
                $size = $spec->raw->size ?? null;
                $projectedField['raw'] = $size && is_string($value)
                    ? mb_substr($value, 0, $size)
                    : $value;
            }

            if ($wantsSnippet) {
                $snippet = $this->snippet(
                    $value,
                    $tokens,
                    $spec->snippet->size ?? null,
                    (bool) ($spec->snippet->fallback ?? false)
                );

                if ($snippet !== null) {
                    $projectedField['snippet'] = $snippet;
                }
            }

            // Nothing to return: a real engine omits the field rather than sending a null
            // snippet. A field carrying only a null snippet would build a discoverer
            // Field(null, null), and Field::forTemplate() is typed to return a string, so it
            // throws when a template renders it.
            if (!$projectedField) {
                continue;
            }

            $projected[$fieldName] = $projectedField;
        }

        return $projected;
    }

    /**
     * @param string[] $tokens
     */
    private function snippet(mixed $value, array $tokens, ?int $size, bool $fallback): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $truncated = $size ? mb_substr($value, 0, $size) : $value;

        if ($tokens) {
            $quoted = [];

            foreach ($tokens as $token) {
                $quoted[] = preg_quote($token, '/');
            }

            $pattern = sprintf(
                '/(%s)/iu',
                implode('|', $quoted)
            );
            $highlighted = preg_replace($pattern, '<em>$1</em>', $truncated);

            if ($highlighted !== null && $highlighted !== $truncated) {
                return $highlighted;
            }
        }

        return $fallback ? $truncated : null;
    }

    /**
     * @param array<int, array{document: array, score: int, index: int}> $matched
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function computeFacets(array $matched, ?stdClass $facets): array
    {
        if (!$facets) {
            return [];
        }

        $computed = [];

        foreach ((array) $facets as $fieldName => $specs) {
            foreach ($specs as $spec) {
                $type = $spec->type ?? 'value';
                $name = $spec->name ?? $fieldName;

                $computed[$fieldName][] = [
                    'type' => $type,
                    'name' => $name,
                    'data' => $type === 'range'
                        ? $this->rangeFacetData($matched, $fieldName, $spec->ranges ?? [])
                        : $this->valueFacetData($matched, $fieldName, (int) ($spec->size ?? 10)),
                ];
            }
        }

        return $computed;
    }

    /**
     * @param array<int, array{document: array, score: int, index: int}> $matched
     * @return array<int, array{value: mixed, count: int}>
     */
    private function valueFacetData(array $matched, string $fieldName, int $size): array
    {
        $counts = [];
        $values = [];

        foreach ($matched as $match) {
            $value = $match['document'][$fieldName] ?? null;

            if ($value === null) {
                continue;
            }

            foreach (is_array($value) ? $value : [$value] as $singleValue) {
                $key = (string) $singleValue;
                $counts[$key] = ($counts[$key] ?? 0) + 1;
                $values[$key] = $singleValue;
            }
        }

        arsort($counts);

        $data = [];

        foreach (array_slice($counts, 0, $size, true) as $key => $count) {
            $data[] = [
                'value' => $values[$key],
                'count' => $count,
            ];
        }

        return $data;
    }

    /**
     * @param array<int, array{document: array, score: int, index: int}> $matched
     * @param array<int, stdClass> $ranges
     * @return array<int, array<string, mixed>>
     */
    private function rangeFacetData(array $matched, string $fieldName, array $ranges): array
    {
        $data = [];

        foreach ($ranges as $range) {
            $from = $range->from ?? null;
            $to = $range->to ?? null;
            $count = 0;

            foreach ($matched as $match) {
                $value = $match['document'][$fieldName] ?? null;

                if ($value === null) {
                    continue;
                }

                foreach (is_array($value) ? $value : [$value] as $singleValue) {
                    $fromOk = $from === null || $this->compare($singleValue, $from) >= 0;
                    $toOk = $to === null || $this->compare($singleValue, $to) < 0;

                    if ($fromOk && $toOk) {
                        $count++;

                        break;
                    }
                }
            }

            $entry = [];

            if ($from !== null) {
                $entry['from'] = $from;
            }

            if ($to !== null) {
                $entry['to'] = $to;
            }

            $entry['count'] = $count;
            $data[] = $entry;
        }

        return $data;
    }

}
