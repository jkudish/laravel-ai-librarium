<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;
use Jkudish\LaravelAiLibrarium\Collection\Enums\Operation;
use Jkudish\LaravelAiLibrarium\Drivers\SearchApi\SearchApiDriver;
use Jkudish\LaravelAiLibrarium\Exceptions\DriverException;
use Jkudish\LaravelAiLibrarium\Exceptions\SelectionException;
use Jkudish\LaravelAiLibrarium\Execution\DriverRequest;
use Jkudish\LaravelAiLibrarium\Facades\Librarium;
use Jkudish\LaravelAiLibrarium\ProfileCatalog;
use Jkudish\LaravelAiLibrarium\Profiles\Enums\ObservationMode;
use Jkudish\LaravelAiLibrarium\Responses\Enums\CitationDerivation;
use Jkudish\LaravelAiLibrarium\Responses\Enums\ContentFormat;
use Jkudish\LaravelAiLibrarium\Responses\Enums\ResultKind;
use Jkudish\LaravelAiLibrarium\SourceCatalog;

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-08-16T12:00:00Z');

    collect(config('librarium.profiles'))
        ->filter(fn (array $profile): bool => data_get($profile, 'driver') === SearchApiDriver::class)
        ->keys()
        ->each(fn (string $id) => config()->set("librarium.profiles.{$id}.credential", 'testing-searchapi-key'));
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

it('registers the six SearchAPI Profiles with explicit configured-only pricing assumptions', function (): void {
    $profiles = app(ProfileCatalog::class)->all()
        ->filter(fn ($item): bool => $item->profile->driver === SearchApiDriver::class)
        ->mapWithKeys(fn ($item, string $id): array => [$id => [
            $item->profile->pricingIdentity?->key(),
            $item->profile->pricingUsage?->toArray(),
            $item->profile->pricingUsageConservative,
        ]]);

    expect($profiles->all())->toBe([
        'searchapi' => ['searchapi:search', ['successful_search_request' => '1'], true],
        'searchapi-chatgpt' => ['searchapi:search', ['successful_search_request' => '1'], true],
        'searchapi-gemini' => ['searchapi:search', ['successful_search_request' => '1'], true],
        'searchapi-google-ai-mode' => ['searchapi:search', ['successful_search_request' => '1'], true],
        'searchapi-bing-copilot' => ['searchapi:search', ['successful_search_request' => '1'], true],
        'searchapi-google-ai-overview' => ['searchapi:search', ['successful_search_request' => '2'], true],
    ]);
});

it('declares canonical surface semantics for all five SearchAPI surface Profiles', function (): void {
    config(['librarium.engines.collector' => 'searchapi']);
    $profiles = collect(Librarium::sources()['engines'])
        ->filter(fn (array $engine): bool => in_array('searchapi', $engine['collectors'], true))
        ->map(fn (array $engine) => app(SourceCatalog::class)->profile($engine['id'], 'quick'));

    expect($profiles)->toHaveCount(5);
    $profiles->each(function ($profile): void {
        expect($profile->resultKind)->toBe(ResultKind::SurfaceObservation)
            ->and($profile->observation)->toBe(ObservationMode::SurfaceSnapshot)
            ->and($profile->retrievalMethods->map->value->all())->toBe(['surface_collector']);
    });
});

it('keeps SearchAPI pricing unavailable until the operator configures its rate', function (): void {
    $quote = variantQuote('searchapi');

    expect($quote->completeness->value)->toBe('unavailable')
        ->and($quote->cost)->toBeNull();

    Http::assertNothingSent();
});

it('quotes SearchAPI offline after the operator configures its request rate', function (string $profile, string $cost): void {
    config()->set('ai-pricing.prices.searchapi:search', [
        'successful_search_request' => ['amount' => '0.004', 'currency' => 'USD'],
    ]);

    $quote = variantQuote($profile);

    expect($quote->completeness->value)->toBe('complete')
        ->and((string) $quote->cost->amount)->toBe($cost)
        ->and($quote->source->value)->toBe('configured');

    Http::assertNothingSent();
})->with([
    'one SearchAPI request' => ['searchapi', '0.004'],
    'two SearchAPI requests' => ['searchapi-google-ai-overview', '0.008'],
]);

it('sends one bearer-authenticated GET with the built-in engine and query and no URL credential', function (string $profile, string $engine): void {
    Http::fake(['https://www.searchapi.io/*' => Http::response([
        'organic_results' => [['title' => 'T', 'link' => 'https://example.com/a', 'snippet' => 'S']],
        'markdown' => '[Example](https://example.com/a) is useful.',
        'reference_links' => [['title' => 'Example', 'url' => 'https://example.com/a']],
    ])]);

    searchApiDriver()->run(searchApiRequest($profile));

    Http::assertSent(function (Request $request) use ($engine): bool {
        $query = searchApiQuery($request);

        return $request->method() === 'GET'
            && str_starts_with($request->url(), 'https://www.searchapi.io/api/v1/search')
            && ($query['engine'] ?? null) === $engine
            && ($query['q'] ?? null) === 'best pizza in Rome'
            && $request->hasHeader('Authorization', 'Bearer testing-searchapi-key')
            && ! str_contains($request->url(), 'testing-searchapi-key')
            && ! str_contains($request->url(), 'api_key');
    });
    Http::assertSentCount(1);
})->with([
    'raw google' => ['searchapi', 'google'],
    'chatgpt' => ['searchapi-chatgpt', 'chatgpt'],
    'gemini' => ['searchapi-gemini', 'gemini'],
    'google ai mode' => ['searchapi-google-ai-mode', 'google_ai_mode'],
    'bing copilot' => ['searchapi-bing-copilot', 'bing_copilot'],
]);

