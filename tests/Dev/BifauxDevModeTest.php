<?php

namespace TheSceneman\Bifaux\Tests\Dev;

use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Kernel;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forager\Service\IndexConfiguration;
use TheSceneman\Bifaux\Bifaux;
use TheSceneman\Bifaux\Dev\BifauxDevMode;
use TheSceneman\Bifaux\Tests\Support\TestRecord;

class BifauxDevModeTest extends SapphireTest
{

    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        TestRecord::class,
    ];

    /**
     * The dev mock is gated on `environment: dev`, which does not exclude test runs — a
     * developer's machine runs its tests in the dev environment type. BifauxTestState is what
     * closes that gap, and this is the test that would catch it reopening.
     */
    public function testIsDisabledInsideTestsEvenOnADevMachine(): void
    {
        $this->setEnvironmentType('dev');

        $this->assertFalse(BifauxDevMode::isEnabled());
    }

    public function testIsDisabledOutsideDevRegardlessOfConfig(): void
    {
        Config::modify()->set(BifauxDevMode::class, 'enabled', true);
        $this->setEnvironmentType('live');

        $this->assertFalse(BifauxDevMode::isEnabled());
    }

    public function testSeedDoesNothingWhenDisabled(): void
    {
        $this->writeRecord('Apple pie recipe');

        $bifaux = Bifaux::singleton();

        $this->assertFalse(BifauxDevMode::create()->seed($bifaux, 'main'));
        $this->assertFalse($bifaux->getEngine()->hasDocuments($bifaux->resolveEngineName('main')));
    }

    public function testSeedsFromTheDatabaseThroughForagersPipeline(): void
    {
        $this->enableDevMode();
        $this->writeRecord('Apple pie recipe');

        $bifaux = Bifaux::singleton();

        $this->assertTrue(BifauxDevMode::create()->seed($bifaux, 'main'));
        $this->assertSame(
            ['Apple pie recipe'],
            array_column($this->seededDocuments($bifaux), 'title')
        );
    }

    /**
     * An empty database is the normal state before content exists — the caller must be free to
     * fall back to generated documents rather than serve a deliberately empty index
     */
    public function testSeedReportsFailureWhenTheDatabaseIsEmpty(): void
    {
        $this->enableDevMode();

        $this->assertFalse(BifauxDevMode::create()->seed(Bifaux::singleton(), 'main'));
    }

    /**
     * Binary fields are index-only: Bifröst never returns one in a result, and on a site
     * indexing file contents they are what makes the corpus unusably large
     */
    public function testExcludesBinaryFieldsFromSeededDocuments(): void
    {
        $this->enableDevMode();
        $this->writeRecord('Apple pie recipe');

        $bifaux = Bifaux::singleton();
        BifauxDevMode::create()->seed($bifaux, 'main');

        $document = $this->seededDocuments($bifaux)[0];

        $this->assertArrayHasKey('title', $document);
        $this->assertArrayNotHasKey('attachment', $document);
    }

    public function testSeedsFromFixtureFilesInPreferenceToTheDatabase(): void
    {
        $this->enableDevMode();
        $this->writeRecord('Apple pie recipe');

        Config::modify()->set(BifauxDevMode::class, 'fixtures', [
            'main' => __DIR__ . '/fixtures/dev-documents.json',
        ]);

        $bifaux = Bifaux::singleton();

        $this->assertTrue(BifauxDevMode::create()->seed($bifaux, 'main'));
        $this->assertSame(
            ['Fixture pie recipe'],
            array_column($this->seededDocuments($bifaux), 'title')
        );
    }

    /**
     * Re-open the gate BifauxTestState closes, so the seeding paths are exercisable from a test
     */
    private function enableDevMode(): void
    {
        Config::modify()->set(BifauxDevMode::class, 'enabled', true);
        $this->setEnvironmentType('dev');
        // The cache is a dev-request optimisation; tests assert on freshly built documents
        Config::modify()->set(BifauxDevMode::class, 'seed_cache_ttl', 0);
    }

    /**
     * The environment type lives on the Kernel, not in config. SapphireTest nests the kernel
     * per test, so this is discarded on tear down.
     */
    private function setEnvironmentType(string $type): void
    {
        Injector::inst()->get(Kernel::class)->setEnvironment($type);
    }

    private function writeRecord(string $title): TestRecord
    {
        $record = TestRecord::create();
        $record->Title = $title;
        $record->write();

        return $record;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function seededDocuments(Bifaux $bifaux): array
    {
        return $bifaux->getEngine()->getDocuments($bifaux->resolveEngineName('main'));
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
                            'attachment' => [
                                'property' => 'Summary',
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
