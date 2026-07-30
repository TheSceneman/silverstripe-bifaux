<?php

namespace TheSceneman\Bifaux\Documents;

use InvalidArgumentException;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Dev\TestOnly;
use Symfony\Component\Yaml\Yaml;

/**
 * Explicit documents for tests that need exact values without database objects. Accepts an
 * inline array of documents, or a .json / .yml file of them.
 */
class FixtureDocumentSource implements TestOnly
{

    use Injectable;

    /**
     * @param array<int, array<string, mixed>> $documents
     * @return array<int, array<string, mixed>>
     */
    public function fromArray(array $documents): array
    {
        foreach ($documents as $i => $document) {
            if (!is_array($document)) {
                throw new InvalidArgumentException(sprintf('Document at index %d is not an array', $i));
            }

            if (!array_key_exists('id', $document)) {
                throw new InvalidArgumentException(sprintf(
                    'Document at index %d has no "id" field — every Bifröst document needs one',
                    $i
                ));
            }
        }

        return array_values($documents);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function fromFile(string $path): array
    {
        if (!is_readable($path)) {
            throw new InvalidArgumentException(sprintf('Fixture file not readable: %s', $path));
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        $documents = match ($extension) {
            'json' => json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR),
            'yml', 'yaml' => Yaml::parseFile($path),
            default => throw new InvalidArgumentException(sprintf(
                'Unsupported fixture extension "%s" (use .json, .yml or .yaml)',
                $extension
            )),
        };

        if (!is_array($documents)) {
            throw new InvalidArgumentException(sprintf('Fixture file %s did not parse to a list', $path));
        }

        return $this->fromArray($documents);
    }

}
