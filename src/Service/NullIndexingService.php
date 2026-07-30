<?php

namespace TheSceneman\Bifaux\Service;

use SilverStripe\Dev\TestOnly;
use SilverStripe\Forager\Interfaces\DocumentInterface;
use SilverStripe\Forager\Interfaces\IndexingInterface;

/**
 * No-op indexing service. Forager's DataObjectDocument::toArray() calls validateField() on the
 * bound index service; this stub satisfies that dependency without any Bifröst management
 * credentials so Bifaux can reuse Forager's real document-building pipeline in tests.
 */
class NullIndexingService implements IndexingInterface, TestOnly
{

    public function addDocument(string $indexSuffix, DocumentInterface $document): ?string
    {
        return $document->getIdentifier();
    }

    public function removeDocument(string $indexSuffix, DocumentInterface $document): ?string
    {
        return $document->getIdentifier();
    }

    public function addDocuments(string $indexSuffix, array $documents): array
    {
        return [];
    }

    public function removeDocuments(string $indexSuffix, array $documents): array
    {
        return [];
    }

    public function getMaxDocumentSize(): int
    {
        return PHP_INT_MAX;
    }

    public function getDocument(string $indexSuffix, string $id): ?DocumentInterface
    {
        return null;
    }

    public function getDocuments(string $indexSuffix, array $ids): array
    {
        return [];
    }

    public function listDocuments(string $indexSuffix, ?int $pageSize = null, int $currentPage = 0): array
    {
        return [];
    }

    public function getDocumentTotal(string $indexSuffix): int
    {
        return 0;
    }

    public function clearIndexDocuments(string $indexSuffix, int $batchSize): int
    {
        return 0;
    }

    public function configure(): array
    {
        return [];
    }

    public function validateField(string $field): void
    {
        // Everything is valid in a mock
    }

    public function getExternalURL(): ?string
    {
        return null;
    }

    public function getExternalURLDescription(): ?string
    {
        return null;
    }

    public function getDocumentationURL(): ?string
    {
        return null;
    }

}
