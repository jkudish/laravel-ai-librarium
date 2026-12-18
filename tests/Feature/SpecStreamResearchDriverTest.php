<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use Jkudish\LaravelAiLibrarium\Drivers\SpecStream\SpecStreamResearchDriver;
use Jkudish\LaravelAiLibrarium\Exceptions\DriverException;
use Jkudish\LaravelAiLibrarium\Execution\DriverRequest;
use Jkudish\LaravelAiLibrarium\Execution\RunRuntime;
use Jkudish\LaravelAiLibrarium\Facades\Librarium;
use Jkudish\LaravelAiLibrarium\SourceCatalog;

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-12-16T01:47:45Z');
    config(['librarium.runs.store' => 'memory', 'app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
    Http::preventStrayRequests();
    Sleep::fake();
});

afterEach(fn () => CarbonImmutable::setTestNow());

const SPECSTREAM_REPORT = 'rr_3086314730dcbf7de33a19d3';

it('recovers a queued report through find()->refresh() from running to completed without resubmitting', function (): void {
    Bus::fake();
    Http::fake([
        'https://api.specstream.ai/v1/research' => Http::response(specStreamResearchFixture('research-start'), 202),
        'https://api.specstream.ai/v1/research/*' => Http::sequence()
            ->push(specStreamReport('running'))
            ->push(specStreamReport('completed')),
    ]);

    $queued = Librarium::research('Which countries have launched a retail CBDC?')->deep()->only(['specstream'])
        ->options(['specstream' => ['report_depth' => 'quick']])->queue();
    $started = app(RunRuntime::class)->start($queued->id());
    $running = Librarium::find($queued->id())->refresh();
    $done = Librarium::find($queued->id())->refresh();
    $result = $done->result('specstream');

    expect($started->status())->toBe('running')
        ->and($running->status())->toBe('running')
        ->and($done->status())->toBe('done')
        ->and($result['provenance']['variant'])->toBe('specstream-research')
        ->and($result['answer'])->toBe("# Retail CBDCs\n\nThe Bahamas launched the Sand Dollar in 2020 [1]. Nigeria launched the eNaira in 2021 [2][3].")
        ->and($result['citations'])->toBe([
            ['url' => 'https://www.centralbankbahamas.com/sand-dollar', 'title' => 'Sand Dollar'],
            ['url' => 'https://enaira.gov.ng/about', 'title' => 'About eNaira'],
        ])
        ->and(array_column($result['search_results'], 'url'))->toBe([
            'https://www.centralbankbahamas.com/sand-dollar',
            'https://enaira.gov.ng/about',
            'https://www.atlanticcouncil.org/cbdctracker/',
        ])
        ->and($result['cost']['reported'])->toBe('0.1')
        ->and(json_encode($done->toArray()))->not->toContain(SPECSTREAM_REPORT);
    $posts = Http::recorded(fn (Request $request): bool => $request->method() === 'POST');
    expect($posts)->toHaveCount(1)
        ->and($posts[0][0]->url())->toBe('https://api.specstream.ai/v1/research')
        ->and($posts[0][0]->data())->toBe(['input' => 'Which countries have launched a retail CBDC?', 'depth' => 'quick'])
        ->and($posts[0][0]->header('Authorization'))->toBe(['Bearer testing-specstream-key'])
        ->and($posts[0][0]->header('Idempotency-Key')[0])->toStartWith('librarium-');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->url() === 'https://api.specstream.ai/v1/research/'.SPECSTREAM_REPORT);
    Http::assertSentCount(3);
    Sleep::assertNeverSlept();
});

it('maps a failed report to a terminal error naming SpecStream code and message', function (): void {
    Bus::fake();
    Http::fake([
        'https://api.specstream.ai/v1/research' => Http::response(specStreamResearchFixture('research-start'), 202),
        'https://api.specstream.ai/v1/research/*' => Http::response(specStreamResearchFixture('research-failed')),
    ]);

    $queued = Librarium::research('Which countries have launched a retail CBDC?')->deep()->only(['specstream'])
        ->options(['specstream' => ['report_depth' => 'quick']])->queue();
    app(RunRuntime::class)->start($queued->id());
    $run = Librarium::find($queued->id())->refresh();

    expect($run->status())->toBe('failed')
        ->and($run->result('specstream')['error']['code'])->toBe('specstream_research.failed')
        ->and($run->result('specstream')['error']['retryable'])->toBeFalse()
        ->and($run->result('specstream')['answer'])->toBeNull()
        // SpecStream reports charged_usd 0.0 for a failed report, so the cost is known, not missing.
        ->and($run->result('specstream')['cost']['reported'])->toBe('0')
        ->and($run->diagnostics()[0])->toMatchArray(['code' => 'specstream_research.failed', 'category' => 'permanent', 'operation' => 'retrieve', 'provider_code' => 'internal_error']);
    expect(Librarium::find($queued->id())->refresh()->status())->toBe('failed');
    Http::assertSentCount(2);

    $exception = specStreamResearchFailure(specStreamResearchFixture('research-failed')['data']);
    expect($exception->errorCode)->toBe('specstream_research.failed')
        ->and($exception->getMessage())->toBe('SpecStream could not complete the research report (internal_error: ModelError).')
        ->and($exception->fallbackAllowed)->toBeFalse();
});

