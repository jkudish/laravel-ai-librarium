<?php

declare(strict_types=1);

namespace Jkudish\LaravelAiLibrarium\Drivers\SpecStream;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Jkudish\LaravelAiLibrarium\Collection\Enums\Operation;
use Jkudish\LaravelAiLibrarium\Contracts\Driver;
use Jkudish\LaravelAiLibrarium\Drivers\EvidenceUrl;
use Jkudish\LaravelAiLibrarium\Drivers\TerminalRedaction;
use Jkudish\LaravelAiLibrarium\Drivers\UncitedAnswer;
use Jkudish\LaravelAiLibrarium\Drivers\Valyu\ValyuSupport;
use Jkudish\LaravelAiLibrarium\Exceptions\DriverException;
use Jkudish\LaravelAiLibrarium\Execution\DriverRequest;
use Jkudish\LaravelAiLibrarium\Profiles\Enums\GroundingPolicy;
use Jkudish\LaravelAiLibrarium\Profiles\Enums\ObservationMode;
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

/**
 * One synchronous SpecStream Search API call (POST /v1/web-search).
 *
 * With an answer, the pages SpecStream cites become citations and every page
 * it returned becomes search_results. Without one (always for speed=fast),
 * the result is search-only: every page is a citation and search_results is
 * omitted. price_usd is the exact reported cost.
 */
