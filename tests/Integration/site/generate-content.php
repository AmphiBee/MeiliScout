<?php

/**
 * Génère le contenu de démonstration (articles, pages, réalisations, termes, métas).
 *
 * Usage : wp eval-file tests/Integration/site/generate-content.php (voir seed.sh)
 *
 * L'indexation temps réel de MeiliScout est coupée pendant la génération
 * (filtre meiliscout/skip_indexing) : lancer ensuite `wp meiliscout index`.
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

add_filter('meiliscout/skip_indexing', '__return_true');
wp_defer_term_counting(true);
mt_srand(20261007);

function demo_pick(array $pool)
{
    return $pool[mt_rand(0, count($pool) - 1)];
}
function demo_picks(array $pool, int $min, int $max): array
{
    $keys = (array) array_rand($pool, min(count($pool), mt_rand($min, $max)));

    return array_values(array_intersect_key($pool, array_flip($keys)));
}
function demo_date(int $daysBack = 730): string
{
    return gmdate('Y-m-d H:i:s', time() - mt_rand(0, $daysBack * 86400));
}

/* ------------------------------------------------------------------ Pools */

$subjects = ['WooCommerce', 'Shopify', 'WordPress', 'Gutenberg', 'Meilisearch', 'le RGAA', 'les Core Web Vitals',
    'Full Site Editing', 'PrestaShop', 'Sylius', 'Laravel', 'Matomo', 'le RGPD', 'les blocs Gutenberg', 'Elementor',
    'un headless WordPress', 'la recherche instantanée', 'les PWA', 'Tailwind CSS', 'l\'hébergement managé',
    'les tunnels de commande', 'les fiches produits', 'le référencement local', 'la Search Console', 'les avis clients'];
$titlePatterns = [
    'Comment %s transforme la boutique en ligne',
    'Pourquoi miser sur %s en %d',
    '%s : le guide complet pour les PME',
    '5 erreurs à éviter avec %s',
    'Refonte : ce que %s change vraiment',
    'Retour d\'expérience : %s chez un client',
    '%s et accessibilité : bonnes pratiques',
    'Améliorer la performance avec %s',
    'Migrer vers %s sans perdre son SEO',
    'Ce qu\'il faut savoir sur %s avant de se lancer',
    '%s : notre méthode pas à pas',
    'Sécuriser son site grâce à %s',
];
$sentences = [
    'Une refonte réussie commence toujours par un audit précis de l\'existant.',
    'La boutique en ligne doit rester rapide, même avec plusieurs milliers de produits.',
    'Les Core Web Vitals sont devenus un critère de classement que l\'on ne peut plus ignorer.',
    'Le RGAA impose des exigences concrètes en matière de contrastes, de navigation au clavier et de textes alternatifs.',
    'Avec Meilisearch, la recherche devient instantanée et tolérante aux fautes de frappe.',
    'L\'éditeur Gutenberg permet aux équipes marketing de composer leurs pages en toute autonomie.',
    'WooCommerce reste la solution la plus souple pour vendre des produits physiques comme des abonnements.',
    'Shopify séduit par sa simplicité, mais montre vite ses limites sur les catalogues complexes.',
    'Nous avons accompagné une maison de thé lyonnaise dans la création de sa boutique en ligne.',
    'Une torréfaction artisanale a doublé ses ventes en ligne après la refonte de son tunnel de commande.',
    'La mise en cache côté serveur et l\'optimisation des images font gagner de précieuses millisecondes.',
    'Le référencement naturel se construit sur la durée, avec un contenu utile et une structure claire.',
    'Les mises à jour régulières de WordPress et des extensions limitent fortement les risques de piratage.',
    'Un design sobre et cohérent renforce la confiance des visiteurs dès la première seconde.',
    'La recherche à facettes aide les clients à trouver le bon produit en quelques clics.',
    'L\'authentification à deux facteurs devrait être activée sur tous les comptes administrateurs.',
    'Un site éco-conçu consomme moins de ressources et se charge plus vite sur mobile.',
    'Les données structurées permettent d\'obtenir des extraits enrichis dans les résultats de Google.',
    'Nous privilégions des thèmes sur mesure plutôt que des constructeurs de pages trop lourds.',
    'La formation des équipes fait partie intégrante de chaque projet que nous livrons.',
    'Un hébergement adapté évite les mauvaises surprises lors des pics de trafic des soldes.',
    'Les tests utilisateurs révèlent souvent des freins invisibles dans le parcours d\'achat.',
    'Le lazy loading des images et le préchargement des polices améliorent sensiblement le LCP.',
    'Une politique de sauvegarde quotidienne et externalisée reste la meilleure assurance.',
    'Le passage au headless n\'a de sens que si l\'équipe dispose des compétences front-end nécessaires.',
    'Chaque fiche produit mérite une description unique, des visuels soignés et des avis clients.',
    'L\'accessibilité numérique profite à tous les utilisateurs, pas seulement aux personnes en situation de handicap.',
    'Notre agence lilloise travaille avec des artisans, des associations et des marques nationales.',
    'Le pare-feu applicatif bloque la majorité des attaques par force brute avant qu\'elles n\'atteignent WordPress.',
    'Un moteur de recherche interne performant augmente nettement le taux de conversion.',
];
$headings = ['Le contexte', 'Les enjeux', 'Notre approche', 'Les résultats', 'Ce qu\'il faut retenir',
    'Les points de vigilance', 'Pour aller plus loin', 'Les chiffres clés', 'Méthodologie', 'En pratique'];

