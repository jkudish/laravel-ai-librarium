<?php

declare(strict_types=1);

namespace Jkudish\LaravelAiLibrarium\Drivers\Keenable;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Jkudish\LaravelAiLibrarium\Collection\Enums\Operation;
use Jkudish\LaravelAiLibrarium\Contracts\DefinesSpendingBound;
use Jkudish\LaravelAiLibrarium\Contracts\Driver;
use Jkudish\LaravelAiLibrarium\Drivers\EvidenceUrl;
use Jkudish\LaravelAiLibrarium\Drivers\TerminalRedaction;
use Jkudish\LaravelAiLibrarium\Exceptions\DriverException;
use Jkudish\LaravelAiLibrarium\Execution\DriverRequest;
use Jkudish\LaravelAiLibrarium\Responses\Citation;
use Jkudish\LaravelAiLibrarium\Responses\Enums\CitationDerivation;
use Jkudish\LaravelAiLibrarium\Responses\Enums\ContentFormat;
use Jkudish\LaravelAiLibrarium\Responses\Enums\SourceKind;
use Jkudish\LaravelAiLibrarium\Responses\ResearchResult;
use Jkudish\LaravelAiLibrarium\Responses\ResultProvenance;
use Jkudish\LaravelAiLibrarium\Responses\Source;
use Jkudish\LaravelAiLibrarium\Responses\Usage;
use Jkudish\LaravelAiLibrarium\SpendingBound;
use Jkudish\LaravelAiPricing\ValueObjects\ModelIdentity;
use Jkudish\LaravelAiPricing\ValueObjects\Usage as PricingUsage;

/**
 * Runs one Keenable Search (GET /v1/search) against Keenable's own index.
 *
 * Cards (pages Keenable writes itself, whose URLs expire after a day) are
 * turned off so every citation is a real page. Keenable's `description` is
 * always empty, so excerpts come from `snippet`. Each response reports its
 * cost in `usage.credits`; one credit is $0.004.
 *
 * @see https://docs.keenable.ai/api-reference/search
 */
