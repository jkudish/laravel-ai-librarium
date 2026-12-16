<?php

declare(strict_types=1);

namespace Jkudish\LaravelAiLibrarium;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Validation\ValidationException;
use Jkudish\LaravelAiLibrarium\Drivers\DataForSeo\DataForSeoCredential;

/**
 * @phpstan-type Mapping array{php: ?string, env?: string, requires?: array<string, string>, options?: array<string, mixed>}
 * @phpstan-type Variant array{php: ?string, env?: string, requires?: array<string, string>, options?: array<string, mixed>, by_collector?: array<string, Mapping>}
 * @phpstan-type Option array{type?: string, default?: mixed, values?: list<string>, items?: list<string>, variants?: array<string, Variant>}
 * @phpstan-type CatalogEntry array{id: string, name: string, kind: string, php_credential?: string, variants?: array<string, Variant>, options?: array<string, Option>, collectors?: array<string, Variant>}
 */
final class SourceCatalog
{
    /** @var array<string, Closure(string, array<string, mixed>): Profile> */
    private array $collectors = [];

    public function __construct(private readonly Repository $config, private readonly ProfileCatalog $profiles) {}

    /** @param Closure(string, array<string, mixed>): Profile $factory */
    public function extendCollector(string $name, Closure $factory): void
    {
        $this->collectors[$name] = $factory;
    }

    /** @return array<string, CatalogEntry> */
    public function entries(): array
    {
        /** @var array{sources: list<CatalogEntry>, engines: list<CatalogEntry>} $data */
        $data = Spec::read('sources.json');
        $entries = [];
        foreach ([...$data['sources'], ...$data['engines']] as $entry) {
            $entries[$entry['id']] = $entry;
        }
        $custom = $this->config->get('librarium.sources', []);
        if (is_array($custom)) {
            foreach ($custom as $name => $value) {
                if (is_string($name) && ! isset($entries[$name]) && is_array($value)) {
                    $entries[$name] = ['id' => $name, 'name' => $name, 'kind' => 'research', 'variants' => [], 'options' => []];
                }
            }
        }
        $customEngines = $this->config->get('librarium.engines.custom', []);
        if (is_array($customEngines)) {
            foreach ($customEngines as $name => $value) {
                if (is_string($name) && ! isset($entries[$name])) {
                    $entries[$name] = ['id' => $name, 'name' => $name, 'kind' => 'engine', 'collectors' => []];
                }
            }
        }

        return $entries;
    }

    /**
     * @param  array<string, array<string, mixed>>  $options
     * @return array<string, array{configured: bool, deep: bool, collector: bool, engine: bool}>
     */
    public function selectionCatalog(array $options = [], string $depth = 'quick'): array
    {
        $items = [];
        $bindings = $this->bindings();
        foreach ($this->entries() as $id => $entry) {
            $settings = $this->settings($id);
            $collector = $settings['collector'] ?? null;
            $engine = $entry['kind'] === 'engine';
            if (! $engine && $depth === 'quick' && isset($entry['options']['collector']['variants']['dataforseo'])
                && ($options[$id]['collector'] ?? $collector) === 'dataforseo') {
                $settings['key'] = DataForSeoCredential::encode($this->config->get('services.dataforseo.login'), $this->config->get('services.dataforseo.password'));
            }
            $available = ! $engine || (is_string($collector) && ($this->hasRegisteredCollector($entry, $settings) || isset($bindings[$entry['collectors'][$collector]['php'] ?? ''])));
            $items[$id] = [
                'configured' => ($settings['enabled'] ?? true) !== false && filled($settings['key'] ?? null) && (! $engine || is_string($collector) && $available),
                'deep' => isset($entry['variants']['deep']) || isset($settings['deep']),
                'collector' => $available,
                'engine' => $engine,
            ];
        }

        return $items;
    }

