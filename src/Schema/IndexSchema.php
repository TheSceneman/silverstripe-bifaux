<?php

namespace TheSceneman\Bifaux\Schema;

use SilverStripe\Dev\TestOnly;
use SilverStripe\Forager\Schema\Field;
use SilverStripe\Forager\Service\IndexData;

/**
 * The shape of one search index, as the indexer sees it. Thin wrapper over Forager's IndexData
 * so Bifaux resolves classes/fields with exactly the same semantics as real indexing (parent
 * class config walking, field options, implicit fields).
 */
class IndexSchema implements TestOnly
{

    private IndexData $indexData;

    public function __construct(IndexData $indexData)
    {
        $this->indexData = $indexData;
    }

    public function getSuffix(): string
    {
        return $this->indexData->getSuffix();
    }

    /**
     * FQCNs of every class included in this index
     *
     * @return string[]
     */
    public function getClasses(): array
    {
        return $this->indexData->getClasses();
    }

    /**
     * Fields configured for a class (walking up its class hierarchy), keyed by search field
     * name (snake_case)
     *
     * @return array<string, Field>
     */
    public function getFieldsForClass(string $class): array
    {
        return $this->indexData->getFieldsForClass($class) ?? [];
    }

    /**
     * Every field in the index across all classes, keyed by search field name. Includes the
     * implicit fields Forager always sends (source_class, record_base_class, record_id).
     *
     * @return array<string, Field>
     */
    public function getAllFields(): array
    {
        return $this->indexData->getFields();
    }

}
