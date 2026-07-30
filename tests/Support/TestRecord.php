<?php

namespace TheSceneman\Bifaux\Tests\Support;

use SilverStripe\Dev\TestOnly;
use SilverStripe\Forager\Extensions\SearchServiceExtension;
use SilverStripe\ORM\DataObject;

class TestRecord extends DataObject implements TestOnly
{

    private static string $table_name = 'Bifaux_TestRecord';

    private static array $extensions = [
        SearchServiceExtension::class,
    ];

    private static array $db = [
        'Title' => 'Varchar',
        'Summary' => 'Varchar(255)',
        'Locale' => 'Varchar(10)',
        'SortOrder' => 'Int',
    ];

    public function getLocaleForSearch(): string
    {
        return $this->Locale ?: 'en_NZ';
    }

}
