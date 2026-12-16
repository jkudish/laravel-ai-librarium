<?php

declare(strict_types=1);

namespace Jkudish\LaravelAiLibrarium\Drivers\SpecStream;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Jkudish\LaravelAiLibrarium\Collection\Enums\Operation;
use Jkudish\LaravelAiLibrarium\Contracts\DeclaresDeadline;
use Jkudish\LaravelAiLibrarium\Contracts\DurableDriver;
use Jkudish\LaravelAiLibrarium\Drivers\EvidenceUrl;
use Jkudish\LaravelAiLibrarium\Drivers\TerminalRedaction;
use Jkudish\LaravelAiLibrarium\Drivers\Valyu\ValyuSupport;
use Jkudish\LaravelAiLibrarium\Exceptions\DriverException;
use Jkudish\LaravelAiLibrarium\Execution\DriverRequest;
use Jkudish\LaravelAiLibrarium\Profile;
use Jkudish\LaravelAiLibrarium\Profiles\Enums\GroundingPolicy;
use Jkudish\LaravelAiLibrarium\Profiles\Enums\ObservationMode;
use Jkudish\LaravelAiLibrarium\Recovery\DurableSubmission;
use Jkudish\LaravelAiLibrarium\Recovery\RecoveryRequest;
use Jkudish\LaravelAiLibrarium\Responses\Citation;
use Jkudish\LaravelAiLibrarium\Responses\Enums\CitationDerivation;
use Jkudish\LaravelAiLibrarium\Responses\Enums\ContentFormat;
use Jkudish\LaravelAiLibrarium\Responses\Enums\Corpus;
use Jkudish\LaravelAiLibrarium\Responses\Enums\ResultKind;
use Jkudish\LaravelAiLibrarium\Responses\Enums\RetrievalMethod;
use Jkudish\LaravelAiLibrarium\Responses\Enums\SourceKind;
use Jkudish\LaravelAiLibrarium\Responses\ResearchResult;
use Jkudish\LaravelAiLibrarium\Responses\ResultProvenance;
use Jkudish\LaravelAiLibrarium\Responses\SearchResult;
use Jkudish\LaravelAiLibrarium\Responses\Source;
use Throwable;

/**
 * Runs one durable SpecStream research report (POST /v1/research, then
 * GET /v1/research/{id}). The report id is the recoverable handle.
 */
