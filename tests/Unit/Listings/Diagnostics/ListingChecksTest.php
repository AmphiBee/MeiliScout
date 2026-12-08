<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Diagnostics;

use Pollora\MeiliScout\Fields\FieldRegistry;
use Pollora\MeiliScout\Listings\Definition\DefinitionRegistry;
use Pollora\MeiliScout\Listings\Diagnostics\ListingChecks;
use Pollora\MeiliScout\Listings\Language\Languages;

use function Pollora\MeiliScout\Tests\SeoArea\isolate;
use function Pollora\MeiliScout\Tests\SeoArea\listing;
use function Pollora\MeiliScout\Tests\SeoArea\meilisearch;
use function Pollora\MeiliScout\Tests\SeoArea\restore;
use function Pollora\MeiliScout\Tests\SeoArea\rulesTable;
use function Pollora\MeiliScout\Tests\SeoArea\searchAnswer;

use Pollora\MeiliScout\Tests\SeoArea\TwoLanguages;

require_once dirname(__DIR__).'/Seo/support.php';

/**
 * The posts and terms the collision checks find, and the SQL they ran.
 */
class SitePosts
{
    public string $posts = 'wp_posts';

    public string $terms = 'wp_terms';

    public string $term_taxonomy = 'wp_term_taxonomy';

    /** @var list<string> */
    public array $sql = [];

    /** @param list<string> $slugs Shared by several terms */
    public function __construct(public array $found = [], public array $slugs = []) {}

    public function esc_like(string $text): string
    {
        return addcslashes($text, '_%\\');
    }

    public function prepare(string $sql, mixed ...$args): string
    {
        return vsprintf(str_replace('%s', "'%s'", str_replace("'%'", "'%%'", $sql)), $args);
    }

    public function get_col(string $sql): array
    {
        $this->sql[] = $sql;

        return str_starts_with($sql, 'SELECT t.slug') ? $this->slugs : $this->found;
    }
}

/**
 * The codes of a report's checks, each with its level.
 *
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

/**
 * A routed listing with a taxonomy in the path, all well: 5 published posts, 5 indexed.
 */
function healthy(string $id = 'projects', array $args = []): array
{
    listing($id, $args + ['route' => ['page' => 5], 'facets' => ['category' => ['source' => 'taxonomy:category', 'path' => 'in']]]);

    return ListingChecks::report($id, ['post' => 5]);
}

beforeEach(function () {
    isolate();
    $GLOBALS['wpdb'] = new SitePosts;
    wpStub('get_taxonomy', fn (string $name) => (object) ['name' => $name, 'object_type' => ['post'], 'hierarchical' => $name === 'category', 'labels' => (object) ['singular_name' => 'Category']]);
    wpStub('get_post_status', 'publish');
    wpStub('get_permalink', fn (mixed $post): string => 'https://example.test/?p='.(is_object($post) ? $post->ID : $post));
    wpStub('get_locale', 'fr_FR');
    FieldRegistry::flush(true);
});
afterEach(function () {
    FieldRegistry::flush(true);
    restore();
});

it('describes a healthy listing, with nothing to say', function () {
    rulesTable();
    $GLOBALS['wpdb']->add(1, 'projects', '', '', []);
    $GLOBALS['wpdb']->add(2, 'other', '', '', []);
    $table = $GLOBALS['wpdb'];
    $GLOBALS['wpdb'] = new class($table) extends SitePosts
    {
        public string $prefix = 'wp_';

        public function __construct(private object $rules)
        {
            parent::__construct();
        }

        public function get_results(string $sql, string $output): array
        {
            return $this->rules->get_results($sql, $output);
        }
    };
    wpStub('get_post_type_object', fn () => (object) ['labels' => (object) ['name' => 'Articles']]);

    $report = healthy();

    expect($report)->toMatchArray([
        'id' => 'projects',
        'source' => 'php',
        'post' => null,
        'valid' => true,
        'post_types' => [['name' => 'post', 'label' => 'Articles']],
        'per_page' => 12,
        'transport' => 'fragment',
        'apply' => 'instant',
        'personalised' => false,
        'route' => 'page:5',
        'routes' => [['language' => '', 'locale' => 'fr_FR', 'url' => 'https://example.test/?p=5', 'post' => 5]],
        'default_sort' => 'date',
        'sorts' => [['key' => 'date', 'label' => 'Newest first', 'orderby' => 'date', 'order' => 'DESC']],
        'seo' => ['enabled' => true, 'max_depth' => 2, 'min_results' => 3, 'rules' => 1],
        'checks' => [],
    ])
        ->and(ListingChecks::level($report))->toBeNull();
});

