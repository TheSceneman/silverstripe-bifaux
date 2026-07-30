<?php

namespace TheSceneman\Bifaux\Tests\Documents;

use SilverStripe\Assets\File;
use SilverStripe\Assets\Image;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forager\Service\IndexConfiguration;
use TheSceneman\Bifaux\Documents\GeneratedDocumentSource;
use TheSceneman\Bifaux\Schema\IndexSchemaService;

class GeneratedDocumentSourceTest extends SapphireTest
{

    public function testGeneratesDeterministicDocumentsFromSchema(): void
    {
        $schema = IndexSchemaService::create()->getSchema('main');
        $source = GeneratedDocumentSource::create();

        $documents = $source->generate($schema, File::class, 3);

        $this->assertCount(3, $documents);

        $first = $documents[0];
        $this->assertSame('silverstripe_assets_file_1', $first['id']);
        $this->assertSame('1', $first['record_id']);
        $this->assertSame(File::class, $first['record_base_class']);
        $this->assertSame(File::class, $first['source_class']);
        $this->assertSame('Mock File 1 title', $first['title']);
        $this->assertSame(1, $first['file_size']);
        $this->assertSame(base64_encode('bifaux'), $first['_attachment']);

        $this->assertSame(3, $documents[2]['file_size']);
        $this->assertSame('Mock File 3 title', $documents[2]['title']);

        // Deterministic: a second run produces identical output
        $this->assertSame($documents, $source->generate($schema, File::class, 3));
    }

    public function testSubclassUsesBaseClassIdentifier(): void
    {
        $schema = IndexSchemaService::create()->getSchema('main');

        $documents = GeneratedDocumentSource::create()->generate($schema, Image::class, 1);

        // Identifier and record_base_class come from the ORM base class, as in real indexing
        $this->assertSame('silverstripe_assets_file_1', $documents[0]['id']);
        $this->assertSame(File::class, $documents[0]['record_base_class']);
        $this->assertSame(Image::class, $documents[0]['source_class']);
        // Field config inherited from the File entry in the index config
        $this->assertSame('Mock Image 1 title', $documents[0]['title']);
    }

    public function testGeneratedFieldValueOverridesCycle(): void
    {
        Config::modify()->set(GeneratedDocumentSource::class, 'generated_field_values', [
            'locale' => ['en_NZ', 'mi_NZ'],
            'title' => 'Pinned title',
        ]);

        $schema = IndexSchemaService::create()->getSchema('main');
        $documents = GeneratedDocumentSource::create()->generate($schema, File::class, 3);

        $this->assertSame('en_NZ', $documents[0]['locale']);
        $this->assertSame('mi_NZ', $documents[1]['locale']);
        $this->assertSame('en_NZ', $documents[2]['locale']);
        $this->assertSame('Pinned title', $documents[0]['title']);
        $this->assertSame('Pinned title', $documents[2]['title']);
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
                            'locale' => [
                                'property' => 'getLocaleForSearch',
                            ],
                            'file_size' => [
                                'property' => 'getSize',
                                'options' => [
                                    'type' => 'number',
                                ],
                            ],
                            '_attachment' => [
                                'property' => 'getBase64String',
                                'options' => [
                                    'type' => 'binary',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);
    }

}