it('normalizes a raw Google search into Markdown evidence sections with filtered, deduplicated citations', function (): void {
    Http::fake(['https://www.searchapi.io/*' => Http::response([
        'search_metadata' => ['id' => 'sm-9'],
        'organic_results' => [
            ['title' => 'First', 'link' => 'https://example.com/first', 'snippet' => 'First snippet'],
            ['title' => 'Duplicate', 'link' => 'https://example.com/first', 'snippet' => 'dup'],
            ['title' => 'Navigation', 'link' => 'https://www.google.com/search?q=x', 'snippet' => 'nav'],
        ],
        'ai_overview' => [
            'markdown' => 'AI overview text.',
            'reference_links' => [['title' => 'Reference', 'link' => 'https://example.org/ref']],
        ],
        'top_stories' => [['title' => 'Story', 'link' => 'https://news.example.com/s', 'source' => 'Example News', 'date' => '2026-08-01']],
        'knowledge_graph' => ['source' => ['title' => 'Knowledge', 'link' => 'https://kg.example.com/x']],
    ])]);

    $result = searchApiDriver()->run(searchApiRequest('searchapi'));

    expect($result->contentFormat)->toBe(ContentFormat::Markdown)
        ->and($result->content)->toContain('### [First](https://example.com/first)')
        ->toContain('## AI Overview')
        ->toContain('AI overview text.')
        ->toContain('## Top Stories')
        ->toContain('## Knowledge Graph Sources')
        ->not->toContain('https://www.google.com/search?q=x')
        ->and($result->provider)->toBe('searchapi')
        ->and($result->provenance->resultKind)->toBe(ResultKind::SearchResults)
        ->and($result->provenance->corpora->map->value->all())->toBe(['web'])
        ->and($result->provenance->retrievalMethods->map->value->all())->toBe(['search_endpoint'])
        ->and($result->provenance->collector)->toBeNull()
        ->and($result->provenance->surface)->toBeNull()
        ->and($result->citations->pluck('source.url')->all())->toBe([
            'https://example.com/first',
            'https://example.org/ref',
            'https://news.example.com/s',
            'https://kg.example.com/x',
        ])
        ->and($result->citations->pluck('derivation')->unique()->all())->toBe([CitationDerivation::ProviderReported])
        ->and((array) $result->providerMeta)->toBe(['request_id' => 'sm-9', 'result_count' => 3]);
});

it('maps a surface answer from provider Markdown with collector-extracted citations and the reported model', function (): void {
    Http::fake(['https://www.searchapi.io/*' => Http::response([
        'search_metadata' => ['id' => 'sm-2'],
        'markdown' => 'ChatGPT [says](https://example.com/answer) hello.',
        'reference_links' => [
            ['title' => 'Answer', 'url' => 'https://example.com/answer', 'snippet' => 'snip'],
            ['title' => 'Duplicate', 'url' => 'https://example.com/answer'],
            ['title' => 'Bad scheme', 'url' => 'ftp://example.com/x'],
        ],
        'response_metadata' => ['model' => 'gpt-observed'],
        'organic_results' => [['title' => 'leak', 'link' => 'https://leak.example.com', 'snippet' => 'x']],
    ])]);

    $result = searchApiDriver()->run(searchApiRequest('searchapi-chatgpt'));

    expect($result->content)->toBe('ChatGPT [says](https://example.com/answer) hello.')
        ->and($result->provider)->toBe('searchapi')
        ->and($result->model)->toBe('gpt-observed')
        ->and($result->provenance->resultKind)->toBe(ResultKind::SurfaceObservation)
        ->and($result->provenance->retrievalMethods->map->value->all())->toBe(['surface_collector'])
        ->and($result->provenance->corpora->map->value->all())->toBe(['web'])
        ->and($result->provenance->observationMode)->toBe(ObservationMode::SurfaceSnapshot)
        ->and($result->provenance->collector)->toBe('searchapi')
        ->and($result->provenance->surface)->toBe('chatgpt')
        ->and($result->citations)->toHaveCount(1)
        ->and($result->citations->first()->derivation)->toBe(CitationDerivation::CollectorExtracted)
        ->and($result->citations->first()->source->url)->toBe('https://example.com/answer')
        ->and($result->citations->first()->excerpt)->toBe('snip');

    $wire = json_encode($result->toArray(), JSON_THROW_ON_ERROR);
    expect($wire)->not->toContain('leak.example.com')
        ->not->toContain('organic_results')
        ->not->toContain('response_metadata');

    Http::assertSent(fn (Request $request): bool => (searchApiQuery($request)['web_search'] ?? null) === 'true'
        && (searchApiQuery($request)['engine'] ?? null) === 'chatgpt');
});