function demo_body(array $sentences, array $headings, int $sections = 3): string
{
    $html = '';
    $html .= "<!-- wp:paragraph -->\n<p>".implode(' ', demo_picks($sentences, 2, 3))."</p>\n<!-- /wp:paragraph -->\n\n";
    foreach (demo_picks($headings, $sections, $sections) as $heading) {
        $html .= "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">".esc_html($heading)."</h2>\n<!-- /wp:heading -->\n\n";
        for ($i = 0, $n = mt_rand(1, 2); $i < $n; $i++) {
            $html .= "<!-- wp:paragraph -->\n<p>".implode(' ', demo_picks($sentences, 2, 4))."</p>\n<!-- /wp:paragraph -->\n\n";
        }
    }

    return trim($html);
}

function demo_private_metas(int $postId, bool $isPage = false): void
{
    update_post_meta($postId, '_edit_last', '1');
    update_post_meta($postId, '_edit_lock', (time() - mt_rand(3600, 86400 * 60)).':1');
    if ($isPage) {
        update_post_meta($postId, '_wp_page_template', 'default');
    }
    if (mt_rand(1, 10) === 1) {
        add_post_meta($postId, '_wp_old_slug', 'ancien-slug-'.$postId);
    }
}

/* ------------------------------------------------------------------ Terms */

$categoryNames = ['Actualités', 'E-commerce', 'WordPress', 'Accessibilité', 'Performance', 'SEO', 'Design', 'Sécurité'];
$categories = [];
foreach ($categoryNames as $name) {
    $term = term_exists($name, 'category') ?: wp_insert_term($name, 'category', [
        'description' => 'Tous nos articles sur le thème « '.$name.' ».',
    ]);
    $categories[] = (int) $term['term_id'];
}

$tagNames = ['WooCommerce', 'Shopify', 'Gutenberg', 'RGAA', 'Core Web Vitals', 'Meilisearch', 'Refonte', 'Boutique en ligne',
    'Maison de thé', 'PrestaShop', 'Laravel', 'RGPD', 'Hébergement', 'Mobile', 'UX', 'Éco-conception', 'Recherche',
    'Headless', 'Formation', 'Matomo', 'Google', 'Sauvegarde', 'Pare-feu', 'Mises à jour', 'Lille'];
$tags = [];
foreach ($tagNames as $name) {
    $term = term_exists($name, 'post_tag') ?: wp_insert_term($name, 'post_tag');
    $tags[] = (int) $term['term_id'];
}

$projectTypes = [];
$parents = ['Site e-commerce' => ['Boutique WooCommerce', 'Boutique Shopify'], 'Site vitrine' => [], 'Application web' => [], 'Refonte' => []];
foreach ($parents as $parent => $children) {
    $p = term_exists($parent, 'project_type') ?: wp_insert_term($parent, 'project_type');
    $projectTypes[$parent] = (int) $p['term_id'];
    foreach ($children as $child) {
        $c = term_exists($child, 'project_type') ?: wp_insert_term($child, 'project_type', ['parent' => (int) $p['term_id']]);
        $projectTypes[$child] = (int) $c['term_id'];
    }
}