final readonly class SpecStreamSearchDriver implements Driver
{
    private const string ENDPOINT = 'https://api.specstream.ai/v1/web-search';

    private const float CONNECT_TIMEOUT_SECONDS = 3.0;

    private const float REQUEST_TIMEOUT_SECONDS = 30.0;

    /** SpecStream accepts queries of 1 to 2,000 characters. */
    private const int MAX_QUERY_CHARACTERS = 2000;

    /** @return array<string, mixed> */
    public static function profileOptionRules(): array
    {
        return [
            'speed' => ['sometimes', 'string', 'in:default,fast'],
        ];
    }

    public function run(DriverRequest $request): ResearchResult
    {
        $this->validateRequest($request);
        $response = $this->send($request);
        if (CarbonImmutable::now()->greaterThanOrEqualTo($request->deadline)) {
            throw new DriverException('specstream.deadline_exceeded', 'SpecStream did not respond before the research deadline.');
        }
        if ($response->status() !== 200) {
            throw $this->httpFailure($response);
        }

        $data = $response->json('data');
        $sources = is_array($data) ? ($data['sources'] ?? null) : null;
        if (! is_array($data) || array_is_list($data) || ! is_array($sources) || ! array_is_list($sources)) {
            throw $this->invalidResponse();
        }

        /** @var array<string, array{title: ?string, snippet: ?string, site: ?string, published: ?CarbonImmutable, cited: bool}> $pages */
        $pages = [];
        foreach ($sources as $source) {
            $url = is_array($source) ? EvidenceUrl::sanitize($source['url'] ?? null) : null;
            if ($url === null || isset($pages[$url])) {
                continue;
            }
            $pages[$url] = [
                'title' => ValyuSupport::string($source['title'] ?? null),
                'snippet' => ValyuSupport::string($source['snippet'] ?? null),
                'site' => ValyuSupport::string($source['site'] ?? null),
                'published' => ValyuSupport::timestamp($source['published'] ?? null),
                'cited' => ($source['cited'] ?? null) === true,
            ];
        }

        $answer = data_get($data, 'answer');
        $value = is_array($answer) ? ValyuSupport::string($answer['value'] ?? null) : null;
        $now = CarbonImmutable::now();
        $profile = $request->profile;

        if ($value !== null) {
            $cited = $this->answerSources($answer, $pages);
            $citations = $this->citations($cited, $pages);
            /** @var Collection<int, SearchResult> $searchResults */
            $searchResults = collect(array_keys($pages))->map(fn (string $url): SearchResult => new SearchResult(
                url: $url,
                title: $pages[$url]['title'],
                snippet: $pages[$url]['snippet'],
                publishedAt: $pages[$url]['published'],
            ));
            $content = $this->answerMarkdown($value, $cited, $pages);
            $provenance = UncitedAnswer::provenance($profile, $citations->isNotEmpty(), $now);
        } else {
            $citations = $this->citations(array_keys($pages), $pages);
            $searchResults = null;
            $content = $this->resultsMarkdown($pages);
            $provenance = new ResultProvenance(ResultKind::SearchResults, $profile->retrievalMethods, $profile->corpora, $now);
        }

        $result = ResearchResult::make(
            contentFormat: ContentFormat::Markdown,
            content: $content,
            requestedProfile: $request->requestedProfile->id,
            provider: $profile->provider,
            profile: $profile->id,
            provenance: $provenance,
            citations: $citations,
            completedAt: $now,
            usage: ValyuSupport::usage(data_get($data, 'price_usd')),
            providerMeta: (object) array_filter([
                'speed' => $this->speed($request),
                'kind' => ValyuSupport::providerReference(data_get($data, 'kind')),
                'result_count' => count($pages),
                'took_ms' => is_int(data_get($data, 'took_ms')) ? data_get($data, 'took_ms') : null,
            ], static fn (mixed $item): bool => $item !== null),
            searchResults: $searchResults,
        );

        return TerminalRedaction::guard($result, [(string) $profile->credential], $this->invalidResponse());
    }

    /**
     * The answer's own source list, else the pages marked cited, in order.
     *
     * @param  array<array-key, mixed>  $answer
     * @param  array<string, array{title: ?string, snippet: ?string, site: ?string, published: ?CarbonImmutable, cited: bool}>  $pages
     * @return list<string>
     */
    private function answerSources(array $answer, array $pages): array
    {
        $urls = [];
        $listed = $answer['sources'] ?? null;
        if (is_array($listed) && array_is_list($listed)) {
            foreach ($listed as $url) {
                $url = EvidenceUrl::sanitize($url);
                if ($url !== null) {
                    $urls[$url] = true;
                }
            }
        }
        if ($urls === []) {
            foreach ($pages as $url => $page) {
                if ($page['cited']) {
                    $urls[$url] = true;
                }
            }
        }

        return array_keys($urls);
    }

    /**
     * @param  list<string>  $urls
     * @param  array<string, array{title: ?string, snippet: ?string, site: ?string, published: ?CarbonImmutable, cited: bool}>  $pages
     * @return Collection<int, Citation>
     */
    private function citations(array $urls, array $pages): Collection
    {
        return collect($urls)->map(fn (string $url): Citation => Citation::make(
            derivation: CitationDerivation::ProviderReported,
            source: new Source(
                kind: SourceKind::WebPage,
                url: $url,
                title: $pages[$url]['title'] ?? null,
                publisher: $pages[$url]['site'] ?? null,
                publishedAt: $pages[$url]['published'] ?? null,
            ),
            excerpt: isset($pages[$url]['snippet']) ? mb_substr($pages[$url]['snippet'], 0, 500) : null,
        ))->values();
    }

    /**
     * @param  list<string>  $cited
     * @param  array<string, array{title: ?string, snippet: ?string, site: ?string, published: ?CarbonImmutable, cited: bool}>  $pages
     */
    private function answerMarkdown(string $value, array $cited, array $pages): string
    {
        $parts = ["## Answer\n", $this->markdownText($value)];
        if ($cited !== []) {
            $parts[] = "\n## Sources\n";
            foreach ($cited as $url) {
                $parts[] = '- ['.$this->markdownInline($pages[$url]['title'] ?? $url).']('.$this->markdownUrl($url).')';
            }
        }

        return implode("\n", $parts);
    }

    /** @param array<string, array{title: ?string, snippet: ?string, site: ?string, published: ?CarbonImmutable, cited: bool}> $pages */
    private function resultsMarkdown(array $pages): string
    {
        if ($pages === []) {
            return 'No results found.';
        }

        $parts = ["## Search Results\n"];
        foreach ($pages as $url => $page) {
            $parts[] = '### ['.$this->markdownInline($page['title'] ?? $url).']('.$this->markdownUrl($url).')';
            if ($page['snippet'] !== null) {
                $parts[] = $this->markdownText($page['snippet']);
            }
            $parts[] = '';
        }

        return rtrim(implode("\n", $parts));
    }

    private function validateRequest(DriverRequest $request): void
    {
        $profile = $request->profile;
        if ($profile->id !== 'specstream-search'
            || $profile->provider !== 'specstream'
            || $profile->model !== null
            || $profile->resultKind !== ResultKind::GroundedAnswer
            || $profile->grounding !== GroundingPolicy::Required
            || $profile->observation !== ObservationMode::ApiOutput
            || $profile->corpora->values()->all() !== [Corpus::Web]
            || $profile->retrievalMethods->values()->all() !== [RetrievalMethod::SearchEndpoint]
        ) {
            throw new DriverException('specstream.invalid_profile', 'The SpecStream Search Profile has incompatible provider or provenance semantics.', false);
        }

        $query = trim($request->prompt);
        if ($query === '' || mb_strlen($query) > self::MAX_QUERY_CHARACTERS
            || array_diff(array_keys($profile->options), ['speed']) !== []
            || ! in_array($profile->options['speed'] ?? 'default', ['default', 'fast'], true)) {
            throw new DriverException('specstream.invalid_request', 'The SpecStream Search query or options are invalid.', false);
        }
        if (blank($profile->credential)) {
            throw new DriverException('specstream.authentication', 'The SpecStream provider is not configured.', false);
        }

        $this->remainingSeconds($request);
    }

    private function speed(DriverRequest $request): string
    {
        return ($request->profile->options['speed'] ?? 'default') === 'fast' ? 'fast' : 'default';
    }

    private function send(DriverRequest $request): Response
    {
        $remaining = $this->remainingSeconds($request);

        try {
            $response = Http::withToken((string) $request->profile->credential)
                ->acceptJson()
                ->asJson()
                ->withOptions(['allow_redirects' => false])
                ->connectTimeout(min(self::CONNECT_TIMEOUT_SECONDS, $remaining))
                ->timeout(min(self::REQUEST_TIMEOUT_SECONDS, $remaining))
                ->post(self::ENDPOINT, ['q' => trim($request->prompt), 'speed' => $this->speed($request)]);
        } catch (ConnectionException) {
            $request->captureNoResponse(Operation::Inline);

            if (CarbonImmutable::now()->greaterThanOrEqualTo($request->deadline)) {
                throw new DriverException('specstream.deadline_exceeded', 'SpecStream did not respond before the research deadline.');
            }

            throw new DriverException('specstream.connection', 'SpecStream could not be reached.');
        }

        $request->captureResponse($response, Operation::Inline);

        return $response;
    }

    private function remainingSeconds(DriverRequest $request): float
    {
        $seconds = CarbonImmutable::now()->diffInMilliseconds($request->deadline, false) / 1000;
        if ($seconds < 0.001) {
            throw new DriverException('specstream.deadline_exceeded', 'The SpecStream request could not start before the research deadline.');
        }

        return $seconds;
    }

    private function httpFailure(Response $response): DriverException
    {
        return match (true) {
            $response->status() === 401 => new DriverException('specstream.authentication', 'SpecStream rejected the configured credential.', false),
            $response->status() === 402 => new DriverException('specstream.insufficient_credit', 'The SpecStream account balance cannot pay for this search.', false),
            $response->status() === 403 => new DriverException('specstream.authorization', 'SpecStream denied this request: the key lacks the spend scope or would exceed its spend cap.', false),
            $response->status() === 409 => new DriverException('specstream.idempotency_conflict', 'SpecStream already answered this idempotency key.', false),
            in_array($response->status(), [429, 503], true) => new DriverException('specstream.rate_limited', 'SpecStream is rate limiting this account or is busy.'),
            $response->serverError() => new DriverException('specstream.unavailable', 'SpecStream is temporarily unavailable.'),
            default => new DriverException('specstream.invalid_request', 'SpecStream rejected this request.', false),
        };
    }

    private function invalidResponse(): DriverException
    {
        return new DriverException('specstream.invalid_response', 'SpecStream returned a malformed search response.');
    }

    private function markdownInline(string $value): string
    {
        return $this->markdownText(str_replace(["\r", "\n"], ' ', $value));
    }

    private function markdownText(string $value): string
    {
        $escaped = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return str_replace(
            ['\\', '`', '*', '_', '{', '}', '[', ']', '(', ')', '#', '+', '-', '.', '!', '|', '~', '=', '^', '$'],
            ['\\\\', '\\`', '\\*', '\\_', '\\{', '\\}', '\\[', '\\]', '\\(', '\\)', '\\#', '\\+', '\\-', '\\.', '\\!', '\\|', '\\~', '\\=', '\\^', '\\$'],
            $escaped,
        );
    }

    private function markdownUrl(string $url): string
    {
        return str_replace(['\\', '(', ')'], ['%5C', '%28', '%29'], $url);
    }
}
