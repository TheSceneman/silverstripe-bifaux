<?php

namespace TheSceneman\Bifaux\Tests\Schema;

use InvalidArgumentException;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Image;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forager\Service\IndexConfiguration;
use TheSceneman\Bifaux\Schema\IndexSchemaService;

class IndexSchemaServiceTest extends SapphireTest
{

    public function testSchemaExposesClassesAndFields(): void
    {
        $schema = IndexSchemaService::create()->getSchema('main');

        $this->assertSame('main', $schema->getSuffix());
        $this->assertSame([File::class], $schema->getClasses());

        $fields = $schema->getFieldsForClass(File::class);
        $this->assertArrayHasKey('title', $fields);
        $this->assertArrayHasKey('file_size', $fields);
        $this->assertArrayHasKey('locale', $fields);

        // Shorthand `title: true` has no property; explicit property is exposed
        $this->assertNull($fields['title']->getProperty());
        $this->assertSame('getSize', $fields['file_size']->getProperty());
        $this->assertSame('number', $fields['file_size']->getOption('type'));
    }

    public function testFieldsResolveThroughClassHierarchy(): void
    {
        $schema = IndexSchemaService::create()->getSchema('main');

        // Image is a subclass of File; it inherits File's field config (same walk the indexer does)
        $fields = $schema->getFieldsForClass(Image::class);
        $this->assertArrayHasKey('title', $fields);
        $this->assertArrayHasKey('file_size', $fields);
    }

    public function testAllFieldsIncludeImplicitForagerFields(): void
    {
        $fields = IndexSchemaService::create()->getSchema('main')->getAllFields();

        $this->assertArrayHasKey('source_class', $fields);
        $this->assertArrayHasKey('record_base_class', $fields);
        $this->assertArrayHasKey('record_id', $fields);
        $this->assertArrayHasKey('title', $fields);
    }

    public function testUnknownIndexThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/No search index configured for suffix "nope"/');

        IndexSchemaService::create()->getSchema('nope');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Config::modify()->set(IndexConfiguration::class, 'indexes', [
            'main' => [
                'includeClasses' => [
                    File::class => [
                        'fields' => [
                            'title' => true,
                            'file_size' => [
                                'property' => 'getSize',
                                'options' => [
                                    'type' => 'number',
                                ],
                            ],
                            'locale' => [
                                'property' => 'getLocaleForSearch',
                            ],
                        ],
                    ],
                ],
            ],
        ]);
    }

}