it('keeps a report recoverable while SpecStream is busy', function (): void {
    Bus::fake();
    Http::fake([
        'https://api.specstream.ai/v1/research' => Http::response(specStreamResearchFixture('research-start'), 202),
        'https://api.specstream.ai/v1/research/*' => Http::sequence()
            ->push(['error' => ['code' => 'rate_limited']], 503, ['Retry-After' => '5'])
            ->push(specStreamReport('completed')),
    ]);

    $queued = Librarium::research('q')->deep()->only(['specstream'])->options(['specstream' => ['report_depth' => 'quick']])->queue();
    app(RunRuntime::class)->start($queued->id());

    expect(Librarium::find($queued->id())->refresh()->status())->toBe('running')
        ->and(Librarium::find($queued->id())->refresh()->status())->toBe('done');
});

it('selects the pricing identity and deadline from report_depth', function (array $options, string $depth, string $identity, int $deadline): void {
    $profile = app(SourceCatalog::class)->profile('specstream', 'deep', $options);

    expect($profile->id)->toBe('specstream-research')
        ->and($profile->options)->toBe(['report_depth' => $depth])
        ->and($profile->pricingIdentity?->key())->toBe($identity)
        ->and($profile->pricingUsage?->toArray())->toBe(['research_requests' => '1'])
        ->and(SpecStreamResearchDriver::deadlineSeconds($profile))->toBe($deadline);
})->with([
    'default standard' => [[], 'standard', 'specstream:research-standard', 2400],
    'quick' => [['report_depth' => 'quick'], 'quick', 'specstream:research-quick', 600],
    'deep' => [['report_depth' => 'deep'], 'deep', 'specstream:research-deep', 3000],
]);

it('sends report_depth as depth and quotes its configured price before dispatch', function (): void {
    config(['ai-pricing.prices.specstream:research-deep' => ['research_requests' => ['amount' => '1', 'currency' => 'USD']]]);
    Bus::fake();
    Http::fake(['https://api.specstream.ai/v1/research' => Http::response(['data' => ['id' => SPECSTREAM_REPORT, 'status' => 'queued', 'depth' => 'deep', 'price_usd' => 1.0]], 202)]);

    $plan = Librarium::research('q')->deep()->only(['specstream'])->options(['specstream' => ['report_depth' => 'deep']])->dryRun();
    $queued = Librarium::research('q')->deep()->only(['specstream'])->options(['specstream' => ['report_depth' => 'deep']])->queue();
    app(RunRuntime::class)->start($queued->id());

    expect($plan->result('specstream')['cost']['estimated'])->toBe('1');
    Http::assertSent(fn (Request $request): bool => $request->data() === ['input' => 'q', 'depth' => 'deep']);
});

it('rejects unknown report depths and options on the deep variant before any request', function (array $options): void {
    Http::fake();

    expect(fn () => Librarium::research('q')->deep()->only(['specstream'])->options(['specstream' => $options])->dryRun())->toThrow(ValidationException::class);
    Http::assertNothingSent();
})->with([[['report_depth' => 'max']], [['depth' => 'deep']]]);

it('polls an inline report to completion and cancels nothing', function (): void {
    Http::fake([
        'https://api.specstream.ai/v1/research' => Http::response(specStreamResearchFixture('research-start'), 202),
        'https://api.specstream.ai/v1/research/*' => Http::sequence()
            ->push(specStreamReport('queued'))
            ->push(specStreamReport('completed')),
    ]);
    $profile = app(SourceCatalog::class)->profile('specstream', 'deep', ['report_depth' => 'quick']);
    $request = new DriverRequest('specstream-test', $profile, $profile, 'q', CarbonImmutable::now()->addHour(), static function (): void {});

    $result = app(SpecStreamResearchDriver::class)->run($request);

    expect($result->usage?->actualCost)->toBe('0.1')
        ->and($result->citations)->toHaveCount(2)
        ->and($result->searchResults)->toHaveCount(3);
    Http::assertSentCount(3);
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/cancel'));
});