it('falls back to typed text blocks when the surface Markdown is incomplete and reports no model when absent', function (): void {
    Http::fake(['https://www.searchapi.io/*' => Http::response([
        'markdown' => 'See [broken](https://example.com/x',
        'text_blocks' => [
            ['type' => 'header', 'answer' => 'Overview'],
            ['type' => 'future_block', 'answer' => 'A concise answer.'],
            ['type' => 'unordered_list', 'items' => [
                ['answer' => 'Point one'],
                ['answer' => 'Point two'],
            ]],
            // Google AI Mode product comparisons: headers and rows, no answer.
            ['type' => 'table', 'table' => [
                'headers' => ['Tool', 'Best for'],
                'rows' => [['Acme Cull', 'Speed | volume'], ['Orbit Sort', 'Local'], ['Path \\| comparison', "First\r\nsecond\rthird\nfourth"]],
            ]],
        ],
        'reference_links' => [],
    ])]);

    $result = searchApiDriver()->run(searchApiRequest('searchapi-gemini'));

    expect($result->content)->toContain('### Overview')
        ->toContain('A concise answer.')
        ->toContain('- Point one')
        ->toContain('- Point two')
        ->toContain("| Tool | Best for |\n| --- | --- |\n| Acme Cull | Speed \\| volume |\n| Orbit Sort | Local |")
        ->toContain('| Path \\\\\\| comparison | First second third fourth |')
        ->not->toContain('broken')
        ->and($result->model)->toBeNull()
        ->and($result->citations)->toBeEmpty()
        ->and($result->provenance->surface)->toBe('gemini');
});

it('drops the repeated lead SearchAPI writes into Bing Copilot list items and leaves other text verbatim', function (): void {
    $fixture = searchApiFixture('bing-copilot-repeated-list-items');
    // The second answer's Markdown is unusable, so the text blocks render it.
    Http::fake(['https://www.searchapi.io/*' => Http::sequence()->push($fixture)->push([...$fixture, 'markdown' => 'See [broken](https://example.com/x'])->push($fixture)]);

    $result = searchApiDriver()->run(searchApiRequest('searchapi-bing-copilot'));

    expect($result->content)->toBe(implode("\n", [
        '## Acme Relay and Orbit Cam lead live onboard video for motorsport.',
        '',
        '## 🥇 Top systems',
        '',
        '- Full HD 1080p at 60 fps with a global shutter [0](https://cameras.example.com/best)',
        '- Live streaming straight to the pit wall [1](https://pitwall.example.org/streaming-(2026-guide))',
        '- Acme Relay supplies multi‑camera RF kits used in rally and endurance racing Supports up to nine cameras per car Uses aircraft relays where terrain blocks the signal [2](https://relay.example.net/motorsport/)',
        '1. Bonded 5G uplink [9]()',
        '- Multi‑destination streaming [3](https://streams.example.com/)',
        '',
        'Prices vary very very widely between series.',
        '',
        '- No. No contract is needed for a single event [4](https://rental.example.com/)',
        '',
        '| Kit | Kit | Latency |',
        '| :--- | :--- | :--- |',
        '| Orbit Cam | Orbit Cam | 0.5 s |',
        '',
        'We tried. We tried again the next day.',
        '',
        '- Foo bar Foo barn [5](https://barn.example.com/)',
        '- Wi-Fi Wi-Fi [5](https://barn.example.com/)',
        '- Tom and Jerry. Tom and Jerry’s creators [5](https://barn.example.com/)',
        '',
        '```',
        '- echo hello world echo hello world',
        '```',
    ]))
        ->and($result->citations)->toHaveCount(5)
        ->and($result->provenance->surface)->toBe('bing_copilot');

    // The text-block fallback carries the same repeat.
    expect(searchApiDriver()->run(searchApiRequest('searchapi-bing-copilot'))->content)->toBe(implode("\n", [
        '### Top systems',
        '',
        '- Full HD 1080p at 60 fps with a global shutter',
        '- Live streaming straight to the pit wall',
    ]));

    // Only Copilot is rewritten: another surface keeps the same Markdown verbatim.
    expect(searchApiDriver()->run(searchApiRequest('searchapi-chatgpt'))->content)->toBe($fixture['markdown']);
});

it('fails an AI Mode answer with no AI content and never uses organic or local results', function (): void {
    Http::fake(['https://www.searchapi.io/*' => Http::response([
        'local_results' => [['title' => 'Local', 'link' => 'https://maps.example.com']],
        'web_results' => [['title' => 'Web', 'link' => 'https://web.example.com']],
        'markdown' => '',
        'text_blocks' => [],
    ])]);

    try {
        searchApiDriver()->run(searchApiRequest('searchapi-google-ai-mode'));
        $this->fail('An AI Mode response without AI content should fail.');
    } catch (DriverException $exception) {
        expect($exception->errorCode)->toBe('searchapi.invalid_response');
    }
});