it('labels a post type without one by its name', function () {
    wpStub('get_post_type_object', null);

    expect(healthy()['post_types'])->toBe([['name' => 'post', 'label' => 'post']]);
});

it('describes the facets and the parameters it reads', function () {
    FieldRegistry::declare('color', ['label' => 'Colour of the thing']);
    listing('projects', ['route' => ['page' => 5], 'facets' => [
        'category' => ['source' => 'taxonomy:category', 'path' => 'in'],
        'color' => ['source' => 'meta:color', 'logic' => 'and', 'param' => 'c'],
        'who' => ['source' => 'author'],
    ]]);

    $report = ListingChecks::report('projects', ['post' => 5]);
    [$category, $color, $who] = $report['facets'];

    expect($category)->toMatchArray(['key' => 'category', 'source' => 'taxonomy:category', 'field' => null, 'type' => 'list', 'logic' => 'or'])
        ->and((array) $category['path'])->toBe(['' => 'in'])
        ->and($color)->toMatchArray(['source' => 'meta:color', 'field' => 'Colour of the thing', 'logic' => 'and', 'param' => 'c'])
        ->and((array) $color['path'])->toBe([])
        ->and($who['source'])->toBe('author')
        ->and($report['parameters'])->toBe([
            ['name' => 'q', 'role' => 'search', 'reserved' => false],
            ['name' => 'sort', 'role' => 'sort', 'reserved' => false],
            ['name' => 'category', 'role' => 'facet:category', 'reserved' => false],
            ['name' => 'c', 'role' => 'facet:color', 'reserved' => false],
            ['name' => 'who', 'role' => 'facet:who', 'reserved' => false],
        ]);
});

it('says why a listing is refused, and nothing else', function () {
    DefinitionRegistry::declare('broken', ['post_types' => [], 'transport' => 'pigeon']);

    $report = ListingChecks::report('broken');

    expect($report['valid'])->toBeFalse()
        ->and(codes($report))->toBe(['error:definition', 'error:definition'])
        ->and($report['checks'][0]['message'])->toBe('post_types is required.')
        ->and($report)->not->toHaveKey('facets')
        ->and(ListingChecks::level($report))->toBe('error');
});

it('names the post holding a listing\'s block', function (string $status, ?string $url, mixed $edit) {
    $GLOBALS['wp_options']['meiliscout/block_listings'] = ['projects' => ['post' => 9]];
    $GLOBALS['posts'] = [9 => new \WP_Post(9)];
    wpStub('get_the_title', 'News &amp; more');
    wpStub('get_post_status', $status);
    wpStub('get_edit_post_link', $edit);

    $report = healthy();

    expect($report['source'])->toBe('block')
        ->and($report['post'])->toBe(['id' => 9, 'title' => 'News & more', 'edit' => $edit, 'url' => $url]);
})->with([
    'published' => ['publish', 'https://example.test/?p=9', 'https://example.test/edit'],
    'a draft, not editable' => ['draft', null, null],
]);

it('names no post when the block\'s is gone', function () {
    $GLOBALS['wp_options']['meiliscout/block_listings'] = ['projects' => ['post' => 9]];

    expect(healthy())->toMatchArray(['source' => 'block', 'post' => null]);
});

it('gives the worst level of its checks', function (array $levels, ?string $worst) {
    expect(ListingChecks::level(['checks' => array_map(fn (string $level): array => ['level' => $level], $levels)]))->toBe($worst);
})->with([
    [['info', 'warning', 'error'], 'error'],
    [['info', 'warning'], 'warning'],
    [['info'], 'info'],
    [[], null],
]);

it('asks the index for its published posts by type, in one search', function () {
    $requests = meilisearch(fn () => searchAnswer(['post_type' => ['post' => '4', 'page' => 2]]));

    expect(ListingChecks::documents())->toBe(['post' => 4, 'page' => 2])
        ->and($requests)->toHaveCount(1)
        ->and($requests[0]['path'])->toBe('/indexes/example_test_posts/search')
        ->and($requests[0]['body'])->toMatchArray(['filter' => 'post_status = "publish"', 'facets' => ['post_type'], 'limit' => 0]);
});

