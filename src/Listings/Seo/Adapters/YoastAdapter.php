<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Listings\Seo\Adapters;

use Pollora\MeiliScout\Listings\Seo\SeoView;
use Yoast\WP\SEO\Presentations\Indexable_Presentation;

/**
 * Yoast SEO (checked on 28.6). Its rel filters only run when it made a link
 * itself (on a page it counts `page`, not `paged`): the adjacent pages go on
 * its presentation instead.
 */
final class YoastAdapter extends Adapter
{
    public static function active(): bool
    {
        return defined('WPSEO_VERSION');
    }

    public function name(): string
    {
        return 'Yoast SEO';
    }

    public function hook(): void
    {
        add_filter('wpseo_robots', [$this, 'robots'], 20);
        add_filter('wpseo_canonical', [$this, 'canonical'], 20);
        add_filter('wpseo_frontend_presentation', [$this, 'presentation'], 20);
        add_filter('wpseo_opengraph_url', [$this, 'url'], 20);
        add_filter('wpseo_title', fn ($title): mixed => $this->ruleOr($title, 'title'), 20);
        add_filter('wpseo_opengraph_title', fn ($title): mixed => $this->ruleOr($title, 'title'), 20);
        add_filter('wpseo_metadesc', fn ($description): mixed => $this->ruleOr($description, 'description'), 20);
        add_filter('wpseo_opengraph_desc', fn ($description): mixed => $this->ruleOr($description, 'description'), 20);
        add_filter('wpseo_schema_graph', [$this, 'joinGraph'], 20);
        // Its breadcrumb, HTML and BreadcrumbList: the facets of the path after the page
        add_filter('wpseo_breadcrumb_links', [$this, 'breadcrumb'], 20);
    }

    /**
     * Yoast's robots, "index, follow, max-snippet:-1...".
     */
    public function robots(mixed $robots): mixed
    {
        $directives = $this->view()?->robots();

        if ($directives === null || ! is_string($robots)) {
            return $robots;
        }

        $robots = (string) preg_replace(['/\bno(index|follow)\b/', '/\b(index|follow)\b/'], ['$1', ''], $robots);
        $rest = array_filter(array_map(trim(...), explode(',', $robots)));

        return implode(', ', array_merge([$directives['index'] ? 'index' : 'noindex', 'follow'], $rest));
    }

    public function canonical(mixed $canonical): mixed
    {
        $view = $this->view();

        return $view instanceof SeoView ? $view->canonical ?? false : ($canonical);
    }

    /**
     * @param  Indexable_Presentation  $presentation
     */
    public function presentation(object $presentation): object
    {
        $view = $this->view();

        if ($view instanceof SeoView) {
            $presentation->rel_prev = (string) $view->prev;
            $presentation->rel_next = (string) $view->next;
        }

        return $presentation;
    }

    /**
     * @param  mixed  $links  [['url' => ..., 'text' => ...] or ['id' => ...], ...]
     */
    public function breadcrumb(mixed $links): mixed
    {
        if (! is_array($links)) {
            return $links;
        }

        foreach ($this->view()->crumbs ?? [] as $crumb) {
            $links[] = ['url' => $crumb['url'], 'text' => $crumb['name']];
        }

        return $links;
    }

    public function url(mixed $url): mixed
    {
        return $this->view()->url ?? $url;
    }
}
