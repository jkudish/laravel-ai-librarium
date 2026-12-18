# Changelog

## Unreleased

- Add the `keenable-search` Profile (Keenable Search, `services.keenable.key`),
  the PHP binding for librarium-spec 1.4.0's `keenable` source. It returns up
  to 10 results from Keenable's own index with Cards turned off, excerpts
  `snippet`, and reports `usage.credits` at $0.004 a credit as the actual
  cost.
- Add the `specstream` research source (librarium-spec 1.4): quick is
  SpecStream's Search API (`speed: default | fast`, priced as
  `specstream:search` / `specstream:search-fast`), deep is a durable SpecStream
  research report (`report_depth: quick | standard | deep`, priced as
  `specstream:research-<depth>`) recoverable with `find()->refresh()`. A search
  with an answer keeps its cited pages as `citations` and every page as
  `search_results`; a search without one is search-only. Both report the price
  SpecStream charged as `cost.reported`. A failed report ends with
  `specstream_research.failed`, with SpecStream's error code as the diagnostic
  `provider_code` and the reported charge (`0`) as `cost.reported`.
- A driver failure may carry the provider's reported charge, which the Run keeps
  as that source's `cost.reported` instead of leaving it unknown.
- A grounded-answer search endpoint may now return a search-only result (no
  answer, its results as citations) without being rejected as outside its
  binding. Diagnostics read a provider code nested at `data.error.code`.
- Require `jkudish/librarium-spec` `^1.4` (release 1.4.0 must be published
  first). The SpecStream pricing identities need laravel-ai-pricing snapshot
  v22; until it is released they quote as unavailable unless configured in
  `ai-pricing.prices`.
