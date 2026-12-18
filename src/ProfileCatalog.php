<?php

declare(strict_types=1);

namespace Jkudish\LaravelAiLibrarium;

use Brick\Math\BigDecimal;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Validation\Factory as ValidationFactory;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Jkudish\LaravelAiLibrarium\Drivers\Cloro\CloroDriver;
use Jkudish\LaravelAiLibrarium\Drivers\LaravelAi\LaravelAiDriver;
use Jkudish\LaravelAiLibrarium\Drivers\Parallel\ParallelResearchDriver;
use Jkudish\LaravelAiLibrarium\Drivers\SpecStream\SpecStreamResearchDriver;
use Jkudish\LaravelAiLibrarium\Drivers\SpecStream\SpecStreamSearchDriver;
use Jkudish\LaravelAiLibrarium\Drivers\Valyu\ValyuResearchDriver;
use Jkudish\LaravelAiLibrarium\Profiles\Enums\GroundingPolicy;
use Jkudish\LaravelAiLibrarium\Profiles\Enums\ObservationMode;
use Jkudish\LaravelAiLibrarium\Responses\Enums\Corpus;
use Jkudish\LaravelAiLibrarium\Responses\Enums\ResultKind;
use Jkudish\LaravelAiLibrarium\Responses\Enums\RetrievalMethod;
use Jkudish\LaravelAiPricing\ValueObjects\ModelIdentity;
use Jkudish\LaravelAiPricing\ValueObjects\Usage;

final class ProfileCatalog
{
    /**
     * Profile IDs the package once shipped and has since retired. A retired ID
     * stays reserved: callers that still select it, and applications whose
     * published configuration still defines it, receive this reason instead of
     * an unknown-Profile error or a request to a withdrawn provider endpoint.
     *
     * @var array<string, string>
     */
    private const array RETIRED = [
        'searchapi-perplexity' => 'Profile is retired: SearchAPI deprecated its perplexity engine (observed 2026-10-09) and offers no replacement.',
    ];

    /**
     * The last validated catalog and the configuration it was built from: the
     * Librarium configuration and the Profiles it resolves to, which come from
     * the bundled bindings (and their `services` credentials) when no Profiles
     * are configured. Validation is a pure function of both, and the catalog
     * is a container singleton, so lookups reuse it until either changes.
     *
     * @var array{configuration: array{mixed, mixed}, items: array<string, ProfileAvailability>}|null
     */
    private ?array $validated = null;

    public function __construct(
        private readonly ConfigRepository $config,
        private readonly ValidationFactory $validator,
        private readonly ProfileOptionValidator $optionValidator,
    ) {}

    /** @return Collection<string, ProfileAvailability> */
    public function all(): Collection
    {
        if ($this->config->has('librarium.profiles')) {
            $configured = $this->config->get('librarium.profiles');
        } else {
            /** @var array{profiles: array<string, array<string, mixed>>} $bindings */
            $bindings = require __DIR__.'/Profiles/bindings.php';
            $configured = $bindings['profiles'];
        }
        $configuration = [$this->config->get('librarium'), $configured];
        if ($this->validated === null || $this->validated['configuration'] !== $configuration) {
            $this->validated = ['configuration' => $configuration, 'items' => $this->validate($configured)];
        }

        return collect($this->validated['items']);
    }

    /** @return array<string, ProfileAvailability> */
    private function validate(mixed $configured): array
    {
        if (! is_array($configured)) {
            throw ValidationException::withMessages(['profiles' => 'The profiles configuration must be an array.']);
        }

        $items = [];
        foreach ($configured as $id => $value) {
            if (! is_string($id) || ! is_array($value)) {
                throw ValidationException::withMessages(['profiles' => 'Every Profile must have a string ID and array configuration.']);
            }

            $this->validator->make(
                ['id' => $id],
                ['id' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9][a-z0-9._-]*$/']],
            )->validate();

            $configuration = $this->associativeArray($value, "profiles.{$id}");
            $profile = $this->profile($id, $configuration);
            $items[$id] = new ProfileAvailability(
                $profile,
                $this->reasons(
                    profile: $profile,
                    requiresCredential: array_key_exists('credential', $configuration),
                ),
            );
        }

        return $items;
    }

    public function find(string $id): ?ProfileAvailability
    {
        return $this->all()->get($id);
    }

