<?php

declare(strict_types=1);

// One request, one credit. The Profile reads services.keenable.key when the catalog loads.
beforeEach(function (): void {
    $key = getenv('KEENABLE_API_KEY');
    if (! is_string($key) || trim($key) === '') {
        $this->markTestSkipped('Set KEENABLE_API_KEY to run the live Keenable canary.');
    }

    config()->set('services.keenable.key', $key);
});

it('runs one live Keenable search', function (): void {
    $result = variantRun('keenable-search', 'Laravel documentation');

    expect($result->provider)->toBe('keenable')
        ->and($result->citations)->not->toBeEmpty()
        ->and($result->citations->pluck('source.url')->filter(fn (string $url): bool => str_contains($url, 'cards.keenable.ai'))->all())->toBe([]);
});
