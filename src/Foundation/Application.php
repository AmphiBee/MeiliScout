<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Foundation;

use Pollora\MeiliScout\Documents\DocumentsServiceProvider;
use Pollora\MeiliScout\Embedders\EmbeddersServiceProvider;
use Pollora\MeiliScout\Fields\FieldsServiceProvider;
use Pollora\MeiliScout\Geo\GeoServiceProvider;
use Pollora\MeiliScout\Listings\ListingsServiceProvider;
use Pollora\MeiliScout\Providers\Admin\AdminServiceProvider;
use Pollora\MeiliScout\Providers\Admin\IndexationServiceProvider;
use Pollora\MeiliScout\Providers\Admin\MigrationServiceProvider;
use Pollora\MeiliScout\Providers\CommandServiceProvider;
use Pollora\MeiliScout\Providers\MeiliScoutServiceProvider;
use Pollora\MeiliScout\Providers\QueryServiceProvider;
use Pollora\MeiliScout\Providers\SingleIndexingServiceProvider;
use Pollora\MeiliScout\Suggest\SuggestServiceProvider;

/**
 * Main application class responsible for bootstrapping the MeiliScout plugin.
 */
class Application
{
    /**
     * List of service providers to be registered.
     *
     * @var array<class-string<ServiceProvider>>
     */
    protected array $providers = [
        MeiliScoutServiceProvider::class,
        AdminServiceProvider::class,
        IndexationServiceProvider::class,
        MigrationServiceProvider::class,
        CommandServiceProvider::class,
        QueryServiceProvider::class,
        SingleIndexingServiceProvider::class,
        ListingsServiceProvider::class,
        SuggestServiceProvider::class,
        FieldsServiceProvider::class,
        EmbeddersServiceProvider::class,
        DocumentsServiceProvider::class,
        // After QueryServiceProvider: answers the geo queries Meilisearch left
        GeoServiceProvider::class,
    ];

    /**
     * The dependency injection container instance.
     */
    protected Container $container;

    /**
     * Creates a new Application instance with its container.
     */
    public function __construct()
    {
        $this->container = new Container;
    }

    /**
     * Boots the application by registering all service providers.
     */
    public function boot(): void
    {
        foreach ($this->providers as $provider) {
            (new $provider($this->container))->register();
        }
    }

    /**
     * Returns the application's dependency injection container.
     */
    public function getContainer(): Container
    {
        return $this->container;
    }
}
