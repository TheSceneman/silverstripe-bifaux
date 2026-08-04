<?php

namespace TheSceneman\Bifaux\Dev;

use Psr\SimpleCache\CacheInterface;
use SilverStripe\Control\Director;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Flushable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\i18n\i18n;
use TheSceneman\Bifaux\Bifaux;
use TheSceneman\Bifaux\Documents\DataObjectDocumentSource;
use TheSceneman\Bifaux\Schema\IndexSchema;
use TheSceneman\Bifaux\Schema\IndexSchemaService;

/**
 * Dev-mode mock: lets Bifaux answer real browser requests, so search controllers, templates and
 * facet UI can be built and prototyped before a Bifröst endpoint exists or is credentialed.
 *
 * Enabling it takes two things, and both are required:
 *
 * 1. `SS_ENVIRONMENT_TYPE=dev` — never test, never live
 * 2. `BIFAUX_MOCK_SEARCH=1` in the local .env — a per-developer opt-in that is never committed
 *
 * Both are checked by the `Only` block on _config/dev-mock.yml, and that same block is what
 * registers the Injector services and flips the `enabled` flag below. One block doing both is
 * deliberate: the flag and the wiring cannot drift apart, so app code that wants to know
 * whether it is looking at mock results can just ask isEnabled().
 */
class BifauxDevMode implements Flushable
{

    use Configurable;
    use Injectable;

    /**
     * Set to true by _config/dev-mock.yml when the dev + env var gate passes. Set it back to
     * false in a later config block to hard-disable the mock without touching your .env.
     */
    private static bool $enabled = false;

    /**
     * Seed the mock from the DataObjects actually in your dev database, through Forager's own
     * document pipeline — so you search your real content, just without a search engine.
     * Documents come from the current versioned stage (Live on the front end), which is the
     * same content real indexing would have sent.
     */
    private static bool $seed_from_database = true;

    /**
     * Cap on DataObjects loaded per included class when seeding from the database. Building
     * documents is not cheap — every configured `property` getter runs, and a File's
     * `_attachment` field base64-encodes the file — so this is a build-cost budget rather than
     * a corpus size.
     */
    private static int $seed_from_database_limit = 100;

    /**
     * How long built documents are cached for, in seconds. Without this, every search request
     * rebuilds the whole corpus. Lower it if you are editing content and want the mock to
     * follow along; set 0 to disable caching; `?flush=1` always clears it.
     */
    private static int $seed_cache_ttl = 300;

    /**
     * Index field types dropped from database-seeded documents. `binary` is excluded by
     * default because it is index-only: Bifröst never returns a binary field in a search
     * result, so keeping it buys nothing — and a site indexing file contents (a base64
     * `_attachment`) would otherwise build a corpus hundreds of megabytes wide on every
     * dev request.
     *
     * @var string[]
     */
    private static array $seed_exclude_field_types = ['binary'];

    /**
     * Fixture files to seed instead of the database, keyed by index suffix. Each value is a
     * path, or a list of paths, absolute or relative to the project root:
     *
     * TheSceneman\Bifaux\Dev\BifauxDevMode:
     *   fixtures:
     *     main: app/fixtures/search-documents.json
     */
    private static array $fixtures = [];

    public static function isEnabled(): bool
    {
        // Director::isDev() is re-checked here rather than trusted from the config gate alone:
        // the config manifest is cached, and that cache can outlive a change of environment
        // type. The mock must fail closed.
        return Director::isDev() && (bool) static::config()->get('enabled');
    }

    /**
     * Clear cached documents on ?flush=1, so a dev who has just published something can see it
     * in search without waiting out the TTL
     */
    public static function flush(): void
    {
        if (!static::isEnabled()) {
            return;
        }

        static::cache()->clear();
    }

    /**
     * Seed an un-seeded index for a dev request. Returns false when dev mode is off or has
     * nothing to offer, which leaves Bifaux's generated-document fallback to run.
     */
    public function seed(Bifaux $bifaux, string $index): bool
    {
        if (!static::isEnabled()) {
            return false;
        }

        $paths = $this->fixturePathsFor($index);

        if ($paths) {
            foreach ($paths as $path) {
                $bifaux->addDocumentsFromFile($index, $path);
            }

            return true;
        }

        if (!static::config()->get('seed_from_database')) {
            return false;
        }

        $documents = $this->documentsFromDatabase(
            $index,
            (int) static::config()->get('seed_from_database_limit')
        );

        // An empty dev database is the normal state before content exists — fall through to
        // generated documents rather than serving an index that is empty on purpose
        if (!$documents) {
            return false;
        }

        $bifaux->addDocuments($index, $documents);

        return true;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function documentsFromDatabase(string $index, int $limit): array
    {
        $ttl = (int) static::config()->get('seed_cache_ttl');

        if ($ttl < 1) {
            return $this->buildDocuments($index, $limit);
        }

        $cache = static::cache();
        // Fluent switches which translations DataObject::get() returns, so the active locale
        // is part of the identity of the corpus
        $key = sprintf('%s_%d_%s', $index, $limit, i18n::get_locale());
        $documents = $cache->get($key);

        if (is_array($documents)) {
            return $documents;
        }

        $documents = $this->buildDocuments($index, $limit);
        $cache->set($key, $documents, $ttl);

        return $documents;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildDocuments(string $index, int $limit): array
    {
        $schema = IndexSchemaService::create()->getSchema($index);

        return DataObjectDocumentSource::create()->fromAllInIndex(
            $schema,
            $limit,
            $this->excludedFields($schema)
        );
    }

    /**
     * @return string[]
     */
    private function excludedFields(IndexSchema $schema): array
    {
        $types = static::config()->get('seed_exclude_field_types') ?? [];

        if (!$types) {
            return [];
        }

        $excluded = [];

        foreach ($schema->getAllFields() as $name => $field) {
            if (!in_array($field->getOption('type'), $types, true)) {
                continue;
            }

            $excluded[] = $name;
        }

        return $excluded;
    }

    private static function cache(): CacheInterface
    {
        return Injector::inst()->get(CacheInterface::class . '.bifauxDevMode');
    }

    /**
     * @return string[]
     */
    private function fixturePathsFor(string $index): array
    {
        $fixtures = static::config()->get('fixtures')[$index] ?? null;

        if ($fixtures === null) {
            return [];
        }

        $paths = [];

        foreach ((array) $fixtures as $path) {
            $paths[] = Director::is_absolute($path)
                ? $path
                : sprintf('%s/%s', Director::baseFolder(), ltrim($path, '/'));
        }

        return $paths;
    }

}
