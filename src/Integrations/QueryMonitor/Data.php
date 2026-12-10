<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Integrations\QueryMonitor;

/**
 * The data of the MeiliScout panel. Loaded only when Query Monitor runs.
 */
final class Data extends \QM_Data
{
    /**
     * @var list<array<string, mixed>>
     */
    public $queries = [];
}