it('runs Google AI Overview as exactly two calls, passing zero retention on both and returning the stage-two answer', function (): void {
    config()->set('librarium.profiles.searchapi-google-ai-overview.options.zero_retention', true);

    Http::fake(function (Request $request) {
        return match (searchApiQuery($request)['engine'] ?? null) {
            'google' => Http::response(['ai_overview' => ['page_token' => 'token-abc']]),
            'google_ai_overview' => Http::response([
                'markdown' => 'Overview answer [source](https://example.com/o).',
                'reference_links' => [['title' => 'Source', 'url' => 'https://example.com/o']],
            ]),
            default => Http::response([], 500),
        };
    });

    $result = searchApiDriver()->run(searchApiRequest('searchapi-google-ai-overview'));

    expect($result->content)->toBe('Overview answer [source](https://example.com/o).')
        ->and($result->provenance->resultKind)->toBe(ResultKind::SurfaceObservation)
        ->and($result->provenance->retrievalMethods->map->value->all())->toBe(['surface_collector'])
        ->and($result->provenance->observationMode)->toBe(ObservationMode::SurfaceSnapshot)
        ->and($result->provenance->collector)->toBe('searchapi')
        ->and($result->provenance->surface)->toBe('google_ai_overview')
        ->and($result->citations->pluck('source.url')->all())->toBe(['https://example.com/o']);

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => (searchApiQuery($request)['engine'] ?? null) === 'google'
        && (searchApiQuery($request)['zero_retention'] ?? null) === 'true');
    Http::assertSent(fn (Request $request): bool => (searchApiQuery($request)['engine'] ?? null) === 'google_ai_overview'
        && (searchApiQuery($request)['page_token'] ?? null) === 'token-abc'
        && (searchApiQuery($request)['zero_retention'] ?? null) === 'true');
});

it('reads an inline AI Overview from the first search without a second request', function (): void {
    Http::fake(['https://www.searchapi.io/*' => Http::response(searchApiFixture('google-inline-ai-overview'))]);

    $result = searchApiDriver()->run(searchApiRequest('searchapi-google-ai-overview'));

    expect($result->content)->toStartWith('Example Brand is a synthetic photo tool.')
        ->and($result->provenance->surface)->toBe('google_ai_overview')
        ->and($result->citations->map(fn ($citation): array => [$citation->source->url, $citation->source->providerReference, $citation->source->publisher])->all())->toBe([
            ['https://example.com', 'https://www.google.com/goto?url=CAESOFN5bnRoZXRpYy1vcGFxdWUtdG9rZW4tb25l', 'Example Brand'],
            ['https://reviews.example.org', 'https://www.google.com/goto?url=CAESOFN5bnRoZXRpYy1vcGFxdWUtdG9rZW4tdHdv', 'Example Reviews'],
        ])
        ->and($result->citations->pluck('derivation')->unique()->all())->toBe([CitationDerivation::CollectorExtracted]);
    Http::assertSentCount(1);
});

it('follows page_token only when the first search has no inline overview, despite its not-available error', function (): void {
    Http::fake(fn (Request $request) => Http::response(searchApiFixture(match (searchApiQuery($request)['engine'] ?? null) {
        'google' => 'google-page-token',
        'google_ai_overview' => 'google-ai-overview-page',
    })));

    $result = searchApiDriver()->run(searchApiRequest('searchapi-google-ai-overview'));

    expect($result->content)->toStartWith('Synthetic tools include Example Brand')
        // goto → favicon origin; plain link kept; url?q= target recovered;
        // Google shopping and an opaque link without favicon yield nothing.
        ->and($result->citations->map(fn ($citation): array => [$citation->source->url, $citation->source->providerReference])->all())->toBe([
            ['https://example.com', 'https://www.google.com/goto?url=CAESOFN5bnRoZXRpYy1vcGFxdWUtdG9rZW4tb25l'],
            ['https://www.example.net/guide', null],
            ['https://www.example.org/legacy', 'https://www.google.com/url?q=https://www.example.org/legacy&sa=U'],
        ]);
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => (searchApiQuery($request)['engine'] ?? null) === 'google_ai_overview'
        && (searchApiQuery($request)['page_token'] ?? null) === 'synthetic-page-token');
});

it('distinguishes a SERP without an AI Overview from an overview the driver cannot read', function (array $first, ?array $second, string $code, int $requests): void {
    Http::fake(fn (Request $request) => Http::response((searchApiQuery($request)['engine'] ?? null) === 'google' ? $first : ($second ?? [])));

    try {
        searchApiDriver()->run(searchApiRequest('searchapi-google-ai-overview'));
        $this->fail('The overview workflow should fail.');
    } catch (DriverException $exception) {
        expect($exception->errorCode)->toBe($code);
    }

    Http::assertSentCount($requests);
})->with([
    'no ai_overview key' => [searchApiFixture('google-no-ai-overview'), null, 'searchapi.no_ai_overview', 1],
    'empty ai_overview' => [['ai_overview' => []], null, 'searchapi.no_ai_overview', 1],
    'inline references without readable text and no token' => [['ai_overview' => ['markdown' => 'broken [link](https://x', 'reference_links' => [['link' => 'https://www.example.com/']]]], null, 'searchapi.ai_overview_unparsed', 1],
    'token page with no overview material' => [searchApiFixture('google-page-token'), ['search_metadata' => ['id' => 'x']], 'searchapi.no_ai_overview', 2],
    'token page with unreadable overview material' => [searchApiFixture('google-page-token'), ['text_blocks' => [['type' => 'image']]], 'searchapi.ai_overview_unparsed', 2],
]);

