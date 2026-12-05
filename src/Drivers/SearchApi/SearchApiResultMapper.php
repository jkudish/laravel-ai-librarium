<?php

declare(strict_types=1);

namespace Jkudish\LaravelAiLibrarium\Drivers\SearchApi;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Jkudish\LaravelAiLibrarium\Execution\DriverRequest;
use Jkudish\LaravelAiLibrarium\Profiles\Enums\ObservationMode;
use Jkudish\LaravelAiLibrarium\Responses\Citation;
use Jkudish\LaravelAiLibrarium\Responses\Enums\CitationDerivation;
use Jkudish\LaravelAiLibrarium\Responses\Enums\ContentFormat;
use Jkudish\LaravelAiLibrarium\Responses\Enums\SourceKind;
use Jkudish\LaravelAiLibrarium\Responses\ResearchResult;
use Jkudish\LaravelAiLibrarium\Responses\ResultProvenance;
use Jkudish\LaravelAiLibrarium\Responses\Source;
use stdClass;

/**
 * Normalizes SearchAPI responses into terminal {@see ResearchResult} values.
 *
 * The mapper only reads documented answer fields. It never retains the raw
 * response, and it maps citations from provider facts alone.
 *
 * @internal
 *
 * @phpstan-type CitationCandidate array{url: mixed, title?: mixed, snippet?: mixed, reference?: string|null, publisher?: mixed}
 */
