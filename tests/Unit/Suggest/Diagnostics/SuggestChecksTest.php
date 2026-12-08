<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Suggest\Diagnostics;

use Pollora\MeiliScout\Contracts\Indexable;
use Pollora\MeiliScout\Indexables\PostIndexable;
use Pollora\MeiliScout\Listings\Language\Languages;
use Pollora\MeiliScout\Services\IndexNames;
use Pollora\MeiliScout\Suggest\Definition\SuggestRegistry;
use Pollora\MeiliScout\Suggest\Definition\SuggestSource;
use Pollora\MeiliScout\Suggest\Diagnostics\SuggestChecks;
use Pollora\MeiliScout\Suggest\Template\SuggestTemplate;

use function Pollora\MeiliScout\Tests\SeoArea\isolate;
use function Pollora\MeiliScout\Tests\SeoArea\meilisearch;
use function Pollora\MeiliScout\Tests\SeoArea\restore;
use function Pollora\MeiliScout\Tests\SeoArea\searchAnswer;

use Pollora\MeiliScout\Tests\SeoArea\TwoLanguages;

require_once dirname(__DIR__, 2).'/Listings/Seo/support.php';

const PLACES = 'example_test_places';

/**
 * Another plugin's index, as meiliscout/indexables gives it.
 */
function places(): Indexable
{
    return new class implements Indexable
    {
        public function getIndexName(): string
        {
            return IndexNames::target('places');
        }

        public function getPrimaryKey(): string
        {
            return 'id';
        }

        public function getIndexSettings(): array
        {
            return [];
        }

        public function getItems(?int $offset = null, ?int $limit = null): iterable
        {
            return [];
        }

        public function formatForIndexing(mixed $item): array
        {
            return [];
        }

        public function formatForSearch(array $hit): array
        {
            return $hit;
        }
    };
}

/**
 * Meilisearch holding these documents; places: all of them, and those a filter lets through.
 */
function engine(array $posts = ['post' => 5], array $terms = ['category' => 2], int $places = 4, int $filtered = 3, ?int $refuse = null): \ArrayObject
{
    return meilisearch(fn (string $method, string $path) => match (true) {
        $refuse !== null && str_ends_with($path, '/search') => $refuse,
        $path === '/indexes/example_test_posts/search' => searchAnswer(['post_type' => $posts]),
        $path === '/indexes/example_test_taxonomies/search' => searchAnswer(['taxonomy' => $terms]),
        $path === '/indexes/'.PLACES.'/stats' => ['numberOfDocuments' => $places, 'isIndexing' => false, 'fieldDistribution' => []],
        $path === '/indexes/'.PLACES.'/documents/fetch' => ['results' => [], 'offset' => 0, 'limit' => 1, 'total' => $filtered],
        default => null,
    });
}

function field(array $args = [], string $id = 'main'): array
{
    SuggestRegistry::declare($id, $args + ['sources' => ['articles' => ['post_types' => ['post']]]]);

    return SuggestChecks::report($id);
}

/**
 * @return list<string>
 */
function codes(array $report): array
{
    return array_map(fn (array $check): string => $check['level'].':'.$check['code'], $report['checks']);
}

function message(array $report, string $code): string
{
    return array_column($report['checks'], 'message', 'code')[$code] ?? '';
}

beforeEach(function () {
    isolate();
    $GLOBALS['filters']['meiliscout/indexables'] = [new PostIndexable, places()];
    // A key that can sign tokens, for the indexes the fields read
    $GLOBALS['wp_options']['meiliscout/suggest_key'] = [
        'uid' => '3f1c2a9e-8b7d-4c6a-9e1f-2a3b4c5d6e7f',
        'key' => str_repeat('k', 40),
        'indexes' => ['example_test_posts', 'example_test_taxonomies', PLACES],
    ];
    $GLOBALS['wp_options']['meiliscout/listings_public_host'] = 'https://search.example.test';
    wpStub('get_post_status', 'publish');
});
afterEach(fn () => restore());