it('keeps oversized redirect links out of the 255-character provider reference', function (): void {
    $link = 'https://www.google.com/goto?url=CAES'.str_repeat('A', 300);
    Http::fake(['https://www.searchapi.io/*' => Http::response(['ai_overview' => [
        'markdown' => 'Synthetic overview.',
        'reference_links' => [['link' => $link, 'favicon' => 'https://encrypted-tbn1.gstatic.com/faviconV2?url=https://example.com&client=AIM']],
    ]])]);

    $citation = searchApiDriver()->run(searchApiRequest('searchapi-google-ai-overview'))->citations->sole();

    expect($citation->source->url)->toBe('https://example.com')
        ->and($citation->source->providerReference)->toBeNull();
});

it('applies a profile request timeout below the shared deadline and keeps the default otherwise', function (?int $configured, int $expected): void {
    if ($configured !== null) {
        config()->set('librarium.profiles.searchapi-chatgpt.options.request_timeout_seconds', $configured);
    }
    $timeouts = [];
    Http::fake(function (Request $request, array $options) use (&$timeouts) {
        $timeouts[] = $options['timeout'] ?? null;

        return Http::response(['markdown' => 'Synthetic answer.', 'reference_links' => []]);
    });

    searchApiDriver()->run(searchApiRequest('searchapi-chatgpt', CarbonImmutable::now()->addSeconds(120)));
    searchApiDriver()->run(searchApiRequest('searchapi-chatgpt', CarbonImmutable::now()->addSeconds(10)));

    expect($timeouts)->toBe([$expected, min($expected, 10)]);
})->with([
    'default' => [null, 20],
    'configured' => [60, 60],
]);

it('rejects an invalid request timeout before any request', function (mixed $value): void {
    config()->set('librarium.profiles.searchapi-chatgpt.options.request_timeout_seconds', $value);
    Http::fake();

    expect(app(ProfileCatalog::class)->find('searchapi-chatgpt')?->isEligible())->toBeFalse();
    Http::assertNothingSent();
})->with([0, 601, '30']);

it('respects the shared deadline and never starts the second overview call after time runs out', function (): void {
    Http::fake(function (Request $request) {
        if ((searchApiQuery($request)['engine'] ?? null) === 'google') {
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(4));

            return Http::response(['ai_overview' => ['page_token' => 'token-abc']]);
        }

        return Http::response(['markdown' => 'unreached']);
    });

    try {
        searchApiDriver()->run(searchApiRequest('searchapi-google-ai-overview', CarbonImmutable::now()->addSeconds(3)));
        $this->fail('The second overview call should not start after the deadline.');
    } catch (DriverException $exception) {
        expect($exception->errorCode)->toBe('searchapi.deadline_exceeded');
    }

    Http::assertSentCount(1);
});

it('fails closed when a required zero-retention request is not supported', function (): void {
    config()->set('librarium.profiles.searchapi.options.zero_retention', true);
    Http::fake(['https://www.searchapi.io/*' => Http::response(
        ['error' => 'Zero retention is only available on enterprise plans.'],
        403,
    )]);

    try {
        searchApiDriver()->run(searchApiRequest('searchapi'));
        $this->fail('An unsupported zero-retention request must fail.');
    } catch (DriverException $exception) {
        expect($exception->errorCode)->toBe('searchapi.zero_retention_unsupported')
            ->and($exception->fallbackAllowed)->toBeFalse();
    }
});

it('makes no request when the credential is missing or the options are invalid', function (string $mutation): void {
    Http::fake();

    if ($mutation === 'missing credential') {
        config()->set('librarium.profiles.searchapi.credential', null);
        $expected = 'searchapi.authentication';
    } else {
        config()->set('librarium.profiles.searchapi.options.zero_retention', 'yes');
        $expected = 'searchapi.invalid_options';
    }

    try {
        searchApiDriver()->run(searchApiRequest('searchapi'));
        $this->fail('The request should be rejected before any HTTP call.');
    } catch (DriverException $exception) {
        expect($exception->errorCode)->toBe($expected);
    }

    Http::assertNothingSent();
})->with(['missing credential', 'invalid options']);

it('maps expected provider failures to safe namespaced errors without leaking the response body', function (mixed $fake, string $code, bool $fallbackAllowed): void {
    Http::fake(['https://www.searchapi.io/*' => $fake]);

    try {
        searchApiDriver()->run(searchApiRequest('searchapi'));
        $this->fail('The provider failure should be mapped.');
    } catch (DriverException $exception) {
        expect($exception->errorCode)->toBe($code)
            ->and($exception->fallbackAllowed)->toBe($fallbackAllowed)
            ->and($exception->getMessage())->not->toContain('provider-secret');
    }
})->with([
    'unauthorized' => [fn () => Http::response(['secret' => 'provider-secret'], 401), 'searchapi.authentication', true],
    'forbidden' => [fn () => Http::response(['secret' => 'provider-secret'], 403), 'searchapi.authorization', true],
    'rate limited' => [fn () => Http::response(['secret' => 'provider-secret'], 429), 'searchapi.rate_limited', true],
    'server error' => [fn () => Http::response(['secret' => 'provider-secret'], 503), 'searchapi.unavailable', true],
    'malformed body' => [fn () => Http::response('provider-secret not json', 200), 'searchapi.invalid_response', true],
    'payload error' => [fn () => Http::response(['error' => 'provider-secret'], 200), 'searchapi.provider', true],
]);