    /** @return array<string, mixed> */
    public function settings(string $id): array
    {
        $entry = $this->entries()[$id];
        if ($entry['kind'] === 'engine') {
            $global = $this->config->get('librarium.engines', []);
            $global = is_array($global) ? $global : [];
            $override = $global[$id] ?? data_get($global, 'custom.'.$id, []);
            $settings = array_replace($global, is_array($override) ? $override : []);
            $collector = $settings['collector'] ?? null;
            $settings['key'] ??= is_string($collector) && $collector === 'dataforseo'
                ? DataForSeoCredential::encode($this->config->get('services.dataforseo.login'), $this->config->get('services.dataforseo.password'))
                : (is_string($collector) ? $this->config->get('services.'.$collector.'.key') : null);

            /** @var array<string, mixed> $settings */
            return $settings;
        }
        $settings = $this->config->get('librarium.sources.'.$id, []);
        $settings = is_array($settings) ? $settings : [];
        $credentialPath = str_replace('<collector>', is_string($settings['collector'] ?? null) ? $settings['collector'] : 'searchapi', $entry['php_credential'] ?? '');
        $settings['key'] ??= $credentialPath === '' ? null : $this->config->get($credentialPath);

        /** @var array<string, mixed> $settings */
        return $settings;
    }

    /**
     * Validate request options without requiring a selected or configured source.
     *
     * @param  array<string, mixed>  $overrides
     */
    public function validateOptions(string $id, string $depth, array $overrides): void
    {
        $entry = $this->entries()[$id] ?? null;
        if ($entry === null) {
            throw ValidationException::withMessages(['options.'.$id => 'Unknown source options.']);
        }
        if ($depth === 'deep' && ! isset($entry['variants']['deep']) && ! isset($this->settings($id)['deep'])) {
            $depth = 'quick';
        }
        $this->profile($id, $depth, $overrides, true);
    }

