<?php

declare(strict_types=1);

// What the listings' runtime tests need beyond the shared stand-ins. The
// namespaced functions are only seen by the classes of their namespace, so that
// no function_exists() of src/ changes its answer.

namespace {
    require_once __DIR__.'/cases.php';

    if (! class_exists('WP', false)) {
        class WP
        {
            public string $request = '';

            /** @var list<string> */
            public array $public_query_vars = [];
        }
    }

    // Answers nothing unless a test says so, as a theme without a palette
    if (! function_exists('wp_get_global_settings')) {
        function wp_get_global_settings(...$args)
        {
            return wpAnswer('wp_get_global_settings', $args, []);
        }
    }
}

namespace Pollora\MeiliScout\Listings\Query {
    if (! function_exists(__NAMESPACE__.'\remove_accents')) {
        function remove_accents(string $text): string
        {
            return strtr($text, ['É' => 'E', 'é' => 'e', 'è' => 'e', 'à' => 'a']);
        }
    }
}

namespace Pollora\MeiliScout\Listings\State {
    if (! defined(__NAMESPACE__.'\OBJECT')) {
        define(__NAMESPACE__.'\OBJECT', 'OBJECT');
    }

    if (! function_exists(__NAMESPACE__.'\get_page_by_path')) {
        function get_page_by_path(...$args)
        {
            return \wpAnswer('get_page_by_path', $args);
        }
    }
}

namespace Pollora\MeiliScout\Tests\Unit\Listings {
    use Meilisearch\Client;
    use Pollora\MeiliScout\Fields\FieldRegistry;
    use Pollora\MeiliScout\Listings\Definition\DefinitionRegistry;
    use Pollora\MeiliScout\Listings\Definition\ListingDefinition;
    use Pollora\MeiliScout\Listings\Language\LanguageAdapter;
    use Pollora\MeiliScout\Listings\Language\Languages;
    use Pollora\MeiliScout\Listings\Language\Translations;
    use Pollora\MeiliScout\Listings\Listings;
    use Pollora\MeiliScout\Listings\State\PathFacetParser;
    use Pollora\MeiliScout\Services\ClientFactory;
    use Pollora\MeiliScout\Suggest\Definition\SuggestRegistry;

    /** What a stubbed wp_safe_redirect() throws, before the exit that follows it. */
    final class Redirected extends \RuntimeException
    {
        public function __construct(public readonly string $url, public readonly int $status)
        {
            parent::__construct($url);
        }
    }

    /**
     * A multilingual site: translations by "id:language", terms by slug.
     */
    final class FakeLanguage implements LanguageAdapter
    {
        /** @var array<string, int> */
        public array $posts = [];

        /** @var array<string, \WP_Term> */
        public array $terms = [];

        /** @var array<string, string> */
        public array $termLanguages = [];

        /** @var array<string, \WP_Term> by "slug:language" */
        public array $translations = [];

        public int $booted = 0;

        /**
         * @param  list<string>  $all
         */
        public function __construct(public string $current = 'en', public array $all = ['en', 'fr']) {}

        public function current(): string
        {
            return $this->current;
        }

        public function default(): string
        {
            return $this->all[0] ?? '';
        }

        public function languages(): array
        {
            return $this->all;
        }

        public function locale(string $language): string
        {
            return $language;
        }

        public function post(int $postId, string $language): ?int
        {
            return $this->posts["{$postId}:{$language}"] ?? null;
        }

        public function postLanguage(int $postId): string
        {
            return '';
        }

        public function termLanguage(\WP_Term $term): string
        {
            return $this->termLanguages[$term->slug] ?? '';
        }

        public function translateTerm(\WP_Term $term, string $language): ?\WP_Term
        {
            return $this->translations["{$term->slug}:{$language}"] ?? null;
        }

        public function findTerm(string $slug, string $taxonomy): ?\WP_Term
        {
            return $this->terms[$slug] ?? null;
        }

        public function in(string $language, callable $callback): mixed
        {
            $previous = $this->current;
            $this->current = $language;

            try {
                return $callback();
            } finally {
                $this->current = $previous;
            }
        }

        public function baseArgs(array $args): array
        {
            return $args;
        }

        public function boot(): void
        {
            $this->booted++;
        }
    }

    function wpTerm(int $id, string $slug, ?string $name = null, int $parent = 0, string $taxonomy = 'category'): \WP_Term
    {
        $term = new \WP_Term;
        $term->term_id = $id;
        $term->term_taxonomy_id = $id + 1000;
        $term->slug = $slug;
        $term->name = $name ?? ucfirst($slug);
        $term->parent = $parent;
        $term->taxonomy = $taxonomy;

        return $term;
    }

    function wpUser(int $id, string $slug, string $name): \WP_User
    {
        $user = new \WP_User;
        $user->ID = $id;
        $user->user_nicename = $slug;
        $user->display_name = $name;

        return $user;
    }

    /**
     * A site indexing posts and pages, with nothing left of an earlier request.
     */
    function freshSite(): void
    {
        forgetSite();
        $GLOBALS['wp_options'] = [
            'meiliscout/indexed_post_types' => ['post', 'page'],
            'meiliscout/indexed_meta_keys' => ['color', 'price', 'featured'],
        ];
        $GLOBALS['wp_rewrite'] = new \WP_Rewrite;
    }

    function forgetSite(): void
    {
        DefinitionRegistry::reset();
        SuggestRegistry::reset();
        FieldRegistry::flush(true);
        Listings::forget();
        Translations::forget();
        PathFacetParser::forget();
        Languages::use(null);
        ClientFactory::reset();
        $GLOBALS['wp_options'] = [];
        $GLOBALS['actions'] = [];
        unset($GLOBALS['wp'], $GLOBALS['wp_query'], $GLOBALS['wp_version'], $GLOBALS['wp_locale']);
        unset($_SERVER['REQUEST_URI'], $_SERVER['QUERY_STRING'], $_SERVER['REQUEST_METHOD']);
    }

    /**
     * @param  array<string, mixed>  $args
     */
    function declareListing(array $args = [], string $id = 'news'): ListingDefinition
    {
        DefinitionRegistry::declare($id, $args + ['post_types' => ['post']]);

        return DefinitionRegistry::get($id);
    }

    /** The client searches go through. */
    function useClient(Client $client): void
    {
        \Closure::bind(fn () => ClientFactory::$instance = $client, null, ClientFactory::class)();
    }
}