final readonly class KeenableSearchDriver implements DefinesSpendingBound, Driver
{
    private const string URL = 'https://api.keenable.ai/v1/search';

    private const float CONNECT_TIMEOUT_SECONDS = 5.0;

    private const int REQUEST_TIMEOUT_SECONDS = 60;

    private const int MAX_RESULTS = 10;

    private const int SNIPPET_MAX_LENGTH = 500;

    private const int MAX_BODY_BYTES = 4_000_000;

    private const int MAX_STRING_BYTES = 2_000;

    /** @return array<string, mixed> */
    public static function profileOptionRules(): array
    {
        return [];
    }

    public function run(DriverRequest $request): ResearchResult
    {
        $this->preflight($request);
        $response = $this->send($request);

        if ($response->failed() || $response->redirect()) {
            throw $this->httpFailure($response);
        }
        if (strlen($response->body()) > self::MAX_BODY_BYTES) {
            throw $this->invalidResponse();
        }
        $json = $response->json();
        if (! is_array($json) || array_is_list($json) || ! is_array($json['results'] ?? null) || ! array_is_list($json['results'])) {
            throw $this->invalidResponse();
        }

        return TerminalRedaction::guard($this->result($request, $json['results'], data_get($json, 'usage.credits'), $json['mode'] ?? null), [(string) $request->profile->credential], $this->invalidResponse());
    }

    public function spendingBound(DriverRequest $request): SpendingBound
    {
        return SpendingBound::billableQuantities(new ModelIdentity('keenable', 'search'), new PricingUsage(['requests' => 1]));
    }

    private function preflight(DriverRequest $request): void
    {
        $profile = $request->profile;
        $credential = $profile->credential;
        if ($profile->id !== 'keenable-search' || $profile->provider !== 'keenable') {
            throw new DriverException('keenable.unsupported_profile', 'The requested Keenable Profile is not supported.', false);
        }
        if (! is_string($credential) || trim($credential) === '' || preg_match('/[\x00-\x20\x7f]/', $credential) === 1) {
            throw new DriverException('keenable.authentication', 'The Keenable provider is not configured.', false);
        }
        if ($profile->options !== [] || trim($request->prompt) === '') {
            throw new DriverException('keenable.invalid_request', 'The Keenable query or options are invalid.', false);
        }
    }

    private function send(DriverRequest $request): Response
    {
        $remaining = CarbonImmutable::now()->diffInMilliseconds($request->deadline, false) / 1000;
        if ($remaining <= 0) {
            throw new DriverException('keenable.deadline_exceeded', 'Keenable did not respond before the research deadline.');
        }

        try {
            $response = Http::withHeaders(['X-API-Key' => (string) $request->profile->credential])
                ->acceptJson()
                ->withOptions(['allow_redirects' => false])
                ->connectTimeout(min(self::CONNECT_TIMEOUT_SECONDS, $remaining))
                ->timeout(min(self::REQUEST_TIMEOUT_SECONDS, $remaining))
                ->get(self::URL, [
                    'query' => $request->prompt,
                    'max_results' => self::MAX_RESULTS,
                    'snippet_max_length' => self::SNIPPET_MAX_LENGTH,
                    'disable_cards' => 'true',
                ]);
        } catch (ConnectionException) {
            $request->captureNoResponse(Operation::Inline);
            if (CarbonImmutable::now()->greaterThanOrEqualTo($request->deadline)) {
                throw new DriverException('keenable.deadline_exceeded', 'Keenable did not respond before the research deadline.');
            }

            throw new DriverException('keenable.connection', 'Keenable could not be reached.');
        }
        $request->captureResponse($response, Operation::Inline);

        return $response;
    }

    /** @param list<mixed> $items */
    private function result(DriverRequest $request, array $items, mixed $credits, mixed $mode): ResearchResult
    {
        $parts = [];
        $citations = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $url = EvidenceUrl::sanitize($item['url'] ?? null);
            if ($url === null || isset($citations[$url])) {
                continue;
            }
            $title = $this->str($item['title'] ?? null) ?? $url;
            $snippet = $this->str($item['snippet'] ?? null);
            $publishedAt = $this->timestamp($item['published_at'] ?? null);
            $rank = count($citations) + 1;
            $lines = ['### '.$rank.'. ['.$this->markdown(str_replace(["\r", "\n"], ' ', $title)).']('.str_replace(['\\', '(', ')'], ['%5C', '%28', '%29'], $url).')'];
            if ($snippet !== null) {
                $lines[] = $this->markdown($snippet);
            }
            $parts[] = implode("\n", $lines);
            $citations[$url] = Citation::make(
                derivation: CitationDerivation::ProviderReported,
                source: new Source(kind: SourceKind::WebPage, url: $url, title: $title, publishedAt: $publishedAt),
                excerpt: $snippet,
            );
        }
        $now = CarbonImmutable::now();

        return ResearchResult::make(
            contentFormat: ContentFormat::Markdown,
            content: $parts === [] ? 'No results found.' : implode("\n\n", $parts),
            requestedProfile: $request->requestedProfile->id,
            provider: $request->profile->provider,
            profile: $request->profile->id,
            provenance: new ResultProvenance(
                resultKind: $request->profile->resultKind,
                retrievalMethods: $request->profile->retrievalMethods,
                corpora: $request->profile->corpora,
                observedAt: $now,
            ),
            citations: collect(array_values($citations)),
            completedAt: $now,
            usage: $this->usage($credits),
            providerMeta: (object) ['result_count' => count($citations), 'mode' => $this->str($mode)],
        );
    }

    /** Keenable's reported cost: credits times $0.004 (4 / 1000), as an exact decimal. */
    private function usage(mixed $credits): ?Usage
    {
        if (is_int($credits) && $credits >= 0) {
            [$whole, $fraction] = [(string) $credits, ''];
        } elseif (is_float($credits) && is_finite($credits) && $credits >= 0 && $credits < 1_000_000) {
            [$whole, $fraction] = explode('.', sprintf('%.6F', $credits));
            $fraction = rtrim($fraction, '0');
        } else {
            return null;
        }
        $scale = strlen($fraction) + 3;
        $digits = str_pad((string) (((int) ($whole.$fraction)) * 4), $scale + 1, '0', STR_PAD_LEFT);
        $cost = rtrim(rtrim(substr($digits, 0, -$scale).'.'.substr($digits, -$scale), '0'), '.');

        return new Usage(actualCost: $cost, currency: 'USD');
    }

    private function httpFailure(Response $response): DriverException
    {
        return match (true) {
            $response->status() === 401 => new DriverException('keenable.authentication', 'Keenable rejected the configured API key.', false),
            $response->status() === 402 => new DriverException('keenable.insufficient_credits', 'The Keenable account is out of credits.', false),
            $response->status() === 403 => new DriverException('keenable.authorization', 'Keenable denied this request.', false),
            $response->status() === 429 => new DriverException('keenable.rate_limited', 'Keenable rate limited this request.'),
            $response->serverError() => new DriverException('keenable.unavailable', 'Keenable is temporarily unavailable.'),
            default => new DriverException('keenable.invalid_request', 'Keenable rejected this request.', false),
        };
    }

    private function timestamp(mixed $value): ?CarbonImmutable
    {
        $value = $this->str($value);
        if ($value === null) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function str(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_strcut(trim($value), 0, self::MAX_STRING_BYTES) : null;
    }

    private function markdown(string $value): string
    {
        $escaped = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return str_replace(
            ['\\', '`', '*', '_', '{', '}', '[', ']', '(', ')', '#', '+', '-', '.', '!', '|', '~', '=', '^', '$'],
            ['\\\\', '\\`', '\\*', '\\_', '\\{', '\\}', '\\[', '\\]', '\\(', '\\)', '\\#', '\\+', '\\-', '\\.', '\\!', '\\|', '\\~', '\\=', '\\^', '\\$'],
            $escaped,
        );
    }

    private function invalidResponse(): DriverException
    {
        return new DriverException('keenable.invalid_response', 'Keenable returned a malformed response.');
    }
}