    /** @param array<string, mixed> $value */
    public function profile(string $id, array $value): Profile
    {
        $this->validator->make(['profile' => $value], [
            'profile' => ['array:driver,provider,model,result_kind,grounding,observation,corpora,retrieval_methods,prompt,enabled,options,allow_provider_routing,credential,pricing'],
            'profile.driver' => ['required', 'string', 'min:1'],
            'profile.provider' => ['required', 'string', 'min:1'],
            'profile.model' => ['nullable', 'string', 'min:1'],
            'profile.result_kind' => ['required', Rule::enum(ResultKind::class)],
            'profile.grounding' => ['required', Rule::enum(GroundingPolicy::class)],
            'profile.observation' => ['required', Rule::enum(ObservationMode::class)],
            'profile.corpora' => ['present', 'array', 'list'],
            'profile.corpora.*' => [Rule::enum(Corpus::class)],
            'profile.retrieval_methods' => ['present', 'array', 'list'],
            'profile.retrieval_methods.*' => [Rule::enum(RetrievalMethod::class)],
            'profile.prompt' => ['required', 'string', 'regex:/\{\{ query \}\}/'],
            'profile.enabled' => ['sometimes', 'boolean'],
            'profile.options' => ['sometimes', 'array'],
            'profile.allow_provider_routing' => ['sometimes', 'boolean'],
            'profile.credential' => ['nullable', 'string', 'min:1'],
            'profile.pricing' => ['nullable', 'array:provider,model,usage,conservative'],
            'profile.pricing.provider' => ['required_with:profile.pricing', 'string', 'min:1'],
            'profile.pricing.model' => ['required_with:profile.pricing', 'string', 'min:1'],
            'profile.pricing.usage' => ['required_with:profile.pricing', 'array', 'min:1'],
            'profile.pricing.conservative' => ['required_with:profile.pricing', 'boolean'],
        ])->validate();

        $driver = $this->string($value, 'driver');
        $provider = $this->string($value, 'provider');
        $model = $this->nullableString($value, 'model');
        $resultKind = $this->string($value, 'result_kind');
        $grounding = $this->string($value, 'grounding');
        $observation = $this->string($value, 'observation');
        $corpora = $this->stringList(data_get($value, 'corpora'), 'corpora');
        $retrievalMethods = $this->stringList(data_get($value, 'retrieval_methods'), 'retrieval_methods');
        $prompt = $this->string($value, 'prompt');
        $enabled = data_get($value, 'enabled', true);
        $options = $this->associativeArray(data_get($value, 'options', []), 'options');
        $allowProviderRouting = data_get($value, 'allow_provider_routing', false);
        $credential = $this->nullableString($value, 'credential');
        $pricing = data_get($value, 'pricing');

        if (! is_bool($enabled)) {
            throw ValidationException::withMessages(['enabled' => 'The enabled value must be true or false.']);
        }

        if (! is_bool($allowProviderRouting)) {
            throw ValidationException::withMessages(['allow_provider_routing' => 'The allow provider routing value must be true or false.']);
        }

        $pricingIdentity = null;
        $pricingUsage = null;
        $pricingUsageConservative = false;

        if ($pricing !== null) {
            $pricing = $this->associativeArray($pricing, 'pricing');
            $pricingIdentity = new ModelIdentity(
                $this->pricingIdentityComponent($pricing, 'provider'),
                $this->pricingIdentityComponent($pricing, 'model'),
            );
            $usage = $this->associativeArray(data_get($pricing, 'usage'), 'pricing.usage');

            foreach ($usage as $unit => $quantity) {
                if (preg_match('/^[a-z][a-z0-9]*(?:_[a-z0-9]+)*$/D', $unit) !== 1
                    || (is_int($quantity)
                        ? $quantity < 0
                        : (! is_string($quantity) || preg_match('/^(?:0|[1-9]\\d*)(?:\\.\\d{1,18})?$/D', $quantity) !== 1))) {
                    throw ValidationException::withMessages([
                        'pricing.usage' => 'Usage must contain snake-case units with non-negative integer or decimal-string quantities.',
                    ]);
                }
            }

            if (isset($usage['credits']) && is_a($driver, CloroDriver::class, true)) {
                $stateCredits = CloroDriver::stateTargetingCredits($pricingIdentity->model, $options);
                $usage['credits'] = (string) BigDecimal::of($usage['credits'])->plus($stateCredits);
            }
            $pricingUsage = new Usage($usage);
            $pricingUsageConservative = data_get($pricing, 'conservative') === true;
        }

        $resultKindValue = ResultKind::from($resultKind);
        $groundingPolicy = GroundingPolicy::from($grounding);
        $observationMode = ObservationMode::from($observation);
        $corpusValues = collect($corpora)->map(fn (string $corpus): Corpus => Corpus::from($corpus));
        $retrievalMethodValues = collect($retrievalMethods)->map(fn (string $method): RetrievalMethod => RetrievalMethod::from($method));

        if ($driver === LaravelAiDriver::class
            && $groundingPolicy === GroundingPolicy::Optional
            && data_get($options, 'web_search', true) === false) {
            $resultKindValue = ResultKind::ModelAnswer;
            $groundingPolicy = GroundingPolicy::None;
            $corpusValues = collect($this->emptyCorpora());
            $retrievalMethodValues = $this->modelOnlyRetrievalMethods();
        }

        $surfaceSemantics = $resultKindValue === ResultKind::SurfaceObservation
            || $retrievalMethodValues->containsStrict(RetrievalMethod::SurfaceCollector)
            || $observationMode === ObservationMode::SurfaceSnapshot;
        if ($surfaceSemantics && ($resultKindValue !== ResultKind::SurfaceObservation
            || $observationMode !== ObservationMode::SurfaceSnapshot
            || $retrievalMethodValues->count() !== 1
            || ! $retrievalMethodValues->containsStrict(RetrievalMethod::SurfaceCollector))) {
            throw ValidationException::withMessages([
                'profile' => 'Surface Profiles must use surface_observation, surface_snapshot, and only surface_collector retrieval.',
            ]);
        }

        return new Profile(
            id: $id,
            driver: $driver,
            provider: $provider,
            model: $model,
            resultKind: $resultKindValue,
            grounding: $groundingPolicy,
            observation: $observationMode,
            corpora: $corpusValues,
            retrievalMethods: $retrievalMethodValues,
            prompt: $prompt,
            enabled: $enabled,
            options: $options,
            allowProviderRouting: $allowProviderRouting,
            credential: $credential,
            pricingIdentity: $pricingIdentity,
            pricingUsage: $pricingUsage,
            pricingUsageConservative: $pricingUsageConservative,
        );
    }

