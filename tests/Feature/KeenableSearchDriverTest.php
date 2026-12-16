<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Jkudish\LaravelAiLibrarium\Exceptions\DriverException;

// Shapes follow https://docs.keenable.ai/api-reference/search and
// https://docs.keenable.ai/errors (retrieved 2026-12-16).
beforeEach(fn () => Http::preventStrayRequests());

it('sends one GET with cards off and the key only as a header', function (): void {
    Http::fake(['https://api.keenable.ai/v1/search*' => Http::response(['query' => 'q', 'mode' => 'pro', 'results' => []])]);

    expect(variantRun('keenable-search', 'café + 100%')->content)->toBe('No results found.');

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request): bool {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $request->method() === 'GET'
            && str_starts_with($request->url(), 'https://api.keenable.ai/v1/search?')
            && $query === ['query' => 'café + 100%', 'max_results' => '10', 'snippet_max_length' => '500', 'disable_cards' => 'true']
            && $request->hasHeader('X-API-Key', 'testing-keenable-key')
            && ! str_contains($request->url(), 'testing-keenable-key');
    });
});

it('cites snippet, keeps provider order, deduplicates and reports cost from credits', function (): void {
    Http::fake(['*' => Http::response(['query' => 'q', 'mode' => 'pro', 'usage' => ['credits' => 3], 'results' => [
        ['title' => 'One', 'url' => 'https://one.example/', 'description' => '', 'snippet' => 'First page.', 'published_at' => '2026-10-30T00:00:00Z'],
        ['title' => 'One again', 'url' => 'https://one.example/', 'description' => '', 'snippet' => 'Dup.'],
        ['title' => 'Unsafe', 'url' => 'javascript:alert(1)'],
        ['title' => 'Two', 'url' => 'https://two.example/', 'description' => ''],
    ]])]);

    $result = variantRun('keenable-search', 'q');

    expect($result->provider)->toBe('keenable')
        ->and($result->citations->pluck('source.url')->all())->toBe(['https://one.example/', 'https://two.example/'])
        ->and($result->citations->first()->excerpt)->toBe('First page.')
        ->and($result->citations->first()->source->publishedAt?->toIso8601ZuluString())->toBe('2026-10-30T00:00:00Z')
        ->and($result->citations->last()->excerpt)->toBeNull()
        ->and($result->content)->toContain('### 2. [Two]')->not->toContain('Dup')
        ->and($result->usage?->actualCost)->toBe('0.012')
        ->and($result->providerMeta?->mode)->toBe('pro');
});

it('converts reported credits exactly and ignores invalid ones', function (mixed $credits, ?string $cost): void {
    Http::fake(['*' => Http::response(['results' => [], 'usage' => ['credits' => $credits]])]);

    expect(variantRun('keenable-search', 'q')->usage?->actualCost)->toBe($cost);
})->with([[0.25, '0.001'], [1, '0.004'], [0, '0'], [null, null], ['1', null], [-1, null]]);

it('maps provider failures to stable error codes', function (int $status, string $code, bool $fallbackAllowed): void {
    Http::fake(['*' => Http::response(['error' => 'x', 'code' => 'c', 'retryable' => false], $status)]);

    try {
        variantRun('keenable-search', 'q');
        $this->fail('Expected a DriverException.');
    } catch (DriverException $exception) {
        expect($exception->errorCode)->toBe($code)->and($exception->fallbackAllowed)->toBe($fallbackAllowed);
    }
    Http::assertSentCount(1);
})->with([
    'bad key' => [401, 'keenable.authentication', false],
    'out of credits' => [402, 'keenable.insufficient_credits', false],
    'rate limited' => [429, 'keenable.rate_limited', true],
    'bad parameter' => [400, 'keenable.invalid_request', false],
    'outage' => [503, 'keenable.unavailable', true],
]);

it('rejects a malformed body', function (): void {
    Http::fake(['*' => Http::response(['results' => 'nope'])]);

    expect(fn () => variantRun('keenable-search', 'q'))->toThrow(DriverException::class, 'Keenable returned a malformed response.');
});

it('quotes one request against the keenable:search identity', function (): void {
    $bound = variantBound('keenable-search', 'q');

    expect($bound->pricingIdentity?->key())->toBe('keenable:search')
        ->and($bound->quantities?->toArray())->toBe(['requests' => '1']);
});

it('reports a timeout at the research deadline as deadline_exceeded', function (): void {
    Http::fake(function (): never {
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addHours(3));

        throw new ConnectionException('timed out');
    });

    try {
        variantRun('keenable-search', 'q', 60);
        $this->fail('Expected a DriverException.');
    } catch (DriverException $exception) {
        expect($exception->errorCode)->toBe('keenable.deadline_exceeded');
    } finally {
        CarbonImmutable::setTestNow();
    }
});