it('describes a field and its sources, with nothing to say', function () {
    $requests = engine(['post' => 5, 'page' => 1]);

    $report = field(['sources' => [
        'articles' => ['post_types' => ['post', 'page'], 'label' => 'Articles', 'limit' => 4],
        'topics' => ['type' => 'terms', 'taxonomies' => ['category']],
    ]]);

    expect($report)->toMatchArray(['id' => 'main', 'source' => 'php', 'post' => null, 'valid' => true, 'transport' => 'direct', 'checks' => []])
        ->and($report['sources'])->toBe([
            ['key' => 'articles', 'type' => 'posts', 'objects' => ['post', 'page'], 'limit' => 4, 'label' => 'Articles', 'template' => 'default', 'documents' => 6],
            ['key' => 'topics', 'type' => 'terms', 'objects' => ['category'], 'limit' => 3, 'label' => '', 'template' => 'default', 'documents' => 2],
        ])
        ->and(SuggestChecks::level($report))->toBeNull();

    // The probe searches each index the token opens, as a browser would
    $probes = array_values(array_filter($requests->getArrayCopy(), fn (array $request): bool => ($request['body']['limit'] ?? null) === 1));

    expect(array_column($probes, 'path'))->toBe(['/indexes/example_test_posts/search', '/indexes/example_test_taxonomies/search'])
        ->and(implode(' ', $probes[0]['headers']))->toContain('Bearer eyJ')->not->toContain('admin-key-for-tests');
});

it('says why a field is refused', function () {
    engine();
    SuggestRegistry::declare('bad', ['sources' => []]);

    $report = SuggestChecks::report('bad');

    expect($report['valid'])->toBeFalse()
        ->and(codes($report))->toBe(['error:definition'])
        ->and($report['checks'][0]['message'])->toBe('sources is required: at least one group of suggestions.')
        ->and($report['sources'])->toBe([]);
});

it('says a field that is not declared', function () {
    engine();

    $report = SuggestChecks::report('block-gone');

    expect($report)->toMatchArray(['valid' => false, 'source' => 'block', 'id' => 'block-gone'])
        ->and($report['checks'])->toBe([['level' => 'error', 'code' => 'definition', 'message' => 'This field is not declared.']]);
});

it('names the post holding a field\'s block', function (string $status, ?string $url) {
    engine();
    $GLOBALS['wp_options']['meiliscout/block_suggests'] = ['block-a1' => ['post' => 9]];
    $GLOBALS['posts'] = [9 => new \WP_Post(9)];
    wpStub('get_the_title', 'Search &amp; find');
    wpStub('get_permalink', 'https://example.test/search/');
    wpStub('get_post_status', $status);

    $report = field(id: 'block-a1');

    expect($report['source'])->toBe('block')
        ->and($report['post'])->toBe(['id' => 9, 'title' => 'Search & find', 'edit' => null, 'url' => $url]);
})->with([
    ['publish', 'https://example.test/search/'],
    ['draft', null],
]);

it('says Meilisearch cannot be reached, and nothing more of the content', function () {
    $report = field();

    expect(codes($report))->toBe(['error:engine', 'error:token']);
});

it('counts nothing as unknown rather than empty', function () {
    $report = field();

    expect($report['sources'][0]['documents'])->toBeNull();
});

it('warns of the content a source reads that is not in the index', function () {
    engine(posts: [], terms: ['post_tag' => 2]);

    $report = field(['sources' => [
        'articles' => ['post_types' => ['post']],
        'topics' => ['type' => 'terms', 'taxonomies' => ['category', 'post_tag']],
    ]]);

    expect(codes($report))->toBe(['warning:empty_source', 'warning:empty_source'])
        ->and($report['checks'][0]['message'])->toContain('“articles”: no published “post”')
        ->and($report['checks'][1]['message'])->toContain('“topics”: no term of “category”')
        ->and(SuggestChecks::level($report))->toBe('warning');
});