    /** @param array<string, mixed> $overrides */
    public function profile(string $id, string $depth, array $overrides = [], bool $validateOnly = false): Profile
    {
        $entry = $this->entries()[$id];
        $settings = $this->settings($id);
        $sourceCollector = $overrides['collector'] ?? $settings['collector'] ?? $entry['options']['collector']['default'] ?? null;
        $dataforseo = $depth === 'quick' && isset($entry['options']['collector']['variants']['dataforseo']) && $sourceCollector === 'dataforseo';
        // Collectors with required controls read them from the source's configured options.
        $collectorOptions = $dataforseo || ($depth === 'quick' && $sourceCollector === 'cloro' && isset($entry['options']['collector']['variants']['cloro']));
        if ($dataforseo) {
            $settings['key'] = DataForSeoCredential::encode($this->config->get('services.dataforseo.login'), $this->config->get('services.dataforseo.password'));
        }
        if ($validateOnly) {
            $settings['enabled'] = true;
            $settings['key'] = null;
            if ($entry['kind'] === 'engine' && ! is_string($settings['collector'] ?? null)) {
                $settings['collector'] = array_key_first($entry['collectors'] ?? []);
            }
        }
        if ($id === 'google' && isset($overrides['collector'])) {
            // A configured key belongs to the configured collector; never send it to another provider.
            $configuredKey = $overrides['collector'] === ($this->config->get('librarium.sources.google.collector') ?? 'searchapi')
                ? $this->config->get('librarium.sources.google.key') : null;
            $settings['key'] = $configuredKey ?? (is_string($overrides['collector']) ? $this->config->get('services.'.$overrides['collector'].'.key') : null);
        }
        $options = [];
        $variant = $entry['variants'][$depth]['php'] ?? null;
        foreach ($entry['options'] ?? [] as $name => $rule) {
            $value = $overrides[$name] ?? $settings[$name] ?? $rule['default'] ?? null;
            if ($value === null) {
                continue;
            }
            $valid = (! isset($rule['values']) || in_array($value, $rule['values'], true))
                && match ($rule['type'] ?? null) {
                    'string' => is_string($value), 'integer' => is_int($value), 'array' => is_array($value), default => true,
                };
            if (! $valid) {
                throw ValidationException::withMessages(['options.'.$id.'.'.$name => 'Unsupported source option.']);
            }
            if (is_string($value) && isset($rule['variants'][$value]) && ! (in_array($name, ['quick', 'collector'], true) && $depth !== 'quick') && ! ($name === 'deep_effort' && $depth !== 'deep')) {
                $mapping = $rule['variants'][$value];
                // by_collector (spec 1.2) replaces the mapping and its requires for the effective collector.
                if (is_string($sourceCollector) && isset($mapping['by_collector'][$sourceCollector])) {
                    $mapping = $mapping['by_collector'][$sourceCollector];
                }
                foreach ($mapping['requires'] ?? [] as $required => $expected) {
                    if (($overrides[$required] ?? $settings[$required] ?? $entry['options'][$required]['default'] ?? null) !== $expected) {
                        throw ValidationException::withMessages(['options.'.$id => "{$name} requires {$required}={$expected}."]);
                    }
                }
                $variant = $mapping['php'];
            }
            $options[$name] = $value;
        }
        if (array_diff(array_keys($overrides), array_keys($entry['options'] ?? [])) !== [] && $entry['kind'] !== 'engine' && ! isset($settings[$depth])) {
            throw ValidationException::withMessages(['options.'.$id => 'Unknown source option.']);
        }
        if ($entry['kind'] === 'engine') {
            if (array_intersect(array_keys($overrides), ['key', 'collector', 'enabled', 'url', 'custom']) !== []) {
                throw ValidationException::withMessages(['options.'.$id => 'Engine credentials, collector and URL belong in configuration.']);
            }
            $collector = $settings['collector'] ?? null;
            if (is_string($collector) && $this->hasRegisteredCollector($entry, $settings)) {
                $profile = ($this->collectors[$collector])($id, array_replace($settings, $overrides));
                $errors = $this->profiles->reasons($profile, ! $validateOnly);
                if ($errors !== []) {
                    throw ValidationException::withMessages(['options.'.$id => $errors]);
                }

                return $profile;
            }
            $variant = is_string($collector) ? ($entry['collectors'][$collector]['php'] ?? null) : null;
            $priorityRule = is_string($collector) ? ($entry['collectors'][$collector]['options']['priority'] ?? null) : null;
            if (is_array($priorityRule)) {
                $priority = $overrides['priority'] ?? $settings['priority'] ?? $priorityRule['default'] ?? 'standard';
                $priorities = is_array($priorityRule['values'] ?? null) ? array_values(array_filter($priorityRule['values'], is_string(...))) : [];
                if (! in_array($priority, $priorities, true)) {
                    throw ValidationException::withMessages(['options.'.$id.'.priority' => 'Use '.implode(' or ', $priorities).'.']);
                }
                if ($priority === 'live') {
                    $variant = $priorityRule['php_live'] ?? null;
                }
            }
        }
        $binding = is_string($variant) ? ($this->bindings()[$variant] ?? null) : null;
        $custom = $settings[$depth] ?? null;
        if (is_array($custom)) {
            $binding = $custom;
            $variant = $id.'-'.$depth;
        }
        if ($id === 'firecrawl') {
            $variant = 'firecrawl-search';
            $binding = ['driver' => Drivers\Firecrawl\FirecrawlSearchDriver::class, 'provider' => 'firecrawl', 'model' => null, 'result_kind' => 'search_results', 'grounding' => 'none', 'observation' => 'api_output', 'corpora' => ['web'], 'retrieval_methods' => ['search_endpoint'], 'prompt' => '{{ query }}', 'options' => []];
        }
        if (! is_array($binding) || ! is_string($variant)) {
            throw ValidationException::withMessages(['source' => 'Source variant unavailable in PHP.']);
        }
        $binding['credential'] = $settings['key'] ?? null;
        $binding['enabled'] = ($settings['enabled'] ?? true) !== false;
        $driverOptions = is_array($binding['options'] ?? null) ? $binding['options'] : [];
        if ($collectorOptions && is_array($settings['options'] ?? null)) {
            $driverOptions = array_replace($driverOptions, $settings['options']);
        }
        if ($entry['kind'] === 'engine' || is_array($custom)) {
            $configuredOptions = $settings['options'] ?? [];
            $driverOptions = array_replace($driverOptions, is_array($configuredOptions) ? $configuredOptions : [], $overrides);
            foreach (array_keys($driverOptions) as $name) {
                if (is_string($name) && array_key_exists($name, $settings)) {
                    $driverOptions[$name] = $settings[$name];
                }
            }
            unset($driverOptions['priority']);
        }
        foreach ($options as $name => $value) {
            if (in_array($name, ['quick', 'results', 'search', 'collector', 'vertical', 'deep_effort'], true)) {
                continue;
            }
            if ($name === 'model' || ($name === 'processor' && $depth === 'deep')) {
                if ($name === 'model' && $value !== ($binding['model'] ?? null)) {
                    // Billing SKUs include route-specific suffixes: never price a
                    // model override as the shipped default's billing identity.
                    unset($binding['pricing']);
                }
                $binding['model'] = $value;
                if ($name === 'processor') {
                    $binding['pricing'] = array_replace(is_array($binding['pricing'] ?? null) ? $binding['pricing'] : [], ['model' => 'research-'.(is_string($value) ? $value : '')]);
                }
            } elseif ($name === 'effort') {
                if (! $dataforseo) {
                    $driverOptions['reasoning_effort'] = $value;
                }
            } elseif ($name === 'output') {
                if ($depth === 'deep') {
                    $driverOptions['output_formats'] = $value;
                }
            } elseif ($name === 'mode') {
                if ($depth === 'deep') {
                    $driverOptions['mode'] = $value;
                    $binding['pricing'] = array_replace(is_array($binding['pricing'] ?? null) ? $binding['pricing'] : [], ['model' => 'research-'.(is_string($value) ? $value : '')]);
                }
            } elseif ($name === 'speed' || $name === 'report_depth') {
                // Each SpecStream variant reads only its own option, and each value has its own price.
                if (($name === 'speed') === ($depth === 'quick')) {
                    $driverOptions[$name] = $value;
                    $sku = $name === 'speed' ? ($value === 'fast' ? 'search-fast' : 'search') : 'research-'.(is_string($value) ? $value : '');
                    $binding['pricing'] = array_replace(is_array($binding['pricing'] ?? null) ? $binding['pricing'] : [], ['model' => $sku]);
                }
            } elseif ($name !== 'processor' || $depth === 'deep') {
                $driverOptions[$name] = $value;
            }
        }
        $binding['options'] = $driverOptions;
        /** @var array<string, mixed> $binding */
        $profile = $this->profiles->profile($variant, $binding);
        $errors = $this->profiles->reasons($profile, ! $validateOnly);
        if ($errors !== []) {
            throw ValidationException::withMessages(['options.'.$id => $errors]);
        }

        return $profile;
    }

    /**
     * @param  CatalogEntry  $entry
     * @param  array<string, mixed>  $settings
     */
    private function hasRegisteredCollector(array $entry, array $settings): bool
    {
        $collector = $settings['collector'] ?? null;

        // Registration supplies an implementation, not support for every catalog engine.
        return is_string($collector) && isset($this->collectors[$collector])
            && (isset($entry['collectors'][$collector]) || (($entry['collectors'] ?? []) === [] && filled($settings['url'] ?? null)));
    }

    /** @return array<string, array<string, mixed>> */
    private function bindings(): array
    {
        /** @var array{profiles: array<string, array<string, mixed>>} $bindings */
        $bindings = require __DIR__.'/Profiles/bindings.php';

        return $bindings['profiles'];
    }
}