it('maps a connection failure to a safe transient error', function (): void {
    Http::fake(fn () => throw new ConnectionException('cURL error: provider-secret unreachable'));

    try {
        searchApiDriver()->run(searchApiRequest('searchapi'));
        $this->fail('A connection failure should be mapped.');
    } catch (DriverException $exception) {
        expect($exception->errorCode)->toBe('searchapi.connection')
            ->and($exception->getMessage())->not->toContain('provider-secret');
    }
});

it('rejects an expired deadline before making any request', function (): void {
    Http::fake();

    try {
        searchApiDriver()->run(searchApiRequest('searchapi', CarbonImmutable::now()->subSecond()));
        $this->fail('An expired deadline should be rejected.');
    } catch (DriverException $exception) {
        expect($exception->errorCode)->toBe('searchapi.deadline_exceeded');
    }

    Http::assertNothingSent();
});

it('registers SearchAPI engines in shared catalog order without adding API baselines', function (): void {
    config(['librarium.engines.collector' => 'searchapi']);
    expect(app(ProfileCatalog::class)->find('searchapi')?->isEligible())->toBeTrue()
        ->and(array_column(Librarium::sources()['engines'], 'id'))->toBe([
            'chatgpt', 'gemini-app', 'google-ai-mode', 'google-ai-overview', 'copilot', 'bing-ai-mode', 'meta-ai',
        ]);
});

function searchApiDriver(): SearchApiDriver
{
    return app(SearchApiDriver::class);
}

function searchApiRequest(string $profileId, ?CarbonImmutable $deadline = null, string $prompt = 'best pizza in Rome'): DriverRequest
{
    $profile = app(ProfileCatalog::class)->find($profileId)?->profile;
    if ($profile === null) {
        throw new RuntimeException("Missing SearchAPI test profile [{$profileId}].");
    }

    return new DriverRequest(
        requestId: 'request-1',
        requestedProfile: $profile,
        profile: $profile,
        prompt: $prompt,
        deadline: $deadline ?? CarbonImmutable::now()->addSeconds(30),
        progressCallback: static fn (): null => null,
    );
}

/** @return array<string, string> */
function searchApiQuery(Request $request): array
{
    parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

    /** @var array<string, string> $query */
    return $query;
}

/** @return array<string, mixed> */
function searchApiFixture(string $name): array
{
    $decoded = json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/SearchApi/'.$name.'.json'), true, flags: JSON_THROW_ON_ERROR);

    return is_array($decoded) ? $decoded : [];
}

it('rejects the retired SearchAPI Perplexity name before storing a Run', function (): void {
    expect(config('librarium.profiles'))->not->toHaveKey('searchapi-perplexity');

    try {
        Librarium::research('best pizza in Rome')->only(['searchapi-perplexity'])->dryRun();
        $this->fail('The retired name should be rejected.');
    } catch (SelectionException $exception) {
        expect($exception->errorCode)->toBe('unknown_name');
    }

    Http::assertNothingSent();
});

it('keeps a retired SearchAPI Perplexity Profile from a published configuration ineligible', function (): void {
    config()->set('librarium.profiles.searchapi-perplexity', [
        ...config('librarium.profiles.searchapi-chatgpt'),
        'credential' => 'testing-searchapi-key',
    ]);

    $availability = app(ProfileCatalog::class)->find('searchapi-perplexity');

    expect($availability?->isEligible())->toBeFalse()
        ->and($availability?->reasons)->toContain('Profile is retired: SearchAPI deprecated its perplexity engine (observed 2026-10-09) and offers no replacement.');
});

/** An AI Overview page whose redirect links carry link_tokens, as SearchAPI returns them since 2026-11-06. */
function tokenizedOverview(): array
{
    $favicon = static fn (string $site): string => "https://encrypted-tbn1.gstatic.com/faviconV2?url={$site}&client=AIM";

    return [
        'markdown' => 'Synthetic overview with sources.',
        'reference_links' => [
            ['title' => 'Brand pricing', 'link' => 'https://www.google.com/goto?url=CAESopaque-one', 'link_token' => 'tok-one', 'source' => 'Example Brand', 'favicon' => $favicon('https://example.com')],
            ['title' => 'Plain page', 'link' => 'https://www.example.net/guide', 'source' => 'Example Net'],
            ['title' => 'Review', 'link' => 'https://www.google.com/goto?url=CAESopaque-two', 'link_token' => 'tok-two', 'source' => 'Reviews', 'favicon' => $favicon('https://reviews.example.org')],
            ['title' => 'Brand pricing again', 'link' => 'https://www.google.com/goto?url=CAESopaque-one', 'link_token' => 'tok-one', 'source' => 'Example Brand', 'favicon' => $favicon('https://example.com')],
            ['title' => 'Forum', 'link' => 'https://www.google.com/goto?url=CAESopaque-three', 'link_token' => 'tok-three', 'source' => 'Forum', 'favicon' => $favicon('https://forum.example.com')],
        ],
    ];
}

