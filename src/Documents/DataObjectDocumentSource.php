<?php

namespace TheSceneman\Bifaux\Documents;

use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Forager\DataObject\DataObjectDocument;
use SilverStripe\Forager\Service\IndexConfiguration;
use SilverStripe\ORM\DataObject;
use TheSceneman\Bifaux\Schema\IndexSchema;
use TheSceneman\Bifaux\Service\NullIndexingService;

/**
 * Converts real DataObjects (e.g. from a test's fixture file) into search documents using
 * Forager's own DataObjectDocument pipeline — so the site's `property` getters and
 * updateSearchAttributes extension hooks run exactly as they do during real indexing.
 *
 * Note: documents are built from the objects as given. Forager's shouldIndex() gate
 * (published + canView + ShowInSearch) is NOT applied, because test fixtures are usually
 * draft — seed exactly what your test needs, or filter before seeding.
 */
class DataObjectDocumentSource
{

    use Injectable;

    /**
     * @param iterable<DataObject> $objects
     * @param string[] $excludeFields search field names to drop from each document. Dropping
     *                                happens per document rather than at the end, so a corpus
     *                                carrying something huge (a File's base64 `_attachment`)
     *                                never all exists in memory at once.
     * @return array<int, array<string, mixed>>
     */
    public function fromDataObjects(iterable $objects, array $excludeFields = []): array
    {
        $excluded = array_fill_keys($excludeFields, true);
        $documents = [];

        foreach ($objects as $object) {
            $document = new DataObjectDocument($object);
            $document->setIndexService(new NullIndexingService());
            $document->setConfiguration(IndexConfiguration::singleton());

            // Real field resolution: property chains, DBField search values, extension hooks
            $attributes = $document->toArray();
            // record_base_class + record_id, exactly as production indexing provides them
            $meta = $document->provideMeta();

            $documents[] = array_diff_key(
                array_merge($attributes, $meta, [
                    'id' => $document->getIdentifier(),
                    'record_id' => (string) $object->ID,
                    'source_class' => $object::class,
                ]),
                $excluded
            );
        }

        return $documents;
    }

    /**
     * Build documents for every object of the index's included classes currently in the
     * database (in the current versioned stage), deduplicated across overlapping classes.
     *
     * @param int|null $limitPerClass caps how many objects are loaded per included class —
     *                                a page-load budget for dev mode, where this runs on a
     *                                real request. Null loads everything.
     * @param string[] $excludeFields search field names to drop from each document
     * @return array<int, array<string, mixed>>
     */
    public function fromAllInIndex(IndexSchema $schema, ?int $limitPerClass = null, array $excludeFields = []): array
    {
        $objects = [];

        foreach ($schema->getClasses() as $class) {
            if (!is_a($class, DataObject::class, true)) {
                continue;
            }

            $list = DataObject::get($class);

            if ($limitPerClass !== null && $limitPerClass > 0) {
                $list = $list->limit($limitPerClass);
            }

            foreach ($list as $object) {
                // Classes in one index can overlap (e.g. Page and a BasePage subclass)
                $key = sprintf('%s#%d', $object->baseClass(), $object->ID);
                $objects[$key] = $object;
            }
        }

        return $this->fromDataObjects(array_values($objects), $excludeFields);
    }

}
