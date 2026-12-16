<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Jkudish\LaravelAiLibrarium\Drivers\SpecStream\SpecStreamSearchDriver;
use Jkudish\LaravelAiLibrarium\Exceptions\DriverException;
use Jkudish\LaravelAiLibrarium\Execution\DriverRequest;
use Jkudish\LaravelAiLibrarium\Facades\Librarium;
use Jkudish\LaravelAiLibrarium\SourceCatalog;

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-12-16T01:47:39Z');
    config(['librarium.runs.store' => 'memory']);
    Http::preventStrayRequests();
});

afterEach(fn () => CarbonImmutable::setTestNow());

const SPECSTREAM_HTX = 'https://www.htx.com/en-in/news/sam-altman-in-conversation-with-stripe-ceo-the-era-where-ide-08i9Vp1G/';
const SPECSTREAM_CNBC = 'https://www.cnbc.com/2025/02/04/stripe-closes-1point1-billion-bridge-deal-prepares-for-stablecoin-push-.html';
const SPECSTREAM_WIKIPEDIA = 'https://en.wikipedia.org/wiki/Patrick_Collison';
const SPECSTREAM_CLAY = 'https://www.clay.com/dossier/stripe-ceo';
const SPECSTREAM_FORTUNE = 'https://fortune.com/2026/08/04/stripe-ceo-patrick-collison-double-ivy-league-dropout-now-billonaire-tells-gen-z-no-need-to-rush-school/';

it('cites the answer sources, keeps every returned page as search_results and reports the exact price', function (): void {
    Http::fake(['https://api.specstream.ai/v1/web-search' => Http::response(specStreamFixture('search-default'))]);

    $run = Librarium::research('Who is the CEO of Stripe?')->only(['specstream'])->run();
    $result = $run->result('specstream');

    expect($run->status())->toBe('done')
        ->and($result['provenance']['variant'])->toBe('specstream-search')
        ->and($result['answer'])->toStartWith("## Answer\n\nStripe CEO Patrick Collison")
        ->and(array_column($result['citations'], 'url'))->toBe([SPECSTREAM_HTX, SPECSTREAM_CNBC, SPECSTREAM_WIKIPEDIA])
        ->and($result['citations'][2]['title'])->toBe('Patrick Collison - Wikipedia')
        ->and(array_column($result['search_results'], 'url'))->toBe([SPECSTREAM_WIKIPEDIA, SPECSTREAM_CLAY, SPECSTREAM_HTX, SPECSTREAM_FORTUNE, SPECSTREAM_CNBC])
        ->and($result['search_results'][3]['published_at'])->toBe('2026-08-04T00:00:00Z')
        ->and($result['cost']['reported'])->toBe('0.005')
        ->and($run->toArray()['cost']['reported'])->toBe('0.005');
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.specstream.ai/v1/web-search'
        && $request->hasHeader('Authorization', 'Bearer testing-specstream-key')
        && $request->data() === ['q' => 'Who is the CEO of Stripe?', 'speed' => 'default']);
});

it('falls back to the pages SpecStream marks cited when the answer lists no sources', function (): void {
    $fixture = specStreamFixture('search-default');
    $fixture['data']['answer']['sources'] = [];
    Http::fake(['https://api.specstream.ai/v1/web-search' => Http::response($fixture)]);

    $result = Librarium::research('Who is the CEO of Stripe?')->only(['specstream'])->run()->result('specstream');

    expect(array_column($result['citations'], 'url'))->toBe([SPECSTREAM_WIKIPEDIA, SPECSTREAM_HTX, SPECSTREAM_FORTUNE])
        ->and($result['search_results'])->toHaveCount(5);
});