it('does not know the documents without Meilisearch, or when it refuses', function () {
    expect(ListingChecks::documents())->toBeNull();

    meilisearch(fn () => 500);

    expect(ListingChecks::documents())->toBeNull();
});

it('compares the published posts with the indexed ones', function (?array $documents, int $published, array $expected, string $says) {
    wpStub('wp_count_posts', (object) ['publish' => $published]);
    listing('projects', ['route' => ['page' => 5]]);

    $report = ListingChecks::report('projects', $documents);

    expect(codes($report))->toBe($expected)
        ->and(message($report, 'documents'))->toContain($says);
})->with([
    'unknown' => [null, 5, ['warning:documents'], 'could not be asked'],
    'none indexed' => [[], 5, ['error:documents'], 'no published post, the site has 5'],
    'some missing' => [['post' => 3], 5, ['warning:documents'], 'has 3 published post, the site 5'],
    'none anywhere' => [[], 0, [], ''],
    'all there' => [['post' => 5], 5, [], ''],
]);

it('warns of a taxonomy its post types do not have', function () {
    wpStub('get_taxonomy', fn () => (object) ['object_type' => ['page'], 'hierarchical' => false, 'labels' => (object) ['singular_name' => 'Tag']]);
    listing('projects', ['route' => ['page' => 5], 'facets' => ['tag' => ['source' => 'taxonomy:post_tag']]]);

    $report = ListingChecks::report('projects', ['post' => 5]);

    expect(codes($report))->toBe(['warning:taxonomy'])
        ->and(message($report, 'taxonomy'))->toContain('“tag”', '“post_tag”', 'post do not have');
});

it('asks for a full indexation when the index predates the terms\' ancestors', function (int $schema, array $expected) {
    $GLOBALS['wp_options']['meiliscout/schema_version'] = ['posts' => $schema];

    expect(codes(healthy()))->toBe($expected);
})->with([[4, ['error:schema']], [5, []]]);

it('warns of a facet with as many values as the index counts', function (int $values, array $expected) {
    $GLOBALS['filters']['meiliscout/post/max_values_per_facet'] = 3;
    $requests = meilisearch(fn () => searchAnswer(['taxonomies.category.tree' => array_fill(10, $values, 1)]));

    $report = healthy();

    expect(codes($report))->toBe($expected)
        ->and($requests[0]['body']['facets'])->toBe(['taxonomies.category.tree'])
        ->and($requests[0]['body']['filter'])->toContain('publish');
})->with([
    'at the limit' => [3, ['warning:facet_values']],
    'under it' => [2, []],
]);

it('says nothing of facet values Meilisearch cannot count', function () {
    meilisearch(fn () => 500);

    expect(codes(healthy()))->toBe([]);
});

it('says a listing without a route has no SEO view', function () {
    listing('projects');

    $report = ListingChecks::report('projects', ['post' => 5]);

    expect(codes($report))->toBe(['info:route'])
        ->and($report['route'])->toBeNull()
        ->and($report['routes'][0])->toMatchArray(['url' => null, 'post' => null]);
});

it('refuses a route that is not published', function (string $kind) {
    wpStub('get_post_status', 'draft');
    listing('projects', ['route' => [$kind => 5]]);

    $report = ListingChecks::report('projects', ['post' => 5]);

    expect(codes($report))->toBe(['error:route'])
        ->and(message($report, 'route'))->toContain('the post 5, is not published')
        ->and($report['route'])->toBe($kind.':5');
})->with(['page', 'post']);

it('refuses an archive route of a post type without an archive', function (mixed $link, array $expected) {
    wpStub('get_post_type_archive_link', $link);
    listing('projects', ['route' => ['archive' => 'post']]);

    $report = ListingChecks::report('projects', ['post' => 5]);

    expect(codes($report))->toBe($expected)
        ->and($report['route'])->toBe('archive:post');
})->with([
    'none' => [false, ['error:route']],
    'one' => ['https://example.test/blog/', []],
]);

