<?php

namespace TheSceneman\Bifaux\Tests\Documents;

use InvalidArgumentException;
use SilverStripe\Dev\SapphireTest;
use TheSceneman\Bifaux\Documents\FixtureDocumentSource;

class FixtureDocumentSourceTest extends SapphireTest
{

    public function testFromArrayPassesThroughValidDocuments(): void
    {
        $documents = [
            ['id' => 'page_1', 'title' => 'One'],
            ['id' => 'page_2', 'title' => 'Two'],
        ];

        $this->assertSame($documents, FixtureDocumentSource::create()->fromArray($documents));
    }

    public function testFromArrayRejectsDocumentWithoutId(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/no "id" field/');

        FixtureDocumentSource::create()->fromArray([['title' => 'No id']]);
    }

    public function testFromJsonFile(): void
    {
        $documents = FixtureDocumentSource::create()->fromFile(__DIR__ . '/fixtures/documents.json');

        $this->assertCount(2, $documents);
        $this->assertSame('page_1', $documents[0]['id']);
        $this->assertSame(['en_NZ', 'mi_NZ'], $documents[1]['locale']);
    }

    public function testFromYamlFile(): void
    {
        $documents = FixtureDocumentSource::create()->fromFile(__DIR__ . '/fixtures/documents.yml');

        $this->assertCount(1, $documents);
        $this->assertSame('file_9', $documents[0]['id']);
    }

    public function testUnreadableFileThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        FixtureDocumentSource::create()->fromFile(__DIR__ . '/fixtures/missing.json');
    }

}