it('keeps a search without an answer search-only', function (array $options, string $fixture, string $cost): void {
    $body = specStreamFixture($fixture);
    $body['data']['answer'] = null;
    Http::fake(['https://api.specstream.ai/v1/web-search' => Http::response($body)]);

    $run = Librarium::research('Who is the CEO of Stripe?')->only(['specstream'])->options(['specstream' => $options])->run();
    $result = $run->result('specstream');
    $sources = array_column(specStreamFixture($fixture)['data']['sources'], 'url');

    expect($run->status())->toBe('done')
        ->and($result['answer'])->toBeNull()
        ->and(array_column($result['citations'], 'url'))->toBe($sources)
        ->and($result)->not->toHaveKey('search_results')
        ->and($result['cost']['reported'])->toBe($cost);
    Http::assertSent(fn (Request $request): bool => $request->data() === ['q' => 'Who is the CEO of Stripe?', 'speed' => $options['speed'] ?? 'default']);
})->with([
    'speed fast' => [['speed' => 'fast'], 'search-fast', '0.001'],
    'default without an answer' => [[], 'search-default', '0.005'],
]);

it('selects the pricing identity from speed and quotes it before any request', function (array $options, string $identity, string $estimate): void {
    config(['ai-pricing.prices.specstream:search' => ['requests' => ['amount' => '5', 'per' => '1000', 'currency' => 'USD'], 'additional_result_blocks' => ['amount' => '0.006', 'currency' => 'USD']],
        'ai-pricing.prices.specstream:search-fast' => ['requests' => ['amount' => '1', 'per' => '1000', 'currency' => 'USD'], 'additional_result_blocks' => ['amount' => '0.0012', 'currency' => 'USD']]]);
    Http::fake();

    $profile = app(SourceCatalog::class)->profile('specstream', 'quick', $options);
    $plan = Librarium::research('q')->only(['specstream'])->options(['specstream' => $options])->dryRun();

    expect($profile->pricingIdentity?->key())->toBe($identity)
        ->and($profile->pricingUsage?->toArray())->toBe(['requests' => '1', 'additional_result_blocks' => '0'])
        ->and($profile->options)->toBe(['speed' => $options['speed'] ?? 'default'])
        ->and($plan->result('specstream')['cost']['estimated'])->toBe($estimate);
    Http::assertNothingSent();
})->with([
    'default' => [[], 'specstream:search', '0.005'],
    'fast' => [['speed' => 'fast'], 'specstream:search-fast', '0.001'],
]);

it('rejects unknown speeds and report options on the quick variant before any request', function (array $options): void {
    Http::fake();

    expect(fn () => Librarium::research('q')->only(['specstream'])->options(['specstream' => $options])->dryRun())->toThrow(ValidationException::class);
    Http::assertNothingSent();
})->with([[['speed' => 'turbo']], [['num' => 20]]]);

it('maps SpecStream HTTP failures to safe driver errors', function (int $status, string $code, bool $fallbackAllowed): void {
    Http::fake(['https://api.specstream.ai/v1/web-search' => Http::response(['error' => ['code' => 'provider-detail', 'message' => 'testing-specstream-key']], $status, ['Retry-After' => '3'])]);

    try {
        app(SpecStreamSearchDriver::class)->run(specStreamSearchRequest());
        $this->fail('Expected a driver failure.');
    } catch (DriverException $exception) {
        expect($exception->errorCode)->toBe($code)
            ->and($exception->fallbackAllowed)->toBe($fallbackAllowed)
            ->and($exception->getMessage())->not->toContain('testing-specstream-key');
    }
})->with([
    [401, 'specstream.authentication', false],
    [402, 'specstream.insufficient_credit', false],
    [403, 'specstream.authorization', false],
    [409, 'specstream.idempotency_conflict', false],
    [422, 'specstream.invalid_request', false],
    [503, 'specstream.rate_limited', true],
    [500, 'specstream.unavailable', true],
]);

/** @return array<string, mixed> */
function specStreamFixture(string $name): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/SpecStream/'.$name.'.json'), true, 512, JSON_THROW_ON_ERROR);
}

function specStreamSearchRequest(array $options = []): DriverRequest
{
    $profile = app(SourceCatalog::class)->profile('specstream', 'quick', $options);

    return new DriverRequest('specstream-test', $profile, $profile, 'Who is the CEO of Stripe?', CarbonImmutable::now()->addMinute(), static function (): void {});
}