final readonly class SearchApiResultMapper
{
    /** The longest Copilot list item checked for a repeated lead. */
    private const int MAX_REPEATED_LEAD_LINE_BYTES = 4096;

    /**
     * Normalize the one-call Google search response into Markdown plus
     * provider-reported citations.
     *
     * @param  array<array-key, mixed>  $data
     * @return array{content: string, citations: Collection<int, Citation>}
     */
    public function normalizeGoogle(array $data): array
    {
        /** @var list<CitationCandidate> $candidates */
        $candidates = [];

        $organicResults = $this->records(data_get($data, 'organic_results'));
        $organic = $this->renderOrganic($organicResults, $candidates);

        $sections = array_values(array_filter([
            $this->renderAiOverview(data_get($data, 'ai_overview'), $candidates),
            $this->renderLinkedSection('Top Stories', data_get($data, 'top_stories'), $candidates,
                fn (array $item): string => $this->joinMeta([$this->str($item['source'] ?? null), $this->str($item['date'] ?? null)])),
            $this->renderLinkedSection('Discussions & Forums', data_get($data, 'discussions_and_forums'), $candidates,
                fn (array $item): string => $this->joinMeta([$this->str($item['source'] ?? null), $this->str($item['date'] ?? null), $this->str($item['posts'] ?? null)])),
            $this->renderLinkedSection('Inline Videos', data_get($data, 'inline_videos'), $candidates,
                fn (array $item): string => $this->joinMeta([$this->str($item['source'] ?? null), $this->str($item['channel'] ?? null) ?? $this->str($item['author'] ?? null), $this->str($item['date'] ?? null), $this->str($item['length'] ?? null)])),
            $this->renderKnowledgeGraph(data_get($data, 'knowledge_graph'), $candidates),
        ], static fn (string $section): bool => $section !== ''));

        if ($sections === []) {
            $content = $organic;
        } elseif ($organicResults === []) {
            $content = implode("\n\n", $sections);
        } else {
            $content = $organic."\n".implode("\n\n", $sections);
        }

        return [
            'content' => $content,
            'citations' => $this->citations($candidates, CitationDerivation::ProviderReported),
        ];
    }

    /**
     * Normalize a SearchAPI consumer-surface answer. Markdown is preferred when
     * complete; typed text blocks provide a deterministic fallback. Organic or
     * local SERP sections are never consulted.
     *
     * @param  array<array-key, mixed>  $data
     * @param  string|null  $surface  the SearchAPI engine, such as `bing_copilot`
     * @return array{content: string, citations: Collection<int, Citation>, model: ?string}
     */
    public function normalizeSurface(array $data, ?string $surface = null): array
    {
        $markdown = $this->usableMarkdown(data_get($data, 'markdown'));
        $content = $markdown ?? $this->renderSurfaceBlocks(data_get($data, 'text_blocks'));
        $content = $surface === 'bing_copilot' ? $this->withoutRepeatedListLeads($content) : $content;

        return [
            'content' => $content,
            'citations' => $this->citations($this->referenceCandidates(data_get($data, 'reference_links'), $surface === 'google_ai_mode'), CitationDerivation::CollectorExtracted),
            'model' => $this->str(data_get($data, 'response_metadata.model')),
        ];
    }

    /**
     * Normalize a Google AI Overview, inline in a google response or loaded
     * by page_token. Its reference links are Google redirects; see
     * {@see self::overviewCandidates()}.
     *
     * @param  array<array-key, mixed>  $data
     * @param  array<string, string>  $resolved  destination URLs by link_token, from the Google Resolve API
     * @return array{content: string, citations: Collection<int, Citation>}
     */
    public function normalizeOverview(array $data, array $resolved = []): array
    {
        $content = $this->usableMarkdown(data_get($data, 'markdown')) ?? $this->renderSurfaceBlocks(data_get($data, 'text_blocks'));

        return [
            'content' => $content,
            'citations' => $this->citations($this->overviewCandidates(data_get($data, 'reference_links'), $resolved), CitationDerivation::CollectorExtracted),
        ];
    }

    /**
     * The link_tokens of an overview's reference links that pure URL parsing
     * cannot turn into a page, in reference order.
     *
     * @param  array<array-key, mixed>  $data
     * @return list<string>
     */
    public function overviewLinkTokens(array $data): array
    {
        $tokens = [];
        foreach ($this->records(data_get($data, 'reference_links')) as $link) {
            $token = $this->str(data_get($link, 'link_token'));
            $raw = $this->str(data_get($link, 'link')) ?? $this->str(data_get($link, 'url'));
            if ($token !== null && $this->pageTarget(data_get($link, 'url'), $raw) === null) {
                $tokens[] = $token;
            }
        }

        return array_values(array_unique($tokens));
    }

    /** A resolved destination accepted as citation evidence, or null. */
    public function destinationUrl(mixed $value): ?string
    {
        return $this->evidenceUrl($value);
    }

    /**
     * Whether an overview block carries answer material at all, so an
     * unreadable overview is distinguished from a SERP without one.
     *
     * @param  array<array-key, mixed>  $data
     */
    public function hasOverviewPayload(array $data): bool
    {
        return $this->str(data_get($data, 'markdown')) !== null
            || $this->records(data_get($data, 'text_blocks')) !== []
            || $this->records(data_get($data, 'reference_links')) !== [];
    }

    /**
     * @param  Collection<int, Citation>  $citations
     */
    public function result(
        DriverRequest $request,
        string $content,
        Collection $citations,
        ?string $surface,
        ?string $model,
        ?stdClass $providerMeta,
    ): ResearchResult {
        $now = CarbonImmutable::now();

        return ResearchResult::make(
            contentFormat: ContentFormat::Markdown,
            content: $content,
            requestedProfile: $request->requestedProfile->id,
            provider: $request->profile->provider,
            profile: $request->profile->id,
            provenance: new ResultProvenance(
                resultKind: $request->profile->resultKind,
                retrievalMethods: $request->profile->retrievalMethods,
                corpora: $request->profile->corpora,
                observedAt: $now,
                collector: $surface === null ? null : 'searchapi',
                surface: $surface,
                observationMode: $surface === null ? null : ObservationMode::SurfaceSnapshot,
            ),
            citations: $citations,
            completedAt: $now,
            model: $model,
            providerMeta: $providerMeta,
        );
    }

    /**
     * @param  list<array<array-key, mixed>>  $results
     * @param  list<CitationCandidate>  $candidates
     */
    private function renderOrganic(array $results, array &$candidates): string
    {
        if ($results === []) {
            return 'No results found.';
        }

        $parts = [];
        foreach ($results as $result) {
            $link = $this->evidenceUrl(data_get($result, 'link'));
            if ($link === null) {
                continue;
            }

            $title = $this->str(data_get($result, 'title')) ?? 'Untitled';
            $parts[] = "### [{$title}]({$link})";
            $snippet = $this->str(data_get($result, 'snippet'));
            if ($snippet !== null) {
                $parts[] = $snippet;
            }
            $parts[] = '';
            $candidates[] = ['url' => $link, 'title' => data_get($result, 'title'), 'snippet' => data_get($result, 'snippet')];
        }

        return $parts === [] ? 'No results found.' : implode("\n", $parts);
    }

    /** @param list<CitationCandidate> $candidates */
    private function renderAiOverview(mixed $overview, array &$candidates): string
    {
        $record = $this->record($overview);
        if ($record === null) {
            return '';
        }

        $text = $this->usableMarkdown(data_get($record, 'markdown')) ?? $this->renderSurfaceBlocks(data_get($record, 'text_blocks'));
        if ($text === '') {
            return '';
        }

        foreach ($this->records(data_get($record, 'reference_links')) as $link) {
            $candidates[] = ['url' => data_get($link, 'link'), 'title' => data_get($link, 'title'), 'snippet' => data_get($link, 'snippet')];
        }

        return "## AI Overview\n\n{$text}";
    }

    /**
     * @param  list<CitationCandidate>  $candidates
     * @param  callable(array<array-key, mixed>): string  $describe
     */
    private function renderLinkedSection(string $heading, mixed $items, array &$candidates, callable $describe): string
    {
        $lines = [];
        foreach ($this->records($items) as $item) {
            $url = $this->evidenceUrl(data_get($item, 'link'));
            if ($url === null) {
                continue;
            }
            $title = $this->str(data_get($item, 'title')) ?? $this->str(data_get($item, 'name')) ?? 'Untitled';
            $suffix = $describe($item);
            $lines[] = "- [{$title}]({$url})".($suffix === '' ? '' : " — {$suffix}");
            $candidates[] = ['url' => $url, 'title' => data_get($item, 'title') ?? data_get($item, 'name'), 'snippet' => data_get($item, 'snippet')];
        }

        return $lines === [] ? '' : "## {$heading}\n\n".implode("\n", $lines);
    }

    /** @param list<CitationCandidate> $candidates */
    private function renderKnowledgeGraph(mixed $knowledgeGraph, array &$candidates): string
    {
        $record = $this->record($knowledgeGraph);
        if ($record === null) {
            return '';
        }

        $sources = [...$this->records(data_get($record, 'source')), ...$this->records(data_get($record, 'sources'))];

        return $this->renderLinkedSection('Knowledge Graph Sources', $sources, $candidates, static fn (): string => '');
    }

    /**
     * @param  list<CitationCandidate>  $candidates
     * @return Collection<int, Citation>
     */
    private function citations(array $candidates, CitationDerivation $derivation): Collection
    {
        $seen = [];
        $citations = [];
        foreach ($candidates as $candidate) {
            $url = $this->evidenceUrl($candidate['url'] ?? null);
            $reference = $candidate['reference'] ?? null;
            $key = $url."\n".$reference;
            if ($url === null || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $citations[] = Citation::make(
                derivation: $derivation,
                source: new Source(
                    kind: SourceKind::WebPage,
                    url: $url,
                    providerReference: $reference,
                    title: $this->str($candidate['title'] ?? null),
                    publisher: $this->str($candidate['publisher'] ?? null),
                ),
                excerpt: $this->str($candidate['snippet'] ?? null),
            );
        }

        return collect($citations);
    }

    /**
     * Surface reference links. With $redirectFallback (Google AI Mode), a
     * Google redirect is read like an AI Overview link instead of being
     * dropped: its url or q target, else the favicon's publisher origin.
     *
     * @return list<CitationCandidate>
     */
    private function referenceCandidates(mixed $links, bool $redirectFallback = false): array
    {
        $candidates = [];
        foreach ($this->records($links) as $link) {
            $url = data_get($link, 'url') ?? data_get($link, 'link') ?? data_get($link, 'href');
            $candidate = [
                'url' => $url,
                'title' => data_get($link, 'title') ?? data_get($link, 'name'),
                'snippet' => data_get($link, 'snippet') ?? data_get($link, 'description'),
            ];
            $raw = $this->str($url);
            if ($redirectFallback && $raw !== null && $this->evidenceUrl($raw) === null && $this->isNavigationHost((string) parse_url($raw, PHP_URL_HOST))) {
                $target = $this->redirectTarget($raw) ?? $this->faviconOrigin(data_get($link, 'favicon'));
                $candidate['url'] = $target;
                $candidate['reference'] = $this->providerReference($raw, $target);
            }
            $candidates[] = $candidate;
        }

        return $candidates;
    }

    /**
     * AI Overview reference links arrive as Google redirects
     * (google.com/goto?url=..., google.com/url?q=...). Resolution uses pure
     * URL parsing and never fetches:
     *
     * 1. a non-Google url or link is the page itself;
     * 2. a redirect whose url or q parameter is a non-Google http(s) URL
     *    resolves to that target;
     * 3. a redirect whose link_token the Google Resolve API resolved (see
     *    SearchApiLinkResolver) is that destination;
     * 4. otherwise (observed 2026-10: every goto url parameter is an opaque
     *    encrypted token) the publisher origin is read from the favicon URL's
     *    url parameter, a page-less origin citation.
     *
     * The raw Google link is kept as the Source provider reference when it
     * fits the interchange contract's 255 characters.
     *
     * @param  array<string, string>  $resolved  destination URLs by link_token
     * @return list<CitationCandidate>
     */
    private function overviewCandidates(mixed $links, array $resolved = []): array
    {
        $candidates = [];
        foreach ($this->records($links) as $link) {
            $raw = $this->str(data_get($link, 'link')) ?? $this->str(data_get($link, 'url'));
            $token = $this->str(data_get($link, 'link_token'));
            $target = $this->pageTarget(data_get($link, 'url'), $raw)
                ?? ($token === null ? null : $this->evidenceUrl($resolved[$token] ?? null))
                ?? $this->faviconOrigin(data_get($link, 'favicon'));
            $candidates[] = [
                'url' => $target,
                'title' => data_get($link, 'title'),
                'snippet' => data_get($link, 'snippet'),
                'publisher' => data_get($link, 'source'),
                'reference' => $this->providerReference($raw, $target),
            ];
        }

        return $candidates;
    }

    /** The page a reference link names without resolving: its own URL, or a readable redirect target. */
    private function pageTarget(mixed $url, ?string $raw): ?string
    {
        return $this->evidenceUrl($url) ?? $this->evidenceUrl($raw) ?? $this->redirectTarget($raw);
    }

    private function providerReference(?string $raw, ?string $target): ?string
    {
        return $raw !== null && $raw !== $target && strlen($raw) <= 255 && preg_match('/[\x00-\x1f\x7f\s]/', $raw) !== 1 ? $raw : null;
    }

    private function redirectTarget(?string $link): ?string
    {
        if ($link === null) {
            return null;
        }
        $parts = parse_url($link);
        if (! is_array($parts) || ! $this->isNavigationHost($parts['host'] ?? '') || ! isset($parts['query'])) {
            return null;
        }
        parse_str($parts['query'], $query);
        foreach (['url', 'q'] as $key) {
            $target = $this->evidenceUrl(is_string($query[$key] ?? null) ? $query[$key] : null);
            if ($target !== null) {
                return $target;
            }
        }

        return null;
    }

    private function faviconOrigin(mixed $favicon): ?string
    {
        if (! is_string($favicon)) {
            return null;
        }
        $query = parse_url($favicon, PHP_URL_QUERY);
        if (! is_string($query)) {
            return null;
        }
        parse_str($query, $parameters);
        $site = is_string($parameters['url'] ?? null) ? $parameters['url'] : null;
        $parts = $site === null ? false : parse_url($site);
        $scheme = is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';
        if (! is_array($parts) || ($parts['host'] ?? '') === '' || ! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        return $this->evidenceUrl($scheme.'://'.strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : ''));
    }

    private function usableMarkdown(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $markdown = trim($value);
        if ($markdown === '' || $this->hasControlCharacter($markdown) || ! $this->hasCompleteMarkdownLinks($markdown)) {
            return null;
        }

        return $markdown;
    }

    /**
     * SearchAPI's Bing Copilot parse repeats the lead of a list item, in both
     * `markdown` and `text_blocks`: "A. A [1](url)", "A A [1](url)" or
     * "A. A More detail [1](url)" (observed 2026-11-10 in 156 of 179 retained
     * Copilot answers, always in list items, never in another surface). Drop
     * the first copy of a Copilot list item's lead when the same text follows
     * it at once. The lead must hold a space and two words, contain no table
     * cell separator, and end where a word ends. Prose, headings, fenced code,
     * items over 4 KiB and every other line are returned verbatim.
     */
    private function withoutRepeatedListLeads(string $content): string
    {
        $lines = explode("\n", $content);
        $fenced = false;
        foreach ($lines as $index => $line) {
            if (preg_match('/^\s*(?:```|~~~)/', $line) === 1) {
                $fenced = ! $fenced;

                continue;
            }
            if ($fenced || preg_match('/^\s*(?:[-*+]|\d+[.)])\s+/', $line, $marker) !== 1) {
                continue;
            }
            $body = substr($line, strlen($marker[0]));
            $length = strlen($body);
            // Observed items are under 800 bytes; the scan is quadratic in a line's spaces.
            if ($length > self::MAX_REPEATED_LEAD_LINE_BYTES) {
                continue;
            }
            for ($space = strpos($body, ' '); $space !== false && 2 * $space <= $length; $space = strpos($body, ' ', $space + 1)) {
                $lead = substr($body, 0, $space);
                $lead = str_ends_with($lead, '.') ? substr($lead, 0, -1) : $lead;
                if ($lead === '' || substr_compare($body, $lead, $space + 1, strlen($lead)) !== 0) {
                    continue;
                }
                $rest = substr($body, $space + 1);
                if (preg_match('/^[\p{L}\p{M}\p{N}_\'’\-‑]/u', substr($rest, strlen($lead))) === 1
                    || ! str_contains($lead, ' ') || str_contains($lead, '|') || str_contains($lead, '│')
                    || preg_match_all('/[^\W\d_]{2,}/u', $lead) < 2) {
                    continue;
                }
                $lines[$index] = $marker[0].$rest;
                break;
            }
        }

        return implode("\n", $lines);
    }

    private function hasControlCharacter(string $value): bool
    {
        return preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value) === 1;
    }

    private function hasCompleteMarkdownLinks(string $markdown): bool
    {
        $length = strlen($markdown);
        for ($cursor = 0; $cursor < $length; $cursor++) {
            if ($markdown[$cursor] !== '[' || ($cursor > 0 && $markdown[$cursor - 1] === '\\')) {
                continue;
            }
            $labelEnd = strpos($markdown, '](', $cursor + 1);
            if ($labelEnd === false) {
                continue;
            }

            $depth = 1;
            $closed = false;
            for ($index = $labelEnd + 2; $index < $length; $index++) {
                if ($markdown[$index] === '\\') {
                    $index++;
                } elseif ($markdown[$index] === '(') {
                    $depth++;
                } elseif ($markdown[$index] === ')' && --$depth === 0) {
                    $closed = true;
                    $cursor = $index;
                    break;
                }
            }
            if (! $closed) {
                return false;
            }
        }

        return true;
    }

    private function renderSurfaceBlocks(mixed $blocks): string
    {
        return collect($this->records($blocks))
            ->map(fn (array $block): ?string => $this->renderSurfaceBlock($block))
            ->filter()
            ->implode("\n\n");
    }

    /** @param array<array-key, mixed> $block */
    private function renderSurfaceBlock(array $block): ?string
    {
        $answer = $this->str(data_get($block, 'answer'));
        $type = $this->str(data_get($block, 'type'));

        if ($type === 'header' && $answer !== null) {
            return "### {$answer}";
        }

        // Google AI Mode table blocks (product comparisons) carry only
        // headers and rows, no answer; Bing Copilot's also carry an answer.
        if ($type === 'table' && $answer === null) {
            return $this->renderTable(data_get($block, 'table.headers'), data_get($block, 'table.rows'));
        }

        if (in_array($type, ['unordered_list', 'ordered_list'], true)) {
            $items = collect($this->records(data_get($block, 'items')))
                ->map(fn (array $item): ?string => $this->renderSurfaceBlock($item))
                ->filter()
                ->values()
                ->map(fn (string $item, int $index): string => $type === 'ordered_list'
                    ? ($index + 1).". {$item}"
                    : "- {$item}")
                ->implode("\n");

            return $items === '' ? $answer : $items;
        }

        return $answer;
    }

    /** A Markdown table from a table block's headers and rows, or null when it has no cells. */
    private function renderTable(mixed $headers, mixed $rows): ?string
    {
        $line = fn (mixed $cells): ?string => is_array($cells) && array_is_list($cells) && $cells !== []
            ? '| '.implode(' | ', array_map(fn (mixed $cell): string => str_replace(['\\', '|', "\r\n", "\r", "\n"], ['\\\\', '\\|', ' ', ' ', ' '], $this->str($cell) ?? ''), $cells)).' |'
            : null;
        $head = $line($headers);
        $body = array_values(array_filter(array_map($line, is_array($rows) ? $rows : [])));
        if ($head === null && $body === []) {
            return null;
        }
        $separator = $head === null ? [] : ['|'.str_repeat(' --- |', count((array) $headers))];

        return implode("\n", [...($head === null ? [] : [$head]), ...$separator, ...$body]);
    }

    private function evidenceUrl(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) !== $value || $value === '') {
            return null;
        }

        $parts = parse_url($value);
        if ($parts === false || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $host = $parts['host'] ?? '';
        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || $this->isNavigationHost($host)) {
            return null;
        }

        return $value;
    }

    private function isNavigationHost(string $host): bool
    {
        $host = strtolower($host);

        return $host === 'searchapi.io'
            || str_ends_with($host, '.searchapi.io')
            || $host === 'googleusercontent.com'
            || str_ends_with($host, '.googleusercontent.com')
            || preg_match('/(^|\.)google\.[a-z.]+$/', $host) === 1;
    }

    /** @param list<?string> $values */
    private function joinMeta(array $values): string
    {
        return implode(' · ', array_filter($values, static fn (?string $value): bool => $value !== null && $value !== ''));
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function records(mixed $value): array
    {
        if (is_array($value) && array_is_list($value)) {
            return array_values(array_filter($value, static fn (mixed $item): bool => is_array($item)));
        }

        $record = $this->record($value);

        return $record === null ? [] : [$record];
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function record(mixed $value): ?array
    {
        return is_array($value) && ! array_is_list($value) ? $value : null;
    }

    private function str(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
