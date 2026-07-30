<?php

namespace TheSceneman\Bifaux\Documents;

use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;
use TheSceneman\Bifaux\Schema\IndexSchema;

/**
 * Generates deterministic mock documents straight from the index schema — the zero-config
 * seeding path. Values are placeholders; pin realistic values for specific fields (e.g. a
 * locale that must satisfy a site's filters) via the generated_field_values config map.
 */
class GeneratedDocumentSource implements TestOnly
{

    use Configurable;
    use Injectable;

    /**
     * Map of search field name => value (or list of values, cycled per document) used instead
     * of the generated placeholder. Example:
     *
     * TheSceneman\Bifaux\Documents\GeneratedDocumentSource:
     *   generated_field_values:
     *     locale: en_NZ
     */
    private static array $generated_field_values = [];

    /**
     * @return array<int, array<string, mixed>>
     */
    public function generate(IndexSchema $schema, string $class, int $count): array
    {
        $baseClass = is_a($class, DataObject::class, true)
            ? DataObject::singleton($class)->baseClass()
            : $class;

        $identifierPrefix = strtolower(str_replace('\\', '_', $baseClass));
        $shortName = str_contains($class, '\\')
            ? substr($class, strrpos($class, '\\') + 1)
            : $class;

        $overrides = static::config()->get('generated_field_values') ?? [];
        $documents = [];

        for ($i = 1; $i <= $count; $i++) {
            $document = [
                'id' => sprintf('%s_%d', $identifierPrefix, $i),
                'record_id' => (string) $i,
                'record_base_class' => $baseClass,
                'source_class' => $class,
            ];

            foreach ($schema->getFieldsForClass($class) as $fieldName => $field) {
                if (array_key_exists($fieldName, $document)) {
                    continue;
                }

                if (array_key_exists($fieldName, $overrides)) {
                    $override = $overrides[$fieldName];
                    $document[$fieldName] = is_array($override)
                        ? $override[($i - 1) % count($override)]
                        : $override;

                    continue;
                }

                $document[$fieldName] = match ($field->getOption('type')) {
                    'number' => $i,
                    'binary' => base64_encode('bifaux'),
                    default => sprintf('Mock %s %d %s', $shortName, $i, $fieldName),
                };
            }

            $documents[] = $document;
        }

        return $documents;
    }

}