/**
 * A DriverRequest for the AI Overview profile that records each capture's operation.
 *
 * @param  list<string>  $captured
 */
function capturingOverviewRequest(array &$captured, ?CarbonImmutable $deadline = null): DriverRequest
{
    $profile = app(ProfileCatalog::class)->find('searchapi-google-ai-overview')?->profile ?? throw new RuntimeException('Missing profile.');

    return new DriverRequest(
        requestId: 'request-1',
        requestedProfile: $profile,
        profile: $profile,
        prompt: 'best pizza in Rome',
        deadline: $deadline ?? CarbonImmutable::now()->addSeconds(30),
        progressCallback: static fn (): null => null,
        responseCallback: function ($response, Operation $operation) use (&$captured): void {
            $captured[] = $operation->value.':'.$response->status();
        },
        noResponseCallback: function (Operation $operation) use (&$captured): void {
            $captured[] = $operation->value.':none';
        },
    );
}

/** @return list<string>|null the tokens a resolve request sent, or null for a search request */
function resolveTokens(Request $request): ?array
{
    return $request->method() === 'POST' && ($request->data()['engine'] ?? null) === 'google_resolve'
        ? array_column($request->data()['results'], 'link_token')
        : null;
}

it('resolves AI Overview link_tokens to page URLs and keeps the publisher origin for links that will not resolve', function (): void {
    config()->set('librarium.profiles.searchapi-google-ai-overview.options.resolve_links', true);
    Http::fake(fn (Request $request) => resolveTokens($request) === null
        ? Http::response(['ai_overview' => tokenizedOverview()])
        : Http::response(['search_parameters' => ['engine' => 'google_resolve'], 'results' => [
            ['link' => 'https://example.com/pricing'],
            ['link_token' => 'tok-two', 'error' => 'Google did not return a destination for this link.'],
            ['link' => 'https://www.google.com/sorry'],
        ]]));
    $captured = [];

    $result = searchApiDriver()->run(capturingOverviewRequest($captured));

    // tok-one is sent once though cited twice; a resolved Google URL is not a page.
    expect($result->citations->map(fn ($citation): array => [$citation->source->url, $citation->source->publisher])->all())->toBe([
        ['https://example.com/pricing', 'Example Brand'],
        ['https://www.example.net/guide', 'Example Net'],
        ['https://reviews.example.org', 'Reviews'],
        ['https://forum.example.com', 'Forum'],
    ])
        ->and($captured)->toBe(['inline:200', 'retrieve:200']);
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => resolveTokens($request) === ['tok-one', 'tok-two', 'tok-three']
        && $request->hasHeader('Authorization', 'Bearer testing-searchapi-key')
        && ! str_contains($request->url(), 'testing-searchapi-key'));
});

it('resends only not-ready tokens after retry_after and stops when a resend resolves nothing new', function (): void {
    config()->set('librarium.profiles.searchapi-google-ai-overview.options.resolve_links', true);
    Sleep::fake();
    $sent = [];
    Http::fake(function (Request $request) use (&$sent) {
        $tokens = resolveTokens($request);
        if ($tokens === null) {
            return Http::response(['ai_overview' => tokenizedOverview()]);
        }
        $sent[] = $tokens;

        return Http::response(['retry_after' => 1, 'results' => match (count($sent)) {
            1 => [['link_token' => 'tok-one'], ['link' => 'https://reviews.example.org/best'], ['link_token' => 'tok-three']],
            2 => [['link' => 'https://example.com/pricing'], ['link_token' => 'tok-three']],
            default => [['link_token' => 'tok-three']],
        }]);
    });

    $result = searchApiDriver()->run(searchApiRequest('searchapi-google-ai-overview'));

    expect($sent)->toBe([['tok-one', 'tok-two', 'tok-three'], ['tok-one', 'tok-three'], ['tok-three']])
        ->and($result->citations->pluck('source.url')->all())->toBe([
            'https://example.com/pricing', 'https://www.example.net/guide', 'https://reviews.example.org/best', 'https://forum.example.com',
        ]);
    Sleep::assertSleptTimes(2);
});

it('does not resend when SearchAPI asks for a wait longer than the driver allows', function (): void {
    config()->set('librarium.profiles.searchapi-google-ai-overview.options.resolve_links', true);
    Sleep::fake();
    Http::fake(fn (Request $request) => resolveTokens($request) === null
        ? Http::response(['ai_overview' => tokenizedOverview()])
        : Http::response(['retry_after' => 7, 'results' => [['link_token' => 'tok-one'], ['link_token' => 'tok-two'], ['link_token' => 'tok-three']]]));

    $result = searchApiDriver()->run(searchApiRequest('searchapi-google-ai-overview'));

    expect($result->citations->pluck('source.url')->first())->toBe('https://example.com');
    Http::assertSentCount(2);
    Sleep::assertNeverSlept();
});