- SearchAPI surfaces render a `table` text block that has no `answer` (Google
  AI Mode product comparisons since SearchAPI's December 2026 changelog) as a
  Markdown table from its `headers` and `rows`. Before, the text-block
  fallback dropped it, and the brands in the comparison with it.
- Add Cloro's Meta AI and Bing Search (librarium-spec 1.4): the Cloro-only
  `meta-ai` engine, with `priority: standard` or `live`, and the `bing`
  research source, Bing's organic results through one synchronous call
  pinned to US results.
- Results carry `search_queries` (spec 1.4) when the engine reports the web
  searches it ran: Meta AI usually, ChatGPT only for the share of answers that
  still include them. ChatGPT now also reports its read pages as
  `search_results` and cites only the sources it links, matching Librarium JS.
- Cloro engines accept a US `state` (ChatGPT, Gemini App, Bing AI Mode, Meta
  AI), matching Librarium JS.
- Queued Cloro tasks send `deliverWithinMinutes: 1440`, Cloro's 24-hour task
  lifetime, because a later refresh can still collect them until then. Cloro
  drops, without charging, a task it cannot finish by then
  (`cloro.task_dropped`).
- A prompt Bing AI Mode or Meta AI declines (422 `PROMPT_REFUSED`) fails with
  the non-retryable `cloro.prompt_refused` instead of a generic provider error.
- Bing AI Mode `sources` count as citations: since 11 December 2026 Cloro lists
  only the pages the answer cites there.
- A successful SerpBase response with `credits_charged: null`, which SerpBase
  sends when it has not confirmed the charge yet, now succeeds with unknown
  cost instead of failing as `serpbase.invalid_response`.
- Add the Cloro collector (librarium-spec 1.2): `chatgpt`, `gemini-app`,
  `google-ai-mode`, `google-ai-overview` and the new `bing-ai-mode` engine,
  each with `priority: standard` (a recoverable async task, default) or `live`
  (one synchronous call), plus `collector: cloro` on `google` for web and,
  through the spec's `by_collector` map, `vertical: news`. `country` is
  required. Results report `cost.reported: null`; Cloro's credits stay in the
  evidence, and `x-credits-charged` is now a kept evidence header. Entities,
  fan-out queries, shopping cards and ads stay evidence-only. A task refreshed
  after Cloro's 24-hour retention fails with the non-retryable
  `cloro.task_expired`.
- Engine `priority` now follows each collector's catalog `php_live` id instead
  of a DataForSEO-only `-live` suffix, and an engine collector is available
  whenever its catalog `php` id has a binding.
- Require `jkudish/librarium-spec` `^1.2`.
- Add Serply Google Search (`serply-search`, `services.serply.key`) as the
  `google` source's `collector: serply` (librarium-spec 1.4) and as a Profile.
  Web results only. It always sends `gl` (default `us`), deduplicates results by
  link, trims them to `num` (at most 10) and retries a 502 once.
- Keep Anthropic's rate-limit headers in captured evidence:
  `anthropic-ratelimit-{requests,tokens,input-tokens,output-tokens}-remaining`
  and `-reset`, so a consumer can wait for the reset of an exhausted limit
  instead of only `retry-after`. Anthropic's limit and other headers are still
  dropped.
- Add the opt-in `resolve_links` option to the SearchAPI AI Overview profile.
  It resolves reference links' `link_token`s to page URLs through SearchAPI's
  free Google Resolve API before the capture is redacted, within SearchAPI's
  120-a-minute and 5-at-a-time per-account limits, and captures each resolve
  exchange as a `retrieve` operation. Unresolved links keep their publisher
  origin, and resolve failures never fail the answer. Off by default: page-level
  AI Overview citations, and so their counts, change only for profiles that opt in.
- Keep Google AI Mode reference links that SearchAPI returns as Google
  redirects as their `url`/`q` target or publisher origin instead of dropping
  them. Other surfaces still drop Google links.
- Accept a complete, well-formed answer that cites nothing on every grounded
  profile, including `required` grounding and research reports, instead of
  failing it as `invalid_response` or `laravel_ai.ungrounded_response`. It is
  recorded honestly as uncited: `model_answer`, `model_only` retrieval, no
  corpora and zero citations, as optional grounding already was. This covers
  Brave Answers (a stream that finished with `stop` and had no `<citation>`
  tags; its `<usage>` cost is now read), Perplexity Agent (keeps its
  `search_results` and `usage.cost`), xAI Grok (a `completed` response with no
  annotations), Kagi FastGPT (no references), Laravel AI grounded profiles,
  OpenAI and Gemini Deep Research, Exa Research and Parallel Research.
  Truncated, errored or malformed responses stay rejected, and so does a
  report whose annotations are all unusable.
- Add `XaiGrokDriver::map()`, which maps one decoded xAI Responses body
  without sending anything, so a consumer can read a response it kept again
  with the installed reader, as it can with the Perplexity Agent and Brave
  Answers mappers.
- Stop discarding grounded Perplexity Agent answers over `search_results`
  metadata. Trim whitespace around result titles and snippets, which are page
  excerpts and often end mid-whitespace, and drop an uncited result whose URL
  fails evidence screening instead of failing the whole response. The dropped
  URL is never retained, and an answer that cites such a result still fails
  as `perplexity.invalid_response`.
- Stamp a Perplexity Agent result's `provenance.observed_at` when the
  response is read. Perplexity's whole-second `completed_at` can equal
  `created_at`, the moment the request arrived, so a consumer that compares
  the observation with its own dispatch time saw answers observed before they
  were requested. `completed_at` on the result still carries the provider's
  value.
- Drop the repeated lead that SearchAPI writes into Bing Copilot list items
  ("A. A [1](url)", "A A" or "A. A" plus more detail) in both `markdown` and
  `text_blocks`, so Copilot answers no longer double each bullet. Only
  Copilot list items outside fenced code change, and a repeat must be at
  least two words outside table cells; other surfaces and lines are
  unchanged.
- Require `jkudish/librarium-spec` `^1.1`.
- Add nullable typed `ResearchResult::$searchResults` with `SearchResult` value
  objects and spec-shaped `search_results` serialization/Run projection. Omit
  unknown retrieval sets, preserve empty lists and deduplicate exact URLs in
  provider order. Old serialized responses without the key remain unchanged.
- Retain ChatGPT scraper and Perplexity agent retrieval sets separately from
  citations. Fix Claude citations to use only text-block citation locations;
  retrieved/fetched pages no longer satisfy grounding by themselves.
- Retain OpenAI Responses web-search call sources for quick and background
  research, separate from URL-citation annotations, using native SDK provider
  options/replay blocks without patching the SDK. Missing sources stay unknown.
- Add opt-in, Live-only DataForSEO LLM Responses collectors for quick OpenAI,
  Claude, Perplexity Sonar Pro and grounded Gemini. Reuse the DataForSEO client,
  report total task charges once, and keep spending bounds unknown. Nothing
  enables these collectors by default.
- Accept the `live` function that DataForSEO LLM Scraper Live receipts have
  echoed since API 0.1.20261022; other task families are still rejected.

## 1.0.0 - 2026-10-27

First stable release.

- Research with `Librarium::research()` and `deep`, `only`, `skip`,
  `maxCost`, `options`, `run`, `queue` and `dryRun`. Read stored work with
  `Librarium::find()` and `Run::refresh()`; list sources with
  `Librarium::sources()`.
- Return immutable `librarium.run/1` Runs with per-source answers, citations,
  provider-reported costs, skips, notices and optional `summary_of`. The Run
  JSON, source catalog and fixtures come from
  [librarium-spec](https://github.com/jkudish/librarium-spec) and are shared
  with [Librarium for JavaScript](https://github.com/jkudish/librarium).
- Store every non-dry Run before provider calls, with redacted evidence and
  private diagnostics.
- Provide encrypted filesystem, opt-in query-builder database, cache with TTL
  and memory stores, custom store registration with `extendStore()` and shared
  `RunStoreContractTests`. Ship one publishable migration that never runs
  automatically; no Eloquent models.
- Restrict built-in files to local Laravel disks with the shared nonexpiring
  JS/PHP marker. Support process-local ArrayStore or standalone plain Redis 7+
  with atomic compare-and-set for cache storage. Reject unsupported,
  decorated, failover and cluster backends, and Redis connections with native
  command retries enabled; custom RunStores support other backends.
- Reject failed persistence before submission, retain late accepted handles,
  validate every request option, sanitize operational logs, preserve opaque
  JSON object/list shapes, reject encoded known-key reflections and redact them
  from evidence, and order arbitrary-precision timestamps with exact exclusive
  cursors. Forward quick OpenAI `effort` through the native Laravel AI SDK
  option.
- Queue research as one encrypted, one-attempt job. Save signed handles for
  every durable driver, including OpenAI and You.com research, DataForSEO
  standard engines and optional async collectors. Never resubmit paid work or
  fall back to another source automatically.
- Use the shared source catalog: 16 research sources, five named-only engines,
  source options and user-saved groups. Budget admission is greedy in catalog
  order; unpriced sources are skipped under a cap. Accepted work may still
  bill above it.
- Add Laravel HTTP Firecrawl search to core; optional browser collection lives
  in [laravel-ai-librarium-firecrawl](https://github.com/jkudish/laravel-ai-librarium-firecrawl).
- Add `librarium:research`, `librarium:show`, `librarium:sources`,
  `librarium:prune` and the `Tools\RunEvidence` agent tool. `librarium:research`
  prints progress and detaches on Ctrl-C at the next safe poll boundary; the
  signal handler never reenters Run storage while a read or commit holds its
  marker.
- Cache static instructions and tool definitions on direct Anthropic requests
  for five minutes, plus automatic conversation caching only for multi-step
  budgets. The no-search Claude driver bound reserves its context as
  `cache_write_input_tokens_5m`. Read Anthropic token partitions from every
  step's raw usage; missing, non-integer or unsafe counts stay unknown.
  OpenRouter `anthropic/*` models do not inherit caching under SDK 1.0.1.
- Add opt-in frozen Perplexity research templates
  (`PerplexityResearchConfiguration`, `research-{medium,high,deep}-2026-10-09`
  for GPT-6 Luna, GPT-6.1 Sol and Gemini 3.8 Flash; no Claude through
  Perplexity) and Exa research levels (`ExaResearchConfiguration`: `auto` with
  a native USD 1 cap, `ultra` with USD 5 and 3,000 seconds). Register one as a
  custom source binding; its frozen options identify it and any drift fails
  before HTTP. Perplexity templates have no proven spending bound.
- Support Exa's metered `ultra` effort with `max_duration_seconds` (300 to
  10,800, `ultra` only) and the `time_limit_reached` stop reason;
  `effort: max` is rejected.
- Prove the Parallel Research driver bound: one `processor_requests` unit
  under `parallel:research-{processor}`, with no pay-per-use add-ons.
- Require PHP 8.4+, Laravel 13.30+, Laravel AI SDK ^1.0.1 (excludes 1.0.0,
  affected by [GHSA-6qhr-3g93-pxhw](https://github.com/laravel/ai/security/advisories/GHSA-6qhr-3g93-pxhw)),
  and laravel-ai-pricing ^0.3.1 || ^0.4.1 with dated rate windows.
  Compatibility is checked on PHP 8.4 with the lowest and PHP 8.5 with the
  highest allowed dependencies.
