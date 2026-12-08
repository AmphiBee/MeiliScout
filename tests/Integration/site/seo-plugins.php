<?php

/**
 * The SEO plugins as a site has them once set up: their titles, sitemap and
 * structured data on. The tests then activate them one at a time, through the
 * `active_plugins` option only, so their rewrite rules must already be there:
 * flush once with all of them active, then put the list back.
 */

declare(strict_types=1);

update_option('rank_math_modules', ['sitemap', 'rich-snippet']);
update_option('rank_math_wizard_completed', '1');
update_option('rank_math_registration_skip', '1');

update_option('seopress_toggle', array_fill_keys(['toggle-titles', 'toggle-xml-sitemap', 'toggle-rich-snippets', 'toggle-advanced', 'toggle-robots'], '1'));
update_option('seopress_xml_sitemap_option_name', [
    'seopress_xml_sitemap_general_enable' => '1',
    'seopress_xml_sitemap_post_types_list' => ['post' => ['include' => '1'], 'page' => ['include' => '1']],
    'seopress_xml_sitemap_taxonomies_list' => ['category' => ['include' => '1']],
]);
update_option('seopress_titles_option_name', array_merge((array) get_option('seopress_titles_option_name', []), ['seopress_titles_paged_rel' => '1']));