    /** @return list<string> */
    public function reasons(Profile $profile, bool $requiresCredential): array
    {
        $reasons = [];

        if (array_key_exists($profile->id, self::RETIRED)) {
            $reasons[] = self::RETIRED[$profile->id];
        }

        if (! $profile->enabled) {
            $reasons[] = 'Profile is disabled.';
        }

        if ($requiresCredential && blank($profile->credential)) {
            $reasons[] = 'Credential is not configured.';
        }

        if ($requiresCredential
            && is_string($profile->credential)
            && preg_match('/[\x00-\x1F\x7F]/', $profile->credential) === 1) {
            $reasons[] = 'Credential contains invalid control characters.';
        }

        if ($profile->driver === LaravelAiDriver::class
            && $profile->grounding === GroundingPolicy::Required
            && data_get($profile->options, 'web_search', true) === false) {
            $reasons[] = 'Required-grounding Profiles must enable web search.';
        }

        if ($profile->driver === LaravelAiDriver::class
            && $profile->provider === 'openrouter'
            && data_get($profile->options, 'web_search', true) !== false
            && ! array_key_exists('search_engine', $profile->options)) {
            $reasons[] = 'OpenRouter web search requires an explicit search_engine option.';
        }

        if ($profile->driver === LaravelAiDriver::class
            && $profile->provider !== 'openrouter'
            && array_key_exists('search_engine', $profile->options)) {
            $reasons[] = 'The search_engine option is supported only by OpenRouter Profiles.';
        }

        $target = $this->pricedResearchTarget($profile);
        if ($target !== null && $profile->pricingIdentity !== null && $profile->pricingIdentity->key() !== $target) {
            $reasons[] = "The pricing identity must be [{$target}] to quote the configured research target.";
        }

        $reasons = [...$reasons, ...$this->optionValidator->errors($profile->driver, $profile->options)];

        return $reasons;
    }

    /** Parallel processors, Valyu modes and SpecStream speeds and depths each have their own published price and pricing identity. */
    private function pricedResearchTarget(Profile $profile): ?string
    {
        if ($profile->driver === SpecStreamSearchDriver::class) {
            return "{$profile->provider}:".(data_get($profile->options, 'speed') === 'fast' ? 'search-fast' : 'search');
        }
        $target = match ($profile->driver) {
            ParallelResearchDriver::class => $profile->model,
            ValyuResearchDriver::class => data_get($profile->options, 'mode', 'standard'),
            SpecStreamResearchDriver::class => data_get($profile->options, 'report_depth', 'standard'),
            default => null,
        };

        return is_string($target) ? "{$profile->provider}:research-{$target}" : null;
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

    /** @param array<string, mixed> $value */
    private function string(array $value, string $key): string
    {
        $item = data_get($value, $key);
        if (! is_string($item)) {
            throw ValidationException::withMessages([$key => 'The value must be a string.']);
        }

        return $item;
    }

    /** @param array<string, mixed> $value */
    private function nullableString(array $value, string $key): ?string
    {
        $item = data_get($value, $key);
        if ($item === null) {
            return null;
        }

        if (! is_string($item)) {
            throw ValidationException::withMessages([$key => 'The value must be a string.']);
        }

        return $item;
    }

    /** @param array<string, mixed> $value */
    private function pricingIdentityComponent(array $value, string $key): string
    {
        $component = $this->string($value, $key);

        if ($component !== trim($component) || preg_match('/[\x00-\x1F\x7F]/', $component) === 1) {
            throw ValidationException::withMessages([
                "pricing.{$key}" => 'Pricing identity values must be trimmed and contain no control characters.',
            ]);
        }

        return $component;
    }

    /** @return list<string> */
    private function stringList(mixed $value, string $path): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw ValidationException::withMessages([$path => 'The value must be a list.']);
        }

        $strings = [];
        foreach ($value as $item) {
            if (! is_string($item)) {
                throw ValidationException::withMessages([$path => 'Every value must be a string.']);
            }
            $strings[] = $item;
        }

        return $strings;
    }

    /** @return array<string, mixed> */
    private function associativeArray(mixed $value, string $path): array
    {
        if (! is_array($value)) {
            throw ValidationException::withMessages([$path => 'The value must be an array.']);
        }

        $result = [];
        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                throw ValidationException::withMessages([$path => 'Every key must be a string.']);
            }
            $result[$key] = $item;
        }

        return $result;
    }
}
