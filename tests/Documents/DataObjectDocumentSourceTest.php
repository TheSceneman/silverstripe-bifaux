<?php

namespace TheSceneman\Bifaux\Tests\Documents;

use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forager\Service\IndexConfiguration;
use TheSceneman\Bifaux\Documents\DataObjectDocumentSource;
use TheSceneman\Bifaux\Schema\IndexSchemaService;
use TheSceneman\Bifaux\Tests\Support\TestRecord;
use TheSceneman\Bifaux\Tests\Support\TestRecordChild;

class DataObjectDocumentSourceTest extends SapphireTest
{

    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        TestRecord::class,
        TestRecordChild::class,
    ];

    public function testBuildsDocumentsThroughForagerPipeline(): void
    {
        $record = TestRecord::create();
        $record->Title = 'Apple pie recipe';
        $record->Summary = 'A tasty dessert';
        $record->Locale = 'mi_NZ';
        $record->write();

        $documents = DataObjectDocumentSource::create()->fromDataObjects([$record]);

        $this->assertCount(1, $documents);

        $document = $documents[0];
        $expectedId = strtolower(str_replace('\\', '_', TestRecord::class)) . '_' . $record->ID;
        $this->assertSame($expectedId, $document['id']);
        $this->assertSame((string) $record->ID, $document['record_id']);
        $this->assertSame(TestRecord::class, $document['record_base_class']);
        $this->assertSame(TestRecord::class, $document['source_class']);
        // Resolved via Forager's real field pipeline (shorthand `title: true`)
        $this->assertSame('Apple pie recipe', $document['title']);
        // Explicit `property` entries resolve, including custom getters
        $this->assertSame('A tasty dessert', $document['summary']);
        $this->assertSame('mi_NZ', $document['locale']);
    }

    public function testFromAllInIndexDeduplicatesOverlappingClasses(): void
    {
        $first = TestRecord::create();
        $first->Title = 'First';
        $first->write();

        // A child record is matched by BOTH includeClasses entries; it must only seed once
        $second = TestRecordChild::create();
        $second->Title = 'Second';
        $second->write();

        $schema = IndexSchemaService::create()->getSchema('main');
        $documents = DataObjectDocumentSource::create()->fromAllInIndex($schema);

        $this->assertCount(2, $documents);
        $this->assertEqualsCanonicalizing(
            ['First', 'Second'],
            array_column($documents, 'title')
        );
    }

    protected function setUp(): void
    {
        parent::setUp();

        Config::modify()->set(IndexConfiguration::class, 'indexes', [
            'main' => [
                'includeClasses' => [
                    TestRecord::class => [
                        'fields' => [
                            'title' => true,
                            'summary' => [
                                'property' => 'Summary',
                            ],
                            'locale' => [
                                'property' => 'getLocaleForSearch',
                            ],
                        ],
                    ],
                    TestRecordChild::class => [
                        'fields' => [
                            'extra_detail' => [
                                'property' => 'ExtraDetail',
                            ],
                        ],
                    ],
                ],
            ],
        ]);
    }

}
