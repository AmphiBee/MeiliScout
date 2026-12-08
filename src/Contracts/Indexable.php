<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Contracts;

interface Indexable
{
    /**
     * Returns the Meilisearch index name.
     */
    public function getIndexName(): string;

    /**
     * Returns the primary key name for data indexed by Meilisearch.
     */
    public function getPrimaryKey(): string;

    /**
     * Returns the index configuration.
     *
     * @return array<string, mixed>
     */
    public function getIndexSettings(): array;

    /**
     * Retrieves the items to index.
     *
     * @param  int|null  $offset  Optional starting offset
     * @param  int|null  $limit  Optional maximum number of items
     * @return iterable<mixed>
     */
    public function getItems(?int $offset = null, ?int $limit = null): iterable;

    /**
     * Formats an item for indexing.
     *
     * @return array<string, mixed>
     */
    public function formatForIndexing(mixed $item): array;

    /**
     * Formats an item for search.
     *
     * @param  array<string, mixed>  $hit
     */
    public function formatForSearch(array $hit): mixed;
}
