<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Foundation;

/**
 * Base service provider class that all service providers must extend.
 */
abstract class ServiceProvider
{
    /**
     * Creates a new ServiceProvider instance.
     *
     * @param  Container|null  $container  The dependency injection container
     */
    public function __construct(protected ?Container $container = null) {}

    /**
     * Registers the service provider's bindings in the container.
     *
     * @return void
     */
    abstract public function register();
}