it('keeps the overview and its origin citations when resolving fails', function (Closure $resolve, string $capture): void {
    config()->set('librarium.profiles.searchapi-google-ai-overview.options.resolve_links', true);
    Http::fake(fn (Request $request) => resolveTokens($request) === null
        ? Http::response(['ai_overview' => tokenizedOverview()])
        : $resolve());
    $captured = [];

    $result = searchApiDriver()->run(capturingOverviewRequest($captured));

    expect($result->content)->toBe('Synthetic overview with sources.')
        ->and($result->citations->pluck('source.url')->all())->toBe([
            'https://example.com', 'https://www.example.net/guide', 'https://reviews.example.org', 'https://forum.example.com',
        ])
        ->and($captured)->toBe(['inline:200', $capture]);
})->with([
    'rate limited' => [fn () => Http::response(['error' => 'Too many requests.'], 429), 'retrieve:429'],
    'server error' => [fn () => Http::response(['error' => 'Server Error.'], 500), 'retrieve:500'],
    'rows that do not match the request' => [fn () => Http::response(['results' => [['link' => 'https://example.com/a']]]), 'retrieve:200'],
    'connection failure' => [fn () => throw new ConnectionException('timed out'), 'retrieve:none'],
]);

it('sends no resolve request unless the profile opts in, and never under zero retention', function (array $options): void {
    foreach ($options as $key => $value) {
        config()->set("librarium.profiles.searchapi-google-ai-overview.options.{$key}", $value);
    }
    Http::fake(['https://www.searchapi.io/*' => Http::response(['ai_overview' => tokenizedOverview()])]);

    $result = searchApiDriver()->run(searchApiRequest('searchapi-google-ai-overview'));

    expect($result->citations->pluck('source.url')->first())->toBe('https://example.com');
    Http::assertSentCount(1);
})->with([
    'default' => [[]],
    'zero retention' => [['resolve_links' => true, 'zero_retention' => true]],
]);

it('holds resolve requests to five at a time and 120 a minute per SearchAPI account', function (string $exhausted): void {
    config()->set('librarium.profiles.searchapi-google-ai-overview.options.resolve_links', true);
    Sleep::fake();
    $key = 'librarium:searchapi-resolve:'.substr(hash('sha256', 'testing-searchapi-key'), 0, 32);
    if ($exhausted === 'slots') {
        foreach (range(0, 4) as $slot) {
            Cache::lock("{$key}:slot:{$slot}", 60)->get();
        }
    } else {
        foreach (range(1, 120) as $attempt) {
            RateLimiter::hit("{$key}:minute", 60);
        }
    }
    Http::fake(fn (Request $request) => Http::response(resolveTokens($request) === null
        ? ['ai_overview' => tokenizedOverview()]
        : ['results' => [['link' => 'https://example.com/a'], ['link' => 'https://example.com/b'], ['link' => 'https://example.com/c']]]));

    $result = searchApiDriver()->run(searchApiRequest('searchapi-google-ai-overview'));

    expect($result->citations->pluck('source.url')->first())->toBe('https://example.com');
    Http::assertSentCount(1);

    // Another credential is another account with its own limits.
    config()->set('librarium.profiles.searchapi-google-ai-overview.credential', 'another-searchapi-key');
    searchApiDriver()->run(searchApiRequest('searchapi-google-ai-overview'));
    Http::assertSentCount(3);
})->with(['slots', 'minute']);

it('keeps Google AI Mode redirect links as their publisher origin instead of dropping them', function (): void {
    Http::fake(['https://www.searchapi.io/*' => Http::response([
        'markdown' => 'Synthetic AI Mode answer.',
        'reference_links' => [
            ['title' => 'Direct', 'link' => 'https://www.example.com/page', 'source' => 'Example'],
            ['title' => 'Listing', 'link' => 'https://www.google.com/goto?url=CAESopaque', 'source' => 'thumbtack.com', 'favicon' => 'https://encrypted-tbn1.gstatic.com/faviconV2?url=https://www.thumbtack.com&client=AIM'],
            ['title' => 'Place', 'link' => 'https://www.google.com/searchviewer/10?svid=CCYS', 'source' => 'Google', 'favicon' => 'https://encrypted-tbn1.gstatic.com/faviconV2?url=https://www.google.com&client=AIM'],
            ['title' => 'Legacy', 'link' => 'https://www.google.com/url?q=https://www.example.org/legacy&sa=U'],
        ],
    ])]);

    $mode = searchApiDriver()->run(searchApiRequest('searchapi-google-ai-mode'));
    $gemini = searchApiDriver()->run(searchApiRequest('searchapi-gemini'));

    expect($mode->citations->map(fn ($citation): array => [$citation->source->url, $citation->source->providerReference])->all())->toBe([
        ['https://www.example.com/page', null],
        ['https://www.thumbtack.com', 'https://www.google.com/goto?url=CAESopaque'],
        ['https://www.example.org/legacy', 'https://www.google.com/url?q=https://www.example.org/legacy&sa=U'],
    ])
        // Other surfaces keep dropping Google links.
        ->and($gemini->citations->pluck('source.url')->all())->toBe(['https://www.example.com/page']);
});