/** @return array<string, mixed> */
function specStreamResearchFixture(string $name): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/SpecStream/'.$name.'.json'), true, 512, JSON_THROW_ON_ERROR);
}

/**
 * The documented completed-report shape (specstream.ai/docs/research). Two
 * sentences cite the eNaira page, so citations are de-duplicated by URL.
 *
 * @return array<string, mixed>
 */
function specStreamReport(string $status): array
{
    $data = ['id' => SPECSTREAM_REPORT, 'status' => $status, 'stage' => $status === 'completed' ? 'done' : 'searching', 'depth' => 'quick',
        'created_at' => '2026-12-16T01:47:45.399421Z', 'completed_at' => null, 'report' => null, 'usage' => ['searches' => 2, 'pages_read' => 3, 'charged_usd' => 0.0]];
    if ($status === 'completed') {
        $data['completed_at'] = '2026-12-16T01:48:53.364972Z';
        $data['usage']['charged_usd'] = 0.1;
        $data['report'] = [
            'title' => 'Retail CBDCs',
            'format' => 'markdown',
            'content' => "# Retail CBDCs\n\nThe Bahamas launched the Sand Dollar in 2020 [1]. Nigeria launched the eNaira in 2021 [2][3].",
            'citations' => [
                ['n' => 1, 'url' => 'https://www.centralbankbahamas.com/sand-dollar', 'title' => 'Sand Dollar', 'read_at' => '2026-12-16T01:48:01Z', 'excerpt' => 'Launched in October 2020.', 'start' => 16, 'end' => 63, 'supported' => true],
                ['n' => 2, 'url' => 'https://enaira.gov.ng/about', 'title' => 'About eNaira', 'read_at' => '2026-12-16T01:48:02Z', 'excerpt' => 'Launched in October 2021.', 'start' => 64, 'end' => 105, 'supported' => true],
                ['n' => 3, 'url' => 'https://enaira.gov.ng/about', 'title' => 'About eNaira', 'read_at' => '2026-12-16T01:48:02Z', 'excerpt' => 'The eNaira is a CBDC.', 'start' => 64, 'end' => 105, 'supported' => true],
            ],
            'sources' => [
                ['n' => 1, 'url' => 'https://www.centralbankbahamas.com/sand-dollar', 'title' => 'Sand Dollar', 'read_at' => '2026-12-16T01:48:01Z', 'cited' => true],
                ['n' => 2, 'url' => 'https://enaira.gov.ng/about', 'title' => 'About eNaira', 'read_at' => '2026-12-16T01:48:02Z', 'cited' => true],
                ['n' => 3, 'url' => 'https://www.atlanticcouncil.org/cbdctracker/', 'title' => 'CBDC Tracker', 'read_at' => '2026-12-16T01:48:03Z', 'cited' => false],
            ],
        ];
    }

    return ['data' => $data];
}

/** @param array<string, mixed> $data */
function specStreamResearchFailure(array $data): DriverException
{
    Http::fake(['https://api.specstream.ai/v1/research/*' => Http::response(['data' => $data])]);
    $profile = app(SourceCatalog::class)->profile('specstream', 'deep', ['report_depth' => 'quick']);
    $request = new DriverRequest('specstream-test', $profile, $profile, 'q', CarbonImmutable::now()->addHour(), static function (): void {});
    Http::fake(['https://api.specstream.ai/v1/research' => Http::response(specStreamResearchFixture('research-start'), 202)]);

    try {
        app(SpecStreamResearchDriver::class)->run($request);
    } catch (DriverException $exception) {
        return $exception;
    }

    throw new LogicException('Expected the report to fail.');
}

it('cancels a report whose acknowledgement does not match the requested depth', function (): void {
    Bus::fake();
    Http::fake([
        'https://api.specstream.ai/v1/research' => Http::response(specStreamResearchFixture('research-start'), 202),
        'https://api.specstream.ai/v1/research/*/cancel' => Http::response(['data' => ['status' => 'cancelled']]),
    ]);

    // The fixture acknowledges a quick report; this request asked for deep.
    $queued = Librarium::research('q')->deep()->only(['specstream'])
        ->options(['specstream' => ['report_depth' => 'deep']])->queue();
    app(RunRuntime::class)->start($queued->id());

    expect(Librarium::find($queued->id())->result('specstream')['error']['code'])->toBe('specstream_research.ambiguous_submission');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && str_ends_with($request->url(), '/cancel'));
});