it('says nothing of the content it could not count', function () {
    meilisearch(fn (string $method, string $path) => $path === '/indexes/example_test_posts/search' ? 500 : searchAnswer(['taxonomy' => ['category' => 1]]));

    $report = field(['transport' => 'rest', 'sources' => [
        'articles' => ['post_types' => ['post']],
        'topics' => ['type' => 'terms', 'taxonomies' => ['category']],
    ]]);

    expect(codes($report))->toBe(['info:transport'])
        ->and(array_column($report['sources'], 'documents'))->toBe([null, 1]);
});

it('warns that an older index suggests no featured image', function (int $schema, array $expected) {
    engine();
    $GLOBALS['wp_options']['meiliscout/schema_version'] = ['posts' => $schema, 'taxonomies' => 4];

    expect(codes(field()))->toBe($expected);
})->with([[5, ['warning:schema']], [6, []]]);

it('says terms are suggested in every language on a multilingual site', function () {
    engine();
    Languages::use(new TwoLanguages);

    $report = field(['transport' => 'rest', 'sources' => ['topics' => ['type' => 'terms', 'taxonomies' => ['category']]]]);

    expect(codes($report))->toBe(['info:terms_languages', 'info:transport']);
});

it('counts another plugin\'s index exactly, filtered or not', function (?string $filter, int $count, string $path) {
    $requests = engine(places: 4, filtered: 3);
    $source = ['type' => 'index', 'index' => 'places', 'title' => 'name'] + ($filter === null ? [] : ['filter' => $filter]);

    $report = field(['sources' => ['spots' => $source]]);

    expect($report['sources'][0]['documents'])->toBe($count)
        ->and(array_column($requests->getArrayCopy(), 'path'))->toContain($path)
        ->and(codes($report))->toBe(['info:index_fields'])
        ->and(message($report, 'index_fields'))->toContain('every field of the index “places”');

    if ($filter !== null) {
        $fetch = array_values(array_filter($requests->getArrayCopy(), fn (array $request): bool => $request['path'] === $path));
        expect($fetch[0]['body'])->toMatchArray(['filter' => [$filter], 'limit' => 1]);
    }
})->with([
    'every document' => [null, 4, '/indexes/'.PLACES.'/stats'],
    'a filter' => ['open = true', 3, '/indexes/'.PLACES.'/documents/fetch'],
]);

it('tells an empty index from a filter that lets nothing through', function (int $all, string $says) {
    engine(places: $all, filtered: 0);

    $report = field(['sources' => ['spots' => ['type' => 'index', 'index' => 'places', 'title' => 'name', 'filter' => 'open = true']]]);

    expect(codes($report))->toBe(['warning:empty_source', 'info:index_fields'])
        ->and(message($report, 'empty_source'))->toContain($says);
})->with([
    'a filter' => [4, 'no document of the index “places” passes its filter'],
    'an empty index' => [0, 'the index “places” holds no document'],
]);

it('cannot count an index it cannot ask', function () {
    expect(SuggestChecks::indexDocuments('places'))->toBeNull();

    meilisearch(fn () => 500);

    expect(SuggestChecks::indexDocuments('places'))->toBeNull()
        ->and(SuggestChecks::termDocuments())->toBeNull();
});

it('says no token can be signed without a key', function () {
    engine();
    unset($GLOBALS['wp_options']['meiliscout/suggest_key']);
    $GLOBALS['transients']['meiliscout_suggest_key_failed'] = 1;

    $report = field();

    expect(codes($report))->toBe(['error:token'])
        ->and(SuggestChecks::level($report))->toBe('error');
});