/* ------------------------------------------------------------------ Posts */

$counts = ['post' => 0, 'draft' => 0, 'password' => 0, 'page' => 0, 'realisation' => 0, 'event' => 0];
$cities = ['Lille', 'Paris', 'Lyon', 'Nantes', 'Bordeaux', 'Roubaix', 'Arras', 'Bruxelles', 'en ligne (webinaire)'];

$make_post = function (string $status, string $password = '') use ($titlePatterns, $subjects, $sentences, $headings, $categories, $tags) {
    $title = sprintf(demo_pick($titlePatterns), demo_pick($subjects), mt_rand(2025, 2027));
    $title = mb_strtoupper(mb_substr($title, 0, 1)).mb_substr($title, 1);

    $date = demo_date();
    $id = wp_insert_post([
        'post_type' => 'post',
        'post_status' => $status,
        'post_title' => $title,
        'post_content' => demo_body($sentences, $headings, mt_rand(2, 4)),
        'post_excerpt' => mt_rand(0, 1) ? demo_pick($sentences) : '',
        'post_date' => $date,
        'post_password' => $password,
        'post_author' => 1,
        'post_category' => demo_picks($categories, 1, 2),
        'tags_input' => demo_picks($tags, 1, 4),
    ], true);
    if (is_wp_error($id)) {
        WP_CLI::warning($id->get_error_message());

        return 0;
    }
    demo_private_metas($id);

    return $id;
};

$publishedIds = [];
for ($i = 0; $i < 180; $i++) {
    if ($id = $make_post('publish')) {
        $publishedIds[] = $id;
        $counts['post']++;
    }
}
for ($i = 0; $i < 12; $i++) {
    if ($make_post('draft')) {
        $counts['draft']++;
    }
}
for ($i = 0; $i < 2; $i++) {
    if ($make_post('publish', 'demo')) {
        $counts['password']++;
    }
}

// Événements : ~20 articles avec une date et un lieu.
$eventTitles = ['Meetup WordPress', 'Atelier accessibilité RGAA', 'Webinaire Meilisearch', 'Conférence e-commerce',
    'Petit-déjeuner SEO', 'WordCamp', 'Formation Gutenberg', 'Table ronde sécurité'];
foreach (demo_picks($publishedIds, 20, 20) as $id) {
    update_post_meta($id, 'event_date', gmdate('Y-m-d', time() + mt_rand(-180, 240) * 86400));
    update_post_meta($id, 'event_location', demo_pick($cities));
    wp_update_post(['ID' => $id, 'post_title' => demo_pick($eventTitles).' – '.get_the_title($id)]);
    $counts['event']++;
}

/* ------------------------------------------------------------------ Pages */

$pageTree = [
    'Accueil' => [], 'L\'agence' => ['Notre équipe', 'Nos valeurs', 'Recrutement', 'Nos partenaires'],
    'Services' => ['Création de site vitrine', 'Boutique WooCommerce', 'Boutique Shopify', 'Audit d\'accessibilité RGAA',
        'Optimisation des Core Web Vitals', 'Référencement naturel', 'Maintenance WordPress', 'Hébergement managé',
        'Recherche Meilisearch', 'Design UI/UX', 'Formation Gutenberg', 'Sécurité et sauvegardes'],
    'Expertises' => ['WordPress sur mesure', 'E-commerce', 'Accessibilité numérique', 'Éco-conception', 'Applications Laravel'],
    'Secteurs' => ['Artisans et commerçants', 'Associations', 'Collectivités', 'Industrie', 'Santé', 'Tourisme', 'Culture'],
    'Contact' => [], 'Demander un devis' => [], 'Blog' => [], 'FAQ' => [], 'Mentions légales' => [],
    'Politique de confidentialité' => [], 'Déclaration d\'accessibilité' => [], 'Plan du site' => [],
];
$order = 0;
foreach ($pageTree as $parentTitle => $children) {
    $parentId = wp_insert_post([
        'post_type' => 'page', 'post_status' => 'publish', 'post_title' => $parentTitle,
        'post_content' => demo_body($sentences, $headings, mt_rand(1, 3)), 'post_author' => 1,
        'menu_order' => $order++, 'post_date' => demo_date(),
    ]);
    demo_private_metas($parentId, true);
    $counts['page']++;
    foreach ($children as $i => $childTitle) {
        $childId = wp_insert_post([
            'post_type' => 'page', 'post_status' => 'publish', 'post_title' => $childTitle,
            'post_parent' => $parentId, 'menu_order' => $i, 'post_author' => 1,
            'post_content' => demo_body($sentences, $headings, mt_rand(2, 3)), 'post_date' => demo_date(),
        ]);
        demo_private_metas($childId, true);
        $counts['page']++;
    }
}
if ($home = get_page_by_path('accueil')) {
    update_option('show_on_front', 'page');
    update_option('page_on_front', $home->ID);
    if ($blog = get_page_by_path('blog')) {
        update_option('page_for_posts', $blog->ID);
    }
}