final readonly class SpecStreamResearchDriver implements DeclaresDeadline, DurableDriver
{
    private const string ENDPOINT = 'https://api.specstream.ai/v1/research';

    private const float CONNECT_TIMEOUT_SECONDS = 3.0;

    private const float REQUEST_TIMEOUT_SECONDS = 30.0;

    private const float CANCELLATION_TIMEOUT_SECONDS = 5.0;

    private const int POLL_INTERVAL_SECONDS = 5;

    /** SpecStream accepts questions of up to 15,000 characters. */
    private const int MAX_INPUT_CHARACTERS = 15_000;

    /**
     * Every report depth, mapped to its default polling deadline in seconds:
     * ten times SpecStream's documented runtime of about one, four and five
     * minutes (specstream.ai/docs/research, checked 2026-12-16), capped by
     * the shared research deadline.
     *
     * @var array<string, int>
     */
    public const array DEPTH_DEADLINE_SECONDS = [
        'quick' => 600,
        'standard' => 2400,
        'deep' => 3000,
    ];

    /** @return array<string, mixed> */
    public static function profileOptionRules(): array
    {
        return [
            'report_depth' => ['sometimes', 'string', 'in:'.implode(',', array_keys(self::DEPTH_DEADLINE_SECONDS))],
        ];
    }

    public static function deadlineSeconds(Profile $profile): ?int
    {
        $depth = $profile->options['report_depth'] ?? 'standard';

        return is_string($depth) ? self::DEPTH_DEADLINE_SECONDS[$depth] ?? null : null;
    }

    public function run(DriverRequest $request): ResearchResult
    {
        $this->validateRequest($request);
        $request = $request->withinSeconds(self::deadlineSeconds($request->profile) ?? self::DEPTH_DEADLINE_SECONDS['standard']);
        $reportId = $this->submit($request);
        $request->progress('SpecStream is writing the research report in the background.');
        $cleanup = true;

        try {
            while (true) {
                $this->waitBeforePolling($request);
                try {
                    $report = $this->report($request, $reportId, Operation::Poll);
                } catch (DriverException $exception) {
                    if (! in_array($exception->errorCode, ['specstream_research.connection', 'specstream_research.rate_limited', 'specstream_research.unavailable'], true)) {
                        throw $exception;
                    }

                    continue;
                }
                $result = $this->terminal($request, $report);
                if ($result !== null) {
                    $cleanup = false;

                    return $result;
                }
            }
        } catch (DriverException $exception) {
            if (! in_array($exception->errorCode, ['specstream_research.deadline_exceeded', 'specstream_research.invalid_response'], true)) {
                $cleanup = false;
            }

            throw $exception;
        } finally {
            if ($cleanup) {
                $this->cancelBestEffort($request, $reportId);
            }
        }
    }

    public function submitDurable(DriverRequest $request): DurableSubmission
    {
        $this->validateRequest($request);

        return new DurableSubmission(reference: $this->submit($request));
    }

    public function retrieveDurable(RecoveryRequest $request, string $reference): ?ResearchResult
    {
        $this->validateRequest($request);

        return $this->terminal($request, $this->report($request, $reference, Operation::Retrieve));
    }

    /**
     * Maps a completed report, returns null while it is pending, and throws
     * for every other terminal status.
     *
     * @param  array<array-key, mixed>  $report
     */
    private function terminal(DriverRequest|RecoveryRequest $request, array $report): ?ResearchResult
    {
        return match ($report['status'] ?? null) {
            'queued', 'running' => null,
            'completed' => $this->map($request, $report),
            'failed' => throw $this->reportFailure($report),
            'cancelled' => throw new DriverException('specstream_research.cancelled', 'The SpecStream research report was cancelled.', false, usage: ValyuSupport::usage(data_get($report, 'usage.charged_usd'))),
            'payment_required' => throw new DriverException('specstream_research.insufficient_credit', 'The SpecStream account balance could not pay for the research report.', false),
            default => throw $this->invalidResponse(),
        };
    }

    private function validateRequest(DriverRequest|RecoveryRequest $request): void
    {
        $profile = $request->profile;
        if ($profile->id !== 'specstream-research'
            || $profile->provider !== 'specstream'
            || $profile->model !== null
            || $profile->resultKind !== ResultKind::ResearchReport
            || $profile->grounding !== GroundingPolicy::Required
            || $profile->observation !== ObservationMode::ApiOutput
            || $profile->corpora->values()->all() !== [Corpus::Web]
            || $profile->retrievalMethods->values()->all() !== [RetrievalMethod::ResearchAgent]
        ) {
            throw new DriverException('specstream_research.invalid_profile', 'The SpecStream Research Profile has incompatible provider or provenance semantics.', false);
        }

        if (array_diff(array_keys($profile->options), ['report_depth']) !== []
            || self::deadlineSeconds($profile) === null
            || ($request instanceof DriverRequest && (trim($request->prompt) === '' || mb_strlen(trim($request->prompt)) > self::MAX_INPUT_CHARACTERS))) {
            throw new DriverException('specstream_research.invalid_request', 'The SpecStream Research query or options are invalid.', false);
        }
        if (blank($profile->credential)) {
            throw new DriverException('specstream_research.authentication', 'The SpecStream provider is not configured.', false);
        }

        $this->remainingSeconds($request);
    }

    private function depth(DriverRequest|RecoveryRequest $request): string
    {
        $depth = $request->profile->options['report_depth'] ?? 'standard';

        return is_string($depth) ? $depth : 'standard';
    }

    /**
     * Starts the report once. The Idempotency-Key derived from the Run makes
     * one retry safe: SpecStream answers the same key and body with the same
     * report instead of starting and billing a second one.
     */
    private function submit(DriverRequest $request): string
    {
        $key = 'librarium-'.$request->requestId.'-'.$request->profile->id;
        $payload = ['input' => trim($request->prompt), 'depth' => $this->depth($request)];

        for ($attempt = 0; ; $attempt++) {
            try {
                $response = $this->http($request)
                    ->withHeaders(['Idempotency-Key' => $key])
                    ->post(self::ENDPOINT, $payload);
            } catch (ConnectionException) {
                $request->captureNoResponse(Operation::Submit);
                if ($attempt > 0) {
                    throw new DriverException('specstream_research.ambiguous_submission', 'SpecStream did not answer the paid research submission; it was not retried again.', false);
                }

                continue;
            }
            $request->captureResponse($response, Operation::Submit);
            if (! $response->serverError() || $attempt > 0) {
                break;
            }
        }

        if (! in_array($response->status(), [200, 201, 202], true)) {
            throw $this->httpFailure($response);
        }

        $data = $response->json('data');
        $id = is_array($data) ? ($data['id'] ?? null) : null;
        $known = is_string($id) && preg_match('/^rr_[A-Za-z0-9]{1,64}$/D', $id) === 1;
        if (! $known || ($data['depth'] ?? null) !== $this->depth($request)) {
            if ($known) {
                // A report is charged when it completes; stop one we cannot keep a handle for.
                $this->cancelBestEffort($request, $id);
            }
            throw new DriverException('specstream_research.ambiguous_submission', 'SpecStream did not safely acknowledge the paid research submission.', false);
        }

        return $id;
    }

    /** @return array<array-key, mixed> */
    private function report(DriverRequest|RecoveryRequest $request, string $reportId, Operation $operation): array
    {
        try {
            $response = $this->http($request)->get(self::ENDPOINT.'/'.rawurlencode($reportId));
        } catch (ConnectionException) {
            $request->captureNoResponse($operation);
            $this->remainingSeconds($request);

            throw new DriverException('specstream_research.connection', 'SpecStream could not be reached while reading the research report.', false);
        }
        $request->captureResponse($response, $operation);
        $this->remainingSeconds($request);

        if ($response->status() !== 200) {
            throw $this->httpFailure($response);
        }

        $data = $response->json('data');
        if (! is_array($data) || array_is_list($data) || ($data['id'] ?? null) !== $reportId) {
            throw $this->invalidResponse();
        }

        return $data;
    }

    /** @param array<array-key, mixed> $data */
    private function map(DriverRequest|RecoveryRequest $request, array $data): ResearchResult
    {
        $report = $data['report'] ?? null;
        $content = is_array($report) ? ValyuSupport::string($report['content'] ?? null) : null;
        $citationItems = is_array($report) ? ($report['citations'] ?? []) : null;
        $sourceItems = is_array($report) ? ($report['sources'] ?? []) : null;
        if (! is_array($report) || $content === null
            || ($report['format'] ?? 'markdown') !== 'markdown'
            || ($data['depth'] ?? null) !== $this->depth($request)
            || ! is_array($citationItems) || ! array_is_list($citationItems)
            || ! is_array($sourceItems) || ! array_is_list($sourceItems)) {
            throw $this->invalidResponse();
        }

        /** @var array<string, array{title: ?string, cited: bool}> $pages */
        $pages = [];
        foreach ($sourceItems as $source) {
            $url = is_array($source) ? EvidenceUrl::sanitize($source['url'] ?? null) : null;
            if ($url !== null && ! isset($pages[$url])) {
                $pages[$url] = ['title' => ValyuSupport::string($source['title'] ?? null), 'cited' => ($source['cited'] ?? null) === true];
            }
        }

        // One citation per cited sentence: keep each page once, first excerpt first.
        /** @var array<string, Citation> $citations */
        $citations = [];
        foreach ($citationItems as $citation) {
            $url = is_array($citation) ? EvidenceUrl::sanitize($citation['url'] ?? null) : null;
            if ($url === null || isset($citations[$url])) {
                continue;
            }
            $citations[$url] = $this->citation($url, ValyuSupport::string($citation['title'] ?? null) ?? $pages[$url]['title'] ?? null, ValyuSupport::string($citation['excerpt'] ?? null));
        }
        if ($citations === []) {
            foreach ($pages as $url => $page) {
                if ($page['cited']) {
                    $citations[$url] = $this->citation($url, $page['title'], null);
                }
            }
        }

        $completedAt = ValyuSupport::timestamp($data['completed_at'] ?? null) ?? CarbonImmutable::now();
        $result = ResearchResult::make(
            contentFormat: ContentFormat::Markdown,
            content: $content,
            requestedProfile: $request->requestedProfile->id,
            provider: $request->profile->provider,
            profile: $request->profile->id,
            provenance: new ResultProvenance(
                resultKind: $request->profile->resultKind,
                retrievalMethods: $request->profile->retrievalMethods,
                corpora: $request->profile->corpora,
                observedAt: $completedAt,
            ),
            citations: collect(array_values($citations)),
            completedAt: $completedAt,
            usage: ValyuSupport::usage(data_get($data, 'usage.charged_usd')),
            providerMeta: (object) [
                'specstream:research' => array_filter([
                    'report_depth' => $this->depth($request),
                    'title' => ValyuSupport::string($report['title'] ?? null),
                    'searches' => is_int(data_get($data, 'usage.searches')) ? data_get($data, 'usage.searches') : null,
                    'pages_read' => is_int(data_get($data, 'usage.pages_read')) ? data_get($data, 'usage.pages_read') : null,
                    'execution' => 'background',
                    'resumability' => 'durable_provider_task',
                ], static fn (mixed $value): bool => $value !== null),
            ],
            searchResults: collect(array_keys($pages))->map(static fn (string $url): SearchResult => new SearchResult(url: $url, title: $pages[$url]['title'])),
        );

        $reportId = is_string($data['id'] ?? null) ? $data['id'] : '';

        return TerminalRedaction::guard($result, [(string) $request->profile->credential, $reportId], $this->invalidResponse());
    }

    private function citation(string $url, ?string $title, ?string $excerpt): Citation
    {
        return Citation::make(
            derivation: CitationDerivation::ProviderReported,
            source: new Source(kind: SourceKind::WebPage, url: $url, title: $title),
            excerpt: $excerpt,
        );
    }

    /**
     * A failed report names SpecStream's error code and message, e.g.
     * internal_error / ModelError. Both are reduced to safe, bounded text.
     *
     * @param  array<array-key, mixed>  $data
     */
    private function reportFailure(array $data): DriverException
    {
        $code = data_get($data, 'error.code');
        $code = is_string($code) && preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $code) === 1 ? $code : 'unknown';
        $message = data_get($data, 'error.message');
        $message = is_string($message) ? trim((string) preg_replace('/[^A-Za-z0-9 _.,:;()\'-]+/', ' ', mb_substr($message, 0, 200))) : '';

        return new DriverException(
            'specstream_research.failed',
            'SpecStream could not complete the research report ('.$code.($message === '' ? '' : ': '.$message).').',
            false,
            usage: ValyuSupport::usage(data_get($data, 'usage.charged_usd')),
        );
    }

    private function http(DriverRequest|RecoveryRequest $request): PendingRequest
    {
        $remaining = $this->remainingSeconds($request);

        return Http::withToken((string) $request->profile->credential)
            ->acceptJson()
            ->asJson()
            ->withOptions(['allow_redirects' => false])
            ->connectTimeout(min(self::CONNECT_TIMEOUT_SECONDS, $remaining))
            ->timeout(min(self::REQUEST_TIMEOUT_SECONDS, $remaining));
    }

    private function waitBeforePolling(DriverRequest $request): void
    {
        $remaining = $this->remainingSeconds($request);
        Sleep::for(min(self::POLL_INTERVAL_SECONDS, $remaining))->seconds();
        $this->remainingSeconds($request);
    }

    /** A cancelled report is not charged; the original failure stays authoritative. */
    private function cancelBestEffort(DriverRequest $request, string $reportId): void
    {
        try {
            $response = Http::withToken((string) $request->profile->credential)
                ->acceptJson()
                ->withOptions(['allow_redirects' => false])
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::CANCELLATION_TIMEOUT_SECONDS)
                ->post(self::ENDPOINT.'/'.rawurlencode($reportId).'/cancel');
            $request->captureResponse($response, Operation::Cancel);
        } catch (ConnectionException) {
            $request->captureNoResponse(Operation::Cancel);
        } catch (Throwable) {
            // The original terminal error remains authoritative.
        }
    }

    private function remainingSeconds(DriverRequest|RecoveryRequest $request): float
    {
        $seconds = CarbonImmutable::now()->diffInMilliseconds($request->deadline, false) / 1000;
        if ($seconds < 0.001) {
            throw new DriverException('specstream_research.deadline_exceeded', 'SpecStream did not complete the research report before the research deadline.', false);
        }

        return $seconds;
    }

    private function httpFailure(Response $response): DriverException
    {
        return match (true) {
            $response->status() === 401 => new DriverException('specstream_research.authentication', 'SpecStream rejected the configured credential.', false),
            $response->status() === 402 => new DriverException('specstream_research.insufficient_credit', 'The SpecStream account balance cannot pay for the research report.', false),
            $response->status() === 403 => new DriverException('specstream_research.authorization', 'SpecStream denied this request.', false),
            $response->status() === 404 => new DriverException('specstream_research.report_missing', 'SpecStream has no research report with this id on the account.', false),
            $response->status() === 409 => new DriverException('specstream_research.idempotency_conflict', 'SpecStream saw this idempotency key with another request body.', false),
            in_array($response->status(), [429, 503], true) => new DriverException('specstream_research.rate_limited', 'SpecStream is rate limiting this account or is busy.', false),
            $response->serverError() => new DriverException('specstream_research.unavailable', 'SpecStream Research is temporarily unavailable.', false),
            default => new DriverException('specstream_research.invalid_request', 'SpecStream rejected this research request.', false),
        };
    }

    private function invalidResponse(): DriverException
    {
        return new DriverException('specstream_research.invalid_response', 'SpecStream returned an invalid research report response.', false);
    }
}
