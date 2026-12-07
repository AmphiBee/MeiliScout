<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Services;

/**
 * Meilisearch is not configured, or cannot be reached.
 */
final class MeilisearchUnavailableException extends \RuntimeException {}
