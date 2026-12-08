<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Suggest\Definition;

use Pollora\MeiliScout\Suggest\Template\SuggestTemplate;

/**
 * One group of suggestions of a field: the posts of some types, the terms of
 * some taxonomies, or the documents of another plugin's index
 * (meiliscout/indexables), with its own limit, label and template.
 */
final class SuggestSource
{
    public const string POSTS = 'posts';

    public const string TERMS = 'terms';

    public const string INDEX = 'index';

    public const array TYPES = [self::POSTS, self::TERMS, self::INDEX];

    /**
     * @param  list<string>  $objects  Post types (posts), taxonomies (terms), or the index's base name (index)
     * @param  string|callable|SuggestTemplate|null  $template  How a suggestion is drawn (docs/AUTOSUGGEST.md)
     * @param  list<string>  $fields  Document fields the template reads, besides the default suggestion's
     * @param  IndexSource|null  $index  What an index source reads in its documents
     */
    public function __construct(
        public readonly string $key,
        public readonly string $type,
        public readonly array $objects,
        public readonly int $limit,
        public readonly string $label,
        public readonly mixed $template = null,
        public readonly array $fields = [],
        public readonly ?IndexSource $index = null,
    ) {}

    public function isPosts(): bool
    {
        return $this->type === self::POSTS;
    }

    public function isIndex(): bool
    {
        return $this->type === self::INDEX;
    }

    /**
     * The base name of the index the source reads: posts, taxonomies, or another plugin's.
     */
    public function indexBase(): string
    {
        return match ($this->type) {
            self::POSTS => 'posts',
            self::TERMS => 'taxonomies',
            default => $this->objects[0],
        };
    }

    /**
     * The field a suggestion's title is read from, and the one Meilisearch marks the match in.
     */
    public function titleField(): string
    {
        return match ($this->type) {
            self::POSTS => 'post_title',
            self::TERMS => 'name',
            default => $this->index->title ?? '',
        };
    }

    /**
     * The Meilisearch filter of this source alone: what the client adds to its
     * search, inside the token's wider one. For an index source, the filter it
     * declares (empty without one): the token only holds what every source of
     * the index may read together.
     */
    public function filter(): string
    {
        if ($this->isIndex()) {
            return (string) $this->index?->filter;
        }

        $values = implode(', ', array_map(static fn (string $value): string => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $this->objects));

        return ($this->isPosts() ? 'post_type' : 'taxonomy').' IN ['.$values.']';
    }
}
