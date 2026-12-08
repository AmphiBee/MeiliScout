<?php

/**
 * Plugin Name: MeiliScout fields demo
 * Description: Declares ACF and Meta Box fields on the réalisations, with the keys the demo content already has, to show named fields.
 */

declare(strict_types=1);

// ACF: a group on the réalisations (keys are the existing meta keys)
add_action('acf/init', function (): void {
    if (! function_exists('acf_add_local_field_group')) {
        return;
    }

    acf_add_local_field_group([
        'key' => 'group_realisation',
        'title' => 'Réalisation',
        'fields' => [
            ['key' => 'field_client_sector', 'label' => 'Secteur du client', 'name' => 'client_sector', 'type' => 'select', 'choices' => ['Santé' => 'Santé', 'Culture' => 'Culture']],
            ['key' => 'field_delivery_date', 'label' => 'Date de livraison', 'name' => 'delivery_date', 'type' => 'date_picker'],
            ['key' => 'field_featured', 'label' => 'Projet phare', 'name' => 'featured', 'type' => 'true_false'],
            ['key' => 'field_materials', 'label' => 'Matériaux', 'name' => 'materials', 'type' => 'checkbox', 'choices' => ['bois' => 'Bois', 'acier' => 'Acier']],
            ['key' => 'field_contact', 'label' => 'Contact', 'name' => 'contact', 'type' => 'group', 'sub_fields' => [
                ['key' => 'field_contact_email', 'label' => 'E-mail', 'name' => 'email', 'type' => 'email'],
                ['key' => 'field_contact_phone', 'label' => 'Téléphone', 'name' => 'phone', 'type' => 'text'],
            ]],
            ['key' => 'field_steps', 'label' => 'Étapes', 'name' => 'steps', 'type' => 'repeater', 'sub_fields' => [
                ['key' => 'field_step_title', 'label' => 'Titre', 'name' => 'title', 'type' => 'text'],
            ]],
            ['key' => 'field_tab', 'label' => 'Onglet', 'name' => 'tab', 'type' => 'tab'],
        ],
        'location' => [[['param' => 'post_type', 'operator' => '==', 'value' => 'realisation']]],
    ]);

    // A group on a page of options: not offered for posts
    acf_add_local_field_group([
        'key' => 'group_options',
        'title' => 'Réglages du site',
        'fields' => [['key' => 'field_slogan', 'label' => 'Slogan', 'name' => 'slogan', 'type' => 'text']],
        'location' => [[['param' => 'options_page', 'operator' => '==', 'value' => 'reglages']]],
    ]);
});

// Meta Box: one on the réalisations
add_filter('rwmb_meta_boxes', function (array $boxes): array {
    $boxes[] = [
        'title' => 'Événement',
        'post_types' => ['realisation'],
        'fields' => [
            ['id' => 'event_date', 'name' => 'Date de l’événement', 'type' => 'date'],
            ['id' => 'event_location', 'name' => 'Lieu de l’événement', 'type' => 'text'],
            ['id' => 'event_title', 'name' => 'Intertitre', 'type' => 'heading'],
        ],
    ];

    return $boxes;
});
