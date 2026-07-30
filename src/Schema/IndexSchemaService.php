<?php

namespace TheSceneman\Bifaux\Schema;

use InvalidArgumentException;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Dev\TestOnly;
use SilverStripe\Forager\Service\IndexConfiguration;

class IndexSchemaService implements TestOnly
{

    use Injectable;

    public function getSchema(string $indexSuffix): IndexSchema
    {
        $indexData = IndexConfiguration::singleton()->getIndexDataForSuffix($indexSuffix);

        if (!$indexData) {
            throw new InvalidArgumentException(sprintf(
                'No search index configured for suffix "%s". Configured indexes: %s',
                $indexSuffix,
                implode(', ', $this->getIndexSuffixes()) ?: '(none)'
            ));
        }

        return new IndexSchema($indexData);
    }

    /**
     * @return string[]
     */
    public function getIndexSuffixes(): array
    {
        return IndexConfiguration::singleton()->getIndexSuffixes();
    }

}
