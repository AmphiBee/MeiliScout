<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Embedders;

use Pollora\MeiliScout\Embedders\Embedders;
use Pollora\MeiliScout\Embedders\EmbeddersServiceProvider;

it('gives themes the function declaring an embedder, for posts by default', function () {
    (new EmbeddersServiceProvider)->register();

    meiliscout_register_embedder('mistral', ['source' => 'rest']);
    meiliscout_register_embedder('manual', ['source' => 'userProvided'], ['chunks']);

    expect(array_keys(Embedders::forIndex('posts')))->toBe(['mistral'])
        ->and(array_keys(Embedders::forIndex('chunks')))->toBe(['manual']);
});
