<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Suggest\Definition;

/**
 * What an index source reads in the documents of another plugin's index: the
 * primary key (a suggestion's id), the title, where a suggestion leads, and
 * the filter its token adds to every search.
 */
final class IndexSource
{
    /**
     * @param  string|null  $url  The field holding a suggestion's address; without one, choosing a suggestion completes the field
     * @param  string|null  $filter  A Meilisearch filter browsers cannot widen
     */
    public function __construct(
        public readonly string $primaryKey,
        public readonly string $title,
        public readonly ?string $url = null,
        public readonly ?string $filter = null,
    ) {}
}
