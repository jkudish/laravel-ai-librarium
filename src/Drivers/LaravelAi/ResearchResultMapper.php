<?php

declare(strict_types=1);

namespace Jkudish\LaravelAiLibrarium\Drivers\LaravelAi;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Jkudish\LaravelAiLibrarium\Drivers\EvidenceUrl;
use Jkudish\LaravelAiLibrarium\Execution\DriverRequest;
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
use Jkudish\LaravelAiLibrarium\Responses\Usage;
use Jkudish\LaravelAiPricing\Adapters\LaravelAiProviderCostExtractor;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Step;
use Laravel\Ai\Responses\Data\UrlCitation;
use stdClass;

/** @internal */
final readonly class ResearchResultMapper
{
    /** The Usage contract's largest count (the JSON-safe integer maximum). */
    private const int MAX_SAFE_INTEGER = 9_007_199_254_740_991;

    public function map(
        AgentResponse $response,
        DriverRequest|RecoveryRequest $request,
        bool $usesWebSearch = true,
        ?CarbonImmutable $completedAt = null,
        ?Usage $usage = null,
        bool $citationByteOffsets = false,
    ): ResearchResult {
        $text = data_get($response, 'text');
        $provider = data_get($response, 'meta.provider');
        $model = data_get($response, 'meta.model');
        $anthropic = $request->profile->provider === 'anthropic';
        $citations = $anthropic ? $this->anthropicCitations($response) : $this->citations($response, $citationByteOffsets);
        $isGrounded = $usesWebSearch && $citations->isNotEmpty();
        $completedAt ??= CarbonImmutable::now();

        return ResearchResult::make(
            contentFormat: ContentFormat::Markdown,
            content: is_string($text) ? $text : '',
            requestedProfile: $request->requestedProfile->id,
            provider: is_string($provider) && $provider !== '' ? $provider : $request->profile->provider,
            profile: $request->profile->id,
            provenance: new ResultProvenance(
                resultKind: $isGrounded ? $request->profile->resultKind : ResultKind::ModelAnswer,
                retrievalMethods: $isGrounded ? $request->profile->retrievalMethods : $this->modelOnlyRetrievalMethods(),
                corpora: $isGrounded ? $request->profile->corpora : collect($this->emptyCorpora()),
                observedAt: $completedAt,
            ),
            citations: $citations,
            completedAt: $completedAt,
            model: is_string($model) && $model !== '' ? $model : $request->profile->model,
            usage: $usage ?? $this->usage($response, $request->profile->provider ?? ''),
            providerMeta: $this->providerMeta($response),
            searchResults: $anthropic ? $this->anthropicSearchResults($response)
                : ($usesWebSearch && $request->profile->provider === 'openai' ? $this->openAiSearchResults($this->replayBlocks($response)->all()) : null),
        );
    }

    /** @return Collection<int, array<string, mixed>> */
    private function replayBlocks(AgentResponse $response): Collection
    {
        return $response->steps->flatMap(static fn (Step $step): array => $step->replayBlocks)->values();
    }

    /** @return Collection<int, Citation> */
    private function anthropicCitations(AgentResponse $response): Collection
    {
        $citations = [];
        foreach ($this->replayBlocks($response) as $block) {
            if (($block['type'] ?? null) !== 'text' || ! is_array($block['citations'] ?? null)) {
                continue;
            }
            foreach ($block['citations'] as $item) {
                if (! is_array($item) || ($item['type'] ?? null) !== 'web_search_result_location'
                    || ($url = EvidenceUrl::sanitize($item['url'] ?? null)) === null) {
                    continue;
                }
                $citations[] = Citation::make(
                    derivation: CitationDerivation::ProviderReported,
                    source: new Source(kind: SourceKind::WebPage, url: $url, title: is_string($item['title'] ?? null) ? $item['title'] : null),
                );
            }
        }

        return collect($citations)->uniqueStrict(static fn (Citation $item): ?string => $item->source->url)->values();
    }

    /** @return Collection<int, SearchResult>|null */
    private function anthropicSearchResults(AgentResponse $response): ?Collection
    {
        $results = [];
        $reported = false;
        foreach ($this->replayBlocks($response) as $block) {
            $items = null;
            if (($block['type'] ?? null) === 'web_search_tool_result') {
                // The SDK exposes search_results; Anthropic also uses content
                // for the result list. Error objects are not an empty search.
                $items = $block['search_results'] ?? $block['content'] ?? null;
            } elseif (($block['type'] ?? null) === 'web_fetch_tool_result'
                && data_get($block, 'content.type') === 'web_fetch_result') {
                $items = [$block['content']];
            }
            if (! is_array($items) || ! array_is_list($items)) {
                continue;
            }
            $reported = true;
            foreach ($items as $item) {
                if (! is_array($item) || ($url = EvidenceUrl::sanitize($item['url'] ?? null)) === null) {
                    continue;
                }
                $title = $item['title'] ?? data_get($item, 'content.title');
                $results[] = new SearchResult(url: $url, title: is_string($title) ? $title : null);
            }
        }

        return $reported ? collect($results) : null;
    }

    /**
     * @param  array<int, array<array-key, mixed>>  $output  SDK replay blocks or raw Responses output records.
     * @return Collection<int, SearchResult>|null
     */
    public function openAiSearchResults(array $output): ?Collection
    {
        $results = [];
        $reported = false;
        foreach ($output as $item) {
            $sources = data_get($item, 'action.sources');
            if (($item['type'] ?? null) !== 'web_search_call' || ! is_array($sources) || ! array_is_list($sources)) {
                continue;
            }
            $reported = true;
            foreach ($sources as $source) {
                if (is_array($source) && ($url = EvidenceUrl::sanitize($source['url'] ?? null)) !== null) {
                    $results[] = new SearchResult(url: $url, title: is_string($source['title'] ?? null) ? $source['title'] : null);
                }
            }
        }

        return $reported ? collect($results)->uniqueStrict('url')->values() : null;
    }

    /** @return array<int, Corpus> */
    private function emptyCorpora(): array
    {
        return [];
    }

    /** @return Collection<int, RetrievalMethod> */
    private function modelOnlyRetrievalMethods(): Collection
    {
        return collect($this->modelOnlyRetrievalMethodValues());
    }

    /** @return list<RetrievalMethod> */
    private function modelOnlyRetrievalMethodValues(): array
    {
        return [RetrievalMethod::ModelOnly];
    }

    /** @return Collection<int, Citation> */
    private function citations(AgentResponse $response, bool $byteOffsets): Collection
    {
        $steps = data_get($response, 'steps');
        $steps = $steps instanceof Collection ? $steps : collect();

        $citations = $steps->flatMap(function (mixed $step): array {
            if (! $step instanceof Step) {
                return [];
            }

            $items = data_get($step, 'meta.citations');

            return $items instanceof Collection ? $items->all() : [];
        });

        if ($steps->isEmpty()) {
            $items = data_get($response, 'meta.citations');
            $citations = $items instanceof Collection ? $items : collect();
        }

        return $citations
            ->map(function (mixed $citation) use ($byteOffsets): ?Citation {
                if (! $citation instanceof UrlCitation || ($url = EvidenceUrl::sanitize(data_get($citation, 'url'))) === null) {
                    return null;
                }
                $title = data_get($citation, 'title');

                return Citation::make(
                    derivation: CitationDerivation::ProviderReported,
                    source: new Source(
                        kind: SourceKind::WebPage,
                        url: $url,
                        title: is_string($title) && $title !== '' ? $title : null,
                    ),
                    locator: $this->locator($citation, $byteOffsets),
                );
            })
            ->filter(static fn (?Citation $citation): bool => $citation !== null)
            ->uniqueStrict(static fn (Citation $citation): ?string => $citation->source->url)
            ->values();
    }

    /**
     * The citation locator names the unit the provider actually reported.
     * The OpenAI-compatible surfaces (OpenAI, OpenRouter, xAI) document
     * character positions, so they keep the "characters:" label; Google's
     * Interactions API documents start_index and end_index as byte offsets
     * with an exclusive end, so those citations are labeled "bytes:" with
     * the provider's numbers reported exactly as measured rather than
     * converted through an undocumented reference frame.
     */
    private function locator(UrlCitation $citation, bool $byteOffsets): ?string
    {
        $start = data_get($citation, 'startIndex');
        $end = data_get($citation, 'endIndex');

        if (! is_int($start) && ! is_int($end)) {
            return null;
        }

        return ($byteOffsets ? 'bytes:' : 'characters:').(is_int($start) ? $start : '?').'-'.(is_int($end) ? $end : '?');
    }

    private function usage(AgentResponse $response, string $provider): Usage
    {
        // The pricing adapter owns OpenRouter's usage.cost -> USD mapping and
        // all-step completeness. It sums decimal amounts, never token quotes
        // or the aggregate response on top of its steps. Do not round a charge
        // to fit the interchange contract's maximum 18 fractional digits.
        $cost = (new LaravelAiProviderCostExtractor)->extract($response, $provider);
        $actualCost = $cost === null ? null : (string) $cost->amount;
        if ($actualCost !== null) {
            if (str_contains($actualCost, '.')) {
                $actualCost = rtrim(rtrim($actualCost, '0'), '.');
            }
            if (preg_match('/^(?:0|[1-9]\d*)(?:\.\d{1,18})?$/', $actualCost) !== 1) {
                $actualCost = null;
            }
        }

        // Anthropic's raw input count is already exclusive. The SDK adds
        // cache partitions, defaults missing input to zero and coerces JSON
        // numeric strings, so its normalized totals cannot prove metering.
        [$prompt, $cacheWrite, $cacheRead] = $provider === 'anthropic'
            ? [$this->anthropicCount($response, 'input_tokens'), $this->anthropicCount($response, 'cache_creation_input_tokens'), $this->anthropicCount($response, 'cache_read_input_tokens')]
            : $this->inputPartitions($response);

        return new Usage(
            promptTokens: $prompt,
            completionTokens: $provider === 'anthropic' ? $this->anthropicCount($response, 'output_tokens') : $this->completionTokens($response),
            cacheWriteInputTokens: $cacheWrite,
            cacheReadInputTokens: $cacheRead,
            reasoningTokens: $provider === 'anthropic' ? $this->anthropicCount($response, 'output_tokens_details.thinking_tokens') : $this->integer($response, 'reasoningTokens'),
            serverToolSearchRequests: $this->serverToolSearchRequests($response),
            toolUseTokens: $this->toolUseTokens($response),
            actualCost: $actualCost,
            currency: $actualCost !== null ? $cost->currency : null,
        );
    }

    /** Every step must explicitly report a nonnegative JSON integer. */
    private function anthropicCount(AgentResponse $response, string $path): ?int
    {
        $rawResponses = $this->rawResponses($response);
        if ($rawResponses === []) {
            return null;
        }
        $total = 0;
        foreach ($rawResponses as $raw) {
            $count = data_get($raw->json(), 'usage.'.$path);
            // The interchange contract requires a JSON-safe integer sum.
            if (! is_int($count) || $count < 0 || $count > 9_007_199_254_740_991 - $total) {
                return null;
            }
            $total += $count;
        }

        return $total;
    }

    /**
     * laravel/ai 1.0 reports inputTokens as a total that always includes the
     * cached and cache-written partitions, so the interchange contract's
     * exclusive prompt count is derived by subtracting them. When that
     * subtraction would go negative, the provider's own usage report is
     * internally inconsistent (its cache partitions claim more input tokens
     * than its inclusive input total contains), so the input side fails
     * closed: every input-side partition is reported as unknown rather than
     * fabricating a partition split that would price tokens the provider
     * never accounted for.
     *
     * The same check runs per step before the SDK's aggregate is trusted,
     * because the SDK folds every step's usage into one total: one step
     * reporting input 10 with cached 30 plus one step reporting input 100
     * with no caching folds to a consistent-looking input 110 with cached
     * 30, and the aggregate check alone would price 30 cached tokens the
     * inconsistent step cannot account for. Any step whose own cache
     * partitions exceed its own inclusive input total makes the whole input
     * side unknown, and its cache partitions are never published from the
     * aggregate either. A zero or positive remainder partitions normally,
     * and the output side is always reported as measured.
     *
     * @return array{0: ?int, 1: ?int, 2: ?int}
     */
    private function inputPartitions(AgentResponse $response): array
    {
        if ($response->steps->isNotEmpty()) {
            foreach ($response->steps as $step) {
                if ($step->usage->uncachedInputTokens() < 0) {
                    return [null, null, null];
                }
            }
        }

        $input = $this->integer($response, 'inputTokens');
        $read = $this->integer($response, 'cacheReadInputTokens');
        $write = $this->integer($response, 'cacheWriteInputTokens');

        if ($input === null) {
            return [null, $write, $read];
        }

        if ($input - ($read ?? 0) - ($write ?? 0) < 0) {
            return [null, null, null];
        }

        return [$input - ($read ?? 0) - ($write ?? 0), $write, $read];
    }

    /**
     * laravel/ai 1.0 renamed completionTokens to outputTokens; the count
     * itself kept its semantics and includes reasoning tokens.
     */
    private function completionTokens(AgentResponse $response): ?int
    {
        return $this->integer($response, 'outputTokens');
    }

    /**
     * The SDK usage value object carries only token metrics, so the engine's
     * search request count is read from the raw provider responses —
     * current usage.server_tool_use_details.web_search_requests, with
     * compatibility for legacy usage.server_tool_use.web_search_requests —
     * and summed across steps the way the SDK sums tokens. When both fields
     * are present on one response, only the current field is used. A Gemini
     * Interactions body reports its Google Search grounding queries in
     * usage.grounding_tool_count instead; see googleSearchQueries().
     *
     * The count is an all-or-nothing measurement: every expected step must
     * carry a raw provider response reporting a nonnegative integer count.
     * A malformed present current field is never masked by a valid legacy
     * field. A missing raw response, a missing or malformed count on any
     * step, or a sum that cannot be represented exactly makes the metric
     * unavailable, because a partial sum would silently understate a billed
     * quantity. An explicit zero on every step stays zero.
     */
    private function serverToolSearchRequests(AgentResponse $response): ?int
    {
        $rawResponses = $this->rawResponses($response);

        if ($rawResponses === []) {
            return null;
        }

        $total = 0;

        foreach ($rawResponses as $raw) {
            $json = $raw->json();
            $usage = is_array($json) ? ($json['usage'] ?? null) : null;

            if (! is_array($usage)) {
                return null;
            }

            $value = null;
            if (array_key_exists('grounding_tool_count', $usage)) {
                $value = self::googleSearchQueries($usage['grounding_tool_count']);
            } elseif (array_key_exists('server_tool_use_details', $usage)) {
                $details = $usage['server_tool_use_details'];

                if (! is_array($details)) {
                    return null;
                }

                if (array_key_exists('web_search_requests', $details)) {
                    $value = $details['web_search_requests'];
                } else {
                    $value = data_get($usage, 'server_tool_use.web_search_requests');
                }
            } else {
                $value = data_get($usage, 'server_tool_use.web_search_requests');
            }

            if (! is_int($value) || $value < 0) {
                return null;
            }

            if ($value > self::MAX_SAFE_INTEGER - $total) {
                return null;
            }

            $total += $value;
        }

        return $total;
    }

    /**
     * Google Search grounding queries from a Gemini Interactions
     * usage.grounding_tool_count list of {type, count} entries
     * (ai.google.dev/api/interactions-api). Google bills Gemini 3 grounding
     * per executed search query (ai.google.dev/gemini-api/docs/pricing), so
     * only google_search entries count; google_maps and retrieval entries
     * are other tools and add nothing. Live responses also carry
     * search_query_count beside count. Either one is accepted, and when both
     * are present they must agree, because a disagreement leaves the billed
     * query count unknown.
     *
     * Like every metered count here, the result is all-or-nothing: a value
     * that is not a list, an entry without a string type, a google_search
     * entry without a nonnegative integer count (a present null is
     * malformed, not absent), or a sum above the Usage contract's
     * 9,007,199,254,740,991 maximum returns null rather than a partial count. An
     * empty list, or one without google_search entries, is a reported zero.
     */
    public static function googleSearchQueries(mixed $counts): ?int
    {
        if (! is_array($counts) || ! array_is_list($counts)) {
            return null;
        }

        $total = 0;

        foreach ($counts as $entry) {
            if (! is_array($entry) || ! is_string($entry['type'] ?? null)) {
                return null;
            }

            if ($entry['type'] !== 'google_search') {
                continue;
            }

            $reported = array_values(array_intersect_key($entry, ['count' => true, 'search_query_count' => true]));
            $value = $reported[0] ?? null;

            if (! is_int($value) || $value < 0 || (array_key_exists(1, $reported) && $reported[1] !== $value) || $value > self::MAX_SAFE_INTEGER - $total) {
                return null;
            }

            $total += $value;
        }

        return $total;
    }

    /**
     * Gemini's Interactions API reports usage.total_tool_use_tokens — "the
     * number of tokens present in tool-use prompt(s)" — which laravel/ai 1.0
     * drops when it parses usage into its token value object, so the count is
     * read from the raw provider responses and summed across steps the way
     * the SDK sums tokens.
     *
     * The count stays an unpriced audit detail and is never added to the
     * priced input partitions. Google's own example arithmetic proves the
     * field is not additive to the reported totals — the Interactions
     * reference's function-calling example reports input 100, output 25,
     * thought 0, tool_use 50, and total 125 (ai.google.dev/api/interactions-api)
     * — but the reference does not state verbatim that the tool-use tokens
     * sit inside total_input_tokens, and the pricing page bills tool tokens
     * by category rather than uniformly: Grounding with Google Search
     * retrieved context "is not charged as input tokens", while URL-context
     * and File-search retrieved tokens are charged as input per model
     * pricing (ai.google.dev/gemini-api/docs/pricing). No independently
     * verified charge covers the whole field, so it is never used to price
     * anything; the priced partitions derive only from the provider's own
     * inclusive input and cache totals. OpenAI-compatible bodies do not
     * report the field, so it stays null for them.
     *
     * Like the search count, this is an all-or-nothing measurement: every
     * expected step must carry a raw provider response reporting a
     * nonnegative integer count for the metric to be reported at all. A
     * missing raw response or a malformed count makes the audit count
     * unknown, because a partial sum would silently understate the reported
     * quantity. An explicit zero on every step stays zero.
     */
    private function toolUseTokens(AgentResponse $response): ?int
    {
        $rawResponses = $this->rawResponses($response);

        if ($rawResponses === []) {
            return null;
        }

        $total = 0;

        foreach ($rawResponses as $raw) {
            $json = $raw->json();
            $value = is_array($json) ? data_get($json, 'usage.total_tool_use_tokens') : null;

            if (! is_int($value) || $value < 0) {
                return null;
            }

            if ($value > PHP_INT_MAX - $total) {
                return null;
            }

            $total += $value;
        }

        return $total;
    }

    private function integer(AgentResponse $response, string $metric): ?int
    {
        $value = data_get($response, 'usage.'.$metric);

        if (! is_int($value)) {
            return null;
        }

        return $value !== 0 || $this->reported($response, $metric) ? $value : null;
    }

    private function reported(AgentResponse $response, string $metric): bool
    {
        // The SDK 1.0 Gemini gateway talks to the Interactions API, whose raw
        // body reports usage.total_* names, so those are the only evidence
        // paths for a zero report; the OpenAI-compatible paths cover the
        // OpenAI, OpenRouter, and Anthropic gateway bodies.
        $paths = match ($metric) {
            'inputTokens' => ['usage.input_tokens', 'usage.prompt_tokens', 'usage.total_input_tokens'],
            'outputTokens' => ['usage.output_tokens', 'usage.completion_tokens', 'usage.total_output_tokens'],
            'cacheWriteInputTokens' => ['usage.input_tokens_details.cache_write_tokens', 'usage.prompt_tokens_details.cache_write_tokens', 'usage.cache_creation_input_tokens'],
            'cacheReadInputTokens' => ['usage.input_tokens_details.cached_tokens', 'usage.prompt_tokens_details.cached_tokens', 'usage.cache_read_input_tokens', 'usage.total_cached_tokens'],
            'reasoningTokens' => ['usage.output_tokens_details.reasoning_tokens', 'usage.completion_tokens_details.reasoning_tokens', 'usage.total_thought_tokens'],
            default => [],
        };

        foreach ($this->rawResponses($response) as $raw) {
            $json = $raw->json();
            if (! is_array($json)) {
                continue;
            }

            foreach ($paths as $path) {
                if (data_get($json, $path) !== null) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Expected raw provider responses for metering. When the response has
     * steps, every step is expected to carry a raw response; one that is
     * missing means the provider payload for that step cannot be inspected,
     * so no list is returned at all rather than quietly dropping the step.
     *
     * @return list<Response>
     */
    private function rawResponses(AgentResponse $response): array
    {
        if ($response->steps->isNotEmpty()) {
            $rawResponses = [];

            foreach ($response->steps as $step) {
                if (! $step->raw instanceof Response) {
                    return [];
                }

                $rawResponses[] = $step->raw;
            }

            return $rawResponses;
        }

        return $response->raw instanceof Response ? [$response->raw] : [];
    }

    private function providerMeta(AgentResponse $response): ?stdClass
    {
        $invocationId = data_get($response, 'invocationId');
        $steps = data_get($response, 'steps');
        if (! is_string($invocationId) || $invocationId === '') {
            return null;
        }

        return (object) [
            'invocation_id' => $invocationId,
            'step_count' => $steps instanceof Collection ? $steps->count() : 0,
        ];
    }
}