it('warns of the languages the route\'s page is not translated in', function () {
    $languages = new TwoLanguages;
    $languages->posts[5] = ['en' => null];
    Languages::use($languages);

    $report = healthy();

    expect(codes($report))->toBe(['warning:translation'])
        ->and(message($report, 'translation'))->toContain('no translation in en')
        ->and($report['routes'])->toBe([
            ['language' => 'fr', 'locale' => 'fr_FR', 'url' => 'https://example.test/?p=5', 'post' => 5],
            ['language' => 'en', 'locale' => 'en_GB', 'url' => null, 'post' => null],
        ])
        ->and((array) $report['facets'][0]['path'])->toBe(['fr' => 'in', 'en' => 'in']);
});

it('warns of another listing on the same route, one with errors aside', function () {
    DefinitionRegistry::declare('broken', ['post_types' => [], 'route' => ['page' => 5]]);
    listing('twin', ['route' => ['page' => 5]]);
    listing('elsewhere', ['route' => ['page' => 6]]);

    $report = healthy();

    expect(codes($report))->toBe(['warning:shared_route'])
        ->and(message($report, 'shared_route'))->toContain('“twin”');
});

it('refuses the prefix WordPress writes its comment pages with', function () {
    $report = healthy(args: ['facets' => ['category' => ['source' => 'taxonomy:category', 'path' => 'comment']]]);

    expect(codes($report))->toBe(['error:prefix_wordpress']);
});

it('warns of the posts that hide a view of the path', function (array $route, string $condition) {
    $GLOBALS['wpdb'] = new SitePosts(['31']);
    wpStub('get_post_type_archive_link', 'https://example.test/blog/');
    wpStub('get_post_type', 'post');

    $report = healthy(args: ['route' => $route]);

    expect(codes($report))->toBe(['warning:prefix_post'])
        ->and(message($report, 'prefix_post'))->toContain('https://example.test/?p=31', '“category”', 'in-')
        ->and($GLOBALS['wpdb']->sql[0])->toContain($condition, "post_name LIKE 'in-%'", "NOT IN ('trash', 'auto-draft', 'inherit')");
})->with([
    'a child of the page' => [['page' => 5], 'post_parent = 5'],
    'a post of the archive' => [['archive' => 'post'], "post_type = 'post'"],
]);

it('looks under no page for a language that has none', function () {
    $languages = new TwoLanguages;
    $languages->posts[5] = ['fr' => null, 'en' => null];
    Languages::use($languages);
    $GLOBALS['wpdb'] = new SitePosts(['31']);

    expect(codes(healthy()))->toBe(['warning:translation', 'warning:translation'])
        ->and(array_filter($GLOBALS['wpdb']->sql, fn (string $sql): bool => str_starts_with($sql, 'SELECT ID')))->toBe([]);
});

it('warns of the term slugs several languages share', function () {
    Languages::use(new TwoLanguages);
    $GLOBALS['wpdb'] = new SitePosts(slugs: ['news', 'press']);

    $report = healthy();

    expect(codes($report))->toBe(['warning:term_slug'])
        ->and(message($report, 'term_slug'))->toContain('news, press')
        ->and(implode(' ', $GLOBALS['wpdb']->sql))->toContain("tt.taxonomy = 'category'");
});

it('refuses a parameter a plugin reads since the listing was declared', function () {
    $definition = listing('projects', ['route' => ['page' => 5]]);
    $GLOBALS['wp'] = new \WP;
    $GLOBALS['wp']->public_query_vars = ['m'];
    $GLOBALS['filters']['query_vars'] = ['m', $definition->searchParam];

    $report = ListingChecks::report('projects', ['post' => 5]);

    expect(codes($report))->toBe(['error:parameter'])
        ->and(message($report, 'parameter'))->toContain('“q” is reserved')
        ->and($report['parameters'][0]['reserved'])->toBeTrue();
});

it('reports every declared listing with the documents asked once', function () {
    $requests = meilisearch(fn () => searchAnswer(['post_type' => ['post' => 5]]));
    listing('one', ['route' => ['page' => 5]]);
    listing('two', ['route' => ['page' => 6]]);

    $reports = ListingChecks::all();

    expect(array_column($reports, 'id'))->toBe(['one', 'two'])
        ->and(array_merge(...array_column($reports, 'checks')))->toBe([])
        ->and($requests)->toHaveCount(1);
});