/* ------------------------------------------------------------ Réalisations */

$clientsPrefix = ['Maison de thé', 'Torréfaction', 'Boulangerie', 'Cave à vins', 'Atelier', 'Librairie', 'Brasserie',
    'Fromagerie', 'Cabinet', 'Fondation', 'Mutuelle', 'Office de tourisme', 'Pépinière', 'Studio', 'Chocolaterie'];
$clientsName = ['du Vieux-Lille', 'Les Jardins de Thé', 'Saint-Sauveur', 'Le Comptoir', 'des Flandres', 'Opale',
    'Belle Époque', 'L\'Hirondelle', 'Grand Place', 'du Beffroi', 'Lumière', 'Terre & Ciel', 'Moulin Rouge-Gorge'];
$sectors = ['Alimentation', 'Commerce de détail', 'Tourisme', 'Santé', 'Culture', 'Industrie', 'Associatif',
    'Services financiers', 'Éducation', 'Artisanat'];
$realisationPatterns = ['Refonte du site de %s', 'Boutique en ligne pour %s', 'Création du site vitrine de %s',
    'Nouvelle boutique WooCommerce pour %s', 'Migration Shopify vers WooCommerce pour %s', 'Recherche instantanée Meilisearch pour %s',
    'Mise en conformité RGAA du site de %s', 'Application de réservation pour %s'];
$typeByPattern = ['Refonte', 'Boutique Shopify', 'Site vitrine', 'Boutique WooCommerce', 'Boutique WooCommerce',
    'Site e-commerce', 'Refonte', 'Application web'];

for ($i = 0; $i < 70; $i++) {
    $patternIndex = mt_rand(0, count($realisationPatterns) - 1);
    $client = demo_pick($clientsPrefix).' '.demo_pick($clientsName);
    $id = wp_insert_post([
        'post_type' => 'realisation', 'post_status' => 'publish', 'post_author' => 1,
        'post_title' => sprintf($realisationPatterns[$patternIndex], $client),
        'post_content' => demo_body($sentences, $headings, 3),
        'post_excerpt' => 'Projet réalisé pour '.$client.'. '.demo_pick($sentences),
        'post_date' => demo_date(),
    ]);
    if (! $id || is_wp_error($id)) {
        continue;
    }
    $types = [$projectTypes[$typeByPattern[$patternIndex]]];
    if (mt_rand(1, 4) === 1) {
        $types[] = $projectTypes['Refonte'];
    }
    wp_set_object_terms($id, array_unique($types), 'project_type');
    update_post_meta($id, '_price', mt_rand(15, 600) * 100);
    update_post_meta($id, 'client_sector', demo_pick($sectors));
    update_post_meta($id, 'delivery_date', gmdate('Y-m-d', strtotime(get_post_field('post_date', $id)) + mt_rand(30, 180) * 86400));
    demo_private_metas($id);
    $counts['realisation']++;
}

wp_defer_term_counting(false);

WP_CLI::success(sprintf(
    'Contenu généré : %d articles publiés (dont %d événements), %d brouillons, %d protégés par mot de passe, %d pages, %d réalisations.',
    $counts['post'], $counts['event'], $counts['draft'], $counts['password'], $counts['page'], $counts['realisation']
));