it('says what Meilisearch answered to a search with the token', function () {
    meilisearch(fn (string $method, string $path, ?array $body) => ($body['limit'] ?? null) === 1 ? 403 : searchAnswer(['post_type' => ['post' => 1]]));

    $report = field();

    expect(codes($report))->toBe(['error:token_refused'])
        ->and(message($report, 'token_refused'))->toContain('refused by the test');
});

it('checks where browsers reach Meilisearch', function (?string $host, bool $https, array $expected) {
    engine();
    if ($host === null) {
        unset($GLOBALS['wp_options']['meiliscout/listings_public_host']);
    } else {
        $GLOBALS['wp_options']['meiliscout/listings_public_host'] = $host;
    }
    wpStub('is_ssl', $https);

    expect(codes(field()))->toBe($expected);
})->with([
    'no public address' => [null, true, ['warning:public_host']],
    'mixed content' => ['http://search.example.test', true, ['error:mixed_content']],
    'plain on a plain site' => ['http://search.example.test', false, []],
    'secure' => ['https://search.example.test', true, []],
]);

it('names the server\'s address when no public one is set', function () {
    engine();
    unset($GLOBALS['wp_options']['meiliscout/listings_public_host']);

    expect(message(field(), 'public_host'))->toContain('http://meili.example.test:7700');
});

it('names the JavaScript template a theme must register', function () {
    engine();

    $report = field(['sources' => ['articles' => ['post_types' => ['post'], 'template' => 'js:card']]]);

    expect(codes($report))->toBe(['info:js_template'])
        ->and(message($report, 'js_template'))->toContain('“articles”', 'suggestTemplates[“card”]')
        ->and(SuggestChecks::level($report))->toBe('info');
});

it('says in a word how a source is drawn', function (mixed $template, string $kind) {
    $source = new SuggestSource('a', 'posts', ['post'], 5, '', $template);

    expect(SuggestChecks::templateKind($source))->toBe($kind);
})->with([
    [null, 'default'],
    ['js:card', 'js'],
    ['blade:search.card', 'blade'],
    ['twig:card.twig', 'twig'],
    ['  <li>{{title}}</li>', 'html'],
    ['parts/card', 'part'],
    [[SuggestChecks::class, 'level'], 'callable'],
]);

it('says a template object is a class', function () {
    $template = $this->createStub(SuggestTemplate::class);

    expect(SuggestChecks::templateKind(new SuggestSource('a', 'posts', ['post'], 5, '', $template)))->toBe('class');
});

it('gives the worst level of its checks', function (array $levels, ?string $worst) {
    expect(SuggestChecks::level(['checks' => array_map(fn (string $level): array => ['level' => $level], $levels)]))->toBe($worst);
})->with([
    [['info', 'warning', 'error'], 'error'],
    [['info', 'warning'], 'warning'],
    [['info'], 'info'],
]);

it('reports every declared field, the documents asked once', function () {
    $requests = engine();
    SuggestRegistry::declare('one', ['transport' => 'rest', 'sources' => ['a' => ['post_types' => ['post']]]]);
    SuggestRegistry::declare('two', ['transport' => 'rest', 'sources' => ['a' => ['post_types' => ['post']]]]);

    $reports = SuggestChecks::all();

    expect(array_column($reports, 'id'))->toBe(['one', 'two'])
        ->and(array_column($requests->getArrayCopy(), 'path'))->toBe(['/indexes/example_test_posts/search', '/indexes/example_test_taxonomies/search']);
});

it('asks again for no field once Meilisearch could not say', function () {
    $requests = meilisearch(fn () => 500);
    SuggestRegistry::declare('one', ['transport' => 'rest', 'sources' => ['a' => ['post_types' => ['post']]]]);
    SuggestRegistry::declare('two', ['transport' => 'rest', 'sources' => ['a' => ['post_types' => ['post']]]]);

    $reports = SuggestChecks::all();

    expect(codes($reports[1]))->toBe(['error:engine', 'info:transport'])
        ->and($requests)->toHaveCount(2);
});
