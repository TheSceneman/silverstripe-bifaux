<?php

namespace TheSceneman\Bifaux\Tests\Support;

use SilverStripe\Dev\TestOnly;

class TestRecordChild extends TestRecord implements TestOnly
{

    private static string $table_name = 'Bifaux_TestRecordChild';

    private static array $db = [
        'ExtraDetail' => 'Varchar',
    ];

}
