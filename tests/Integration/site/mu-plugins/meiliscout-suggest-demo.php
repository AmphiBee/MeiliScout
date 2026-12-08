<?php
/**
 * Plugin Name: MeiliScout suggest demo
 * Description: The site's search field with suggestions: [meiliscout_suggest id="site"].
 */

declare(strict_types=1);

add_action('init', function (): void {
    if (! function_exists('meiliscout_register_suggest')) {
        return;
    }

    meiliscout_register_suggest('site', [
        'public_metas' => ['_price', 'client_sector'],
        'sources' => [
            // Templates of the browser, drawn by the script printed below
            'realisations' => ['post_types' => ['realisation'], 'limit' => 4, 'label' => 'Réalisations', 'template' => 'js:vega-realisation', 'fields' => ['post_date']],
            'posts' => ['post_types' => ['post', 'page'], 'limit' => 3, 'label' => 'Articles et pages', 'template' => 'js:vega-article', 'fields' => ['post_date']],
            'topics' => ['type' => 'terms', 'taxonomies' => ['category', 'project_type'], 'limit' => 3, 'label' => 'Thèmes'],
        ],
    ]);

    add_shortcode('meiliscout_suggest', fn ($atts) => meiliscout_get_suggest($atts['id'] ?? 'site'));
});

add_action('wp_footer', function (): void {
    ?>
    <script>
        (window.MeiliScout = window.MeiliScout || {}).suggestTemplates = Object.assign(window.MeiliScout.suggestTemplates || {}, {
            'vega-realisation': (hit, { html }) => {
                const price = Number(hit.metas && hit.metas._price);
                return html`<a class="vega-hit" href="${hit.url}">
                    ${hit.image ? html`<img class="vega-hit__thumb" src="${hit.image}" alt="" loading="lazy" width="56" height="40">` : ''}
                    <span class="vega-hit__body">
                        <span class="vega-hit__name">${hit.titleParts.map((p) => p.match ? html`<strong>${p.text}</strong>` : p.text)}</span>
                        <small>${(hit.metas && hit.metas.client_sector) || ''}</small>
                    </span>
                    ${price ? html`<span class="vega-hit__price">${new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 0 }).format(price)} €</span>` : ''}</a>`;
            },
            'vega-article': (hit, { html }) => html`<a class="vega-hit" href="${hit.url}">
                ${hit.image ? html`<img class="vega-hit__thumb" src="${hit.image}" alt="" loading="lazy" width="56" height="40">` : ''}
                <span class="vega-hit__body">
                    <span class="vega-hit__name">${hit.titleParts.map((p) => p.match ? html`<strong>${p.text}</strong>` : p.text)}</span>
                    <small>${hit.meta}${hit.date ? ' · ' + new Intl.DateTimeFormat('fr-FR', { dateStyle: 'long' }).format(new Date(hit.date)) : ''}</small>
                </span></a>`,
        });
    </script>
    <?php
});
