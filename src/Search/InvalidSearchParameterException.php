<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Search;

/**
 * A search parameter Meilisearch would refuse, found before the search is sent.
 */
final class InvalidSearchParameterException extends \InvalidArgumentException {}
