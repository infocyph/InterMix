<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Build;

use Infocyph\InterMix\DI\Container;
use Infocyph\InterMix\DI\Support\AliasDefinition;
use Infocyph\InterMix\DI\Support\AutowireDefinition;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\InputDefinition;
use Infocyph\InterMix\DI\Support\RuntimeFactoryDefinition;
use Infocyph\InterMix\DI\Support\ServiceReference;
use Infocyph\InterMix\DI\Support\ValueDefinition;
use Infocyph\InterMix\Exceptions\ContainerException;
use JsonException;

/**
 * Owns the generated-runtime manifest and frozen graph identity.
 *
 * @phpstan-import-type ServicePlan from StaticRuntimePlanner
 * @psalm-import-type ServicePlan from StaticRuntimePlanner
 * @phpstan-type RuntimeFallback array{required: bool, identity_required: bool, ids: list<string>, release_identity: ?string}
 * @psalm-type RuntimeFallback = array{required: bool, identity_required: bool, ids: list<string>, release_identity: ?string}
 * @phpstan-type RuntimeManifest array{abi: int, intermix_major: int, php: string, digest: string, graph: string, environment: ?string, compiled: list<string>, skipped: array<int|string, string>, fallback: RuntimeFallback, artifact: string, build: string}
 * @psalm-type RuntimeManifest = array{abi: int, intermix_major: int, php: string, digest: string, graph: string, environment: ?string, compiled: list<string>, skipped: array<int|string, string>, fallback: RuntimeFallback, artifact: string, build: string}
 * @internal
 */
final class StaticRuntimeArtifactMetadata
{
    public const int ABI = 3;

    public const int INTERMIX_MAJOR = 12;

    public const string MANIFEST_NAME = 'manifest.json';

    public const int MAX_RUNTIME_BYTES = 33_554_432;

    public const string RUNTIME_NAME = 'runtime.php';

    private const int MAX_IDENTITY_DEPTH = 512;

    private const int MAX_IDENTITY_NODES = 1_000_000;

    private const int MAX_MANIFEST_BYTES = 2_097_152;

    private const int MAX_MANIFEST_DEPTH = 16;

    /**
     * Encode manifest metadata deterministically and wrap JSON failures as container errors.
     *
     * @param array<string, mixed> $manifest
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function encode(array $manifest): string
    {
        try {
            return json_encode(
                $manifest,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            ) . "\n";
        } catch (JsonException $exception) {
            throw new ContainerException(
                'Unable to encode static runtime manifest.',
                previous: $exception,
            );
        }
    }

    /**
     * Describe genuine runtime requirements and hash an explicitly supplied opaque-release
     * identity.
     *
     * @param array<int|string, ServicePlan> $plans
     * @param array<int|string, string> $skipped
     * @return array{metadata: RuntimeFallback, reasons: list<string>}
     */
    public function fallbackRequirements(
        DefinitionGraph $graph,
        array $plans,
        array $skipped,
        ?string $releaseIdentity,
    ): array {
        $requiredEntries = $skipped;
        foreach ($plans as $rawId => $plan) {
            $id = (string) $rawId;
            $reason = $this->serviceFallbackReason($graph, $id, $plan);
            if ($reason !== null) {
                $requiredEntries[$id] ??= $reason;
            }
        }
        ksort($requiredEntries, SORT_STRING);
        $reasons = [];
        foreach ($requiredEntries as $id => $reason) {
            $reasons[] = "{$id}: {$reason}";
        }
        $scopeHooks = $graph->scopeLeaveHookScopes();
        sort($scopeHooks, SORT_STRING);
        foreach ($scopeHooks as $scope) {
            $reasons[] = "scope '{$scope}': scope-leave hook needs the runtime graph";
        }

        if ($graph->hasOpaqueContextualBindings()) {
            $reasons[] = 'opaque contextual bindings need the runtime graph';
        }

        $ids = array_map(
            static fn(int|string $id): string => (string) $id,
            array_keys(array_intersect_key($requiredEntries, $graph->definitions())),
        );
        sort($ids, SORT_STRING);

        $identityRequired = $graph->requiresReleaseIdentity();

        return [
            'metadata' => [
                'required' => $reasons !== [],
                'identity_required' => $identityRequired,
                'ids' => $ids,
                'release_identity' => !$identityRequired
                    || $releaseIdentity === null
                    || $releaseIdentity === ''
                    ? null
                    : hash('xxh128', $releaseIdentity),
            ],
            'reasons' => $reasons,
        ];
    }

    /**
     * Hash canonical frozen configuration and native plans without executing opaque callbacks.
     *
     * @param array<int|string, array<string, mixed>> $plans
     * @param array<int|string, string> $skipped
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function graphIdentity(
        DefinitionGraph $graph,
        array $plans,
        array $skipped,
    ): string {
        $definitionMeta = $graph->definitionMeta();
        foreach ($definitionMeta as &$meta) {
            sort($meta['tags'], SORT_STRING);
            $meta['lifetime'] = $meta['lifetime']->name;
        }
        unset($meta);
        ksort($definitionMeta, SORT_STRING);
        ksort($plans, SORT_STRING);
        ksort($skipped, SORT_STRING);

        $attributes = $graph->registeredAttributeResolvers();
        $environmentBindings = $graph->environmentBindings();
        $dynamicIds = $graph->dynamicServiceIds();
        $resolvedHooks = $graph->resolvedHookIds();
        $resolvingHooks = $graph->resolvingHookIds();
        $scopeHooks = $graph->scopeLeaveHookScopes();
        ksort($attributes, SORT_STRING);
        ksort($environmentBindings, SORT_STRING);
        sort($dynamicIds, SORT_STRING);
        sort($resolvedHooks, SORT_STRING);
        sort($resolvingHooks, SORT_STRING);
        sort($scopeHooks, SORT_STRING);

        $remaining = self::MAX_IDENTITY_NODES;

        return $this->hashIdentity([
            'environment' => $graph->environment(),
            'environment_bindings' => $environmentBindings,
            'plans' => $plans,
            'skipped' => $skipped,
            'definitions' => $this->identityValue($graph->definitions(), 0, $remaining),
            'definition_meta' => $definitionMeta,
            'contextual_bindings' => $this->identityValue($graph->contextualBindings(), 0, $remaining),
            'attribute_resolvers' => $attributes,
            'dynamic_ids' => $dynamicIds,
            'resolved_hooks' => $resolvedHooks,
            'resolving_hooks' => $resolvingHooks,
            'scope_hooks' => $scopeHooks,
            'injection' => $graph->injectionEnabled(),
            'auto_bind' => $graph->autoBindEnabled(),
            'method_attributes' => $graph->methodAttributesEnabled(),
            'property_attributes' => $graph->propertyAttributesEnabled(),
            'default_method' => $graph->defaultMethod(),
        ]);
    }

    /**
     * Validate manifest shape, runtime versions and immutable build identity without hashing
     * runtime contents.
     *
     * @phpstan-return RuntimeManifest
     * @psalm-return RuntimeManifest
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function readCompatible(string $artifactPath): array
    {
        clearstatcache();
        $size = is_file($artifactPath) && is_readable($artifactPath) ? filesize($artifactPath) : false;
        if ($size === false || $size === 0) {
            throw new ContainerException("Static runtime artifact is not readable: '$artifactPath'.");
        }
        if ($size > self::MAX_RUNTIME_BYTES) {
            throw new ContainerException('Static runtime artifact exceeds its size limit.');
        }

        $manifest = $this->readManifest(dirname($artifactPath) . DIRECTORY_SEPARATOR . self::MANIFEST_NAME);
        $this->assertCompatibility($manifest, $artifactPath);

        return $manifest;
    }

    /**
     * @phpstan-return RuntimeManifest
     * @psalm-return RuntimeManifest
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function readManifest(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new ContainerException("Static runtime manifest is not readable: '$path'.");
        }

        $contents = file_get_contents($path, length: self::MAX_MANIFEST_BYTES + 1);
        if (!is_string($contents)) {
            throw new ContainerException("Unable to read static runtime manifest: '$path'.");
        }

        if (strlen($contents) > self::MAX_MANIFEST_BYTES) {
            throw new ContainerException('Static runtime manifest exceeds its size limit.');
        }

        try {
            $manifest = json_decode($contents, true, depth: self::MAX_MANIFEST_DEPTH, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ContainerException('Static runtime manifest is invalid JSON.', previous: $exception);
        }
        if (!is_array($manifest)) {
            throw new ContainerException('Static runtime manifest has an invalid shape.');
        }

        $this->assertShape($manifest);
        $this->assertEntries($manifest);

        /** @var RuntimeManifest $manifest */
        return $manifest;
    }

    /**
     * Validate compatibility and reject runtime contents whose digest differs from the manifest.
     *
     * @phpstan-return RuntimeManifest
     * @psalm-return RuntimeManifest
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function validate(string $artifactPath): array
    {
        $manifest = $this->readCompatible($artifactPath);
        $hash = hash_file('xxh128', $artifactPath);
        if (!is_string($hash) || !hash_equals($manifest['digest'], $hash)) {
            throw new ContainerException('Static runtime artifact hash does not match its manifest.');
        }

        return $manifest;
    }

    /**
     * Derive the immutable build identity from canonical manifest metadata before publication.
     *
     * @param array{
     *   abi: int,
     *   intermix_major: int,
     *   php: string,
     *   digest: string,
     *   graph: string,
     *   environment: ?string,
     *   compiled: list<string>,
     *   skipped: array<int|string, string>,
     *   fallback: array{
     *     required: bool,
     *     identity_required: bool,
     *     ids: list<string>,
     *     release_identity: ?string
     *   },
     *   artifact: string
     * } $manifest
     * @phpstan-return RuntimeManifest
     * @psalm-return RuntimeManifest
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function withBuildIdentity(array $manifest): array
    {
        $manifest['build'] = $this->hashIdentity($manifest);

        return $manifest;
    }

    /**
     * @phpstan-param RuntimeManifest $manifest
     * @psalm-param RuntimeManifest $manifest
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    private function assertCompatibility(array $manifest, string $artifactPath): void
    {
        if ($manifest['abi'] !== self::ABI) {
            throw new ContainerException("Unsupported static runtime ABI '{$manifest['abi']}'.");
        }
        if ($manifest['intermix_major'] !== self::INTERMIX_MAJOR) {
            throw new ContainerException('Static runtime was generated for a different InterMix major.');
        }

        $php = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        if ($manifest['php'] !== $php) {
            throw new ContainerException(
                "Static runtime targets PHP {$manifest['php']}; active runtime is PHP {$php}.",
            );
        }
        if ($manifest['artifact'] !== basename($artifactPath)) {
            throw new ContainerException('Static runtime manifest does not identify the active artifact.');
        }
        if ($manifest['build'] !== basename(dirname($artifactPath))) {
            throw new ContainerException('Static runtime activation pointer does not match its build manifest.');
        }
        $build = $manifest['build'];
        unset($manifest['build']);
        if (!hash_equals($build, $this->hashIdentity($manifest))) {
            throw new ContainerException('Static runtime manifest does not match its immutable build identity.');
        }
    }

    /**
     * @param array<array-key, mixed> $manifest
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    private function assertEntries(array $manifest): void
    {
        $compiled = $manifest['compiled'] ?? null;
        $skipped = $manifest['skipped'] ?? null;
        $fallback = $manifest['fallback'] ?? null;
        $fallbackIds = is_array($fallback) ? ($fallback['ids'] ?? null) : null;
        if (!is_array($compiled)
            || !is_array($skipped)
            || !is_array($fallbackIds)
        ) {
            throw new ContainerException('Static runtime manifest has invalid entry collections.');
        }

        if (!array_is_list($compiled) || array_any($compiled, static fn($id): bool => !is_string($id))) {
            throw new ContainerException('Static runtime manifest has invalid compiled IDs.');
        }
        foreach ($skipped as $reason) {
            if (!is_string($reason)) {
                throw new ContainerException('Static runtime manifest has invalid skipped entries.');
            }
        }
        if (!array_is_list($fallbackIds) || array_any($fallbackIds, static fn($id): bool => !is_string($id))) {
            throw new ContainerException('Static runtime manifest has invalid fallback IDs.');
        }
    }

    /**
     * @param array<array-key, mixed> $manifest
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    private function assertShape(array $manifest): void
    {
        if (!isset(
            $manifest['abi'],
            $manifest['intermix_major'],
            $manifest['php'],
            $manifest['digest'],
            $manifest['graph'],
            $manifest['compiled'],
            $manifest['skipped'],
            $manifest['fallback'],
            $manifest['artifact'],
            $manifest['build'],
        ) || !array_key_exists('environment', $manifest)) {
            throw new ContainerException('Static runtime manifest has an invalid shape.');
        }
        if (!$this->hasScalarShape($manifest) || !$this->hasFallbackShape($manifest)) {
            throw new ContainerException('Static runtime manifest has an invalid shape.');
        }
    }

    private function canonicalize(mixed $value): mixed
    {
        if ($value instanceof \UnitEnum) {
            return $value->name;
        }
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map($this->canonicalize(...), $value);
        }

        ksort($value, SORT_STRING);
        foreach ($value as $key => $entry) {
            $value[$key] = $this->canonicalize($entry);
        }

        return $value;
    }

    /** @param array<array-key, mixed> $manifest */
    private function hasFallbackShape(array $manifest): bool
    {
        $fallback = $manifest['fallback'] ?? null;
        if (!is_array($fallback)
            || !isset($fallback['required'], $fallback['identity_required'], $fallback['ids'])
            || !array_key_exists('release_identity', $fallback)
        ) {
            return false;
        }

        return is_bool($fallback['required'])
            && is_bool($fallback['identity_required'])
            && is_array($fallback['ids'])
            && (is_string($fallback['release_identity']) || $fallback['release_identity'] === null);
    }

    /**
     * @param array<string, mixed> $value
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    private function hashIdentity(array $value): string
    {
        try {
            $encoded = json_encode(
                $this->canonicalize($value),
                JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            );
        } catch (JsonException $exception) {
            throw new ContainerException('Unable to encode static runtime identity.', previous: $exception);
        }

        return hash('xxh128', $encoded);
    }

    /** @param array<array-key, mixed> $manifest */
    private function hasScalarShape(array $manifest): bool
    {
        return is_int($manifest['abi'] ?? null)
            && is_int($manifest['intermix_major'] ?? null)
            && is_string($manifest['php'] ?? null)
            && is_string($manifest['digest'] ?? null)
            && preg_match('/^[a-f0-9]{32}$/D', $manifest['digest']) === 1
            && is_string($manifest['graph'] ?? null)
            && preg_match('/^[a-f0-9]{32}$/D', $manifest['graph']) === 1
            && (is_string($manifest['environment'] ?? null) || ($manifest['environment'] ?? null) === null)
            && is_array($manifest['compiled'] ?? null)
            && is_array($manifest['skipped'] ?? null)
            && is_string($manifest['artifact'] ?? null)
            && is_string($manifest['build'] ?? null)
            && preg_match('/^[a-f0-9]{32}$/D', $manifest['build']) === 1;
    }

    /**
     * @param array<array-key, mixed> $value
     * @return array<array-key, array<array-key, mixed>|scalar|null>
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    private function identityArray(array $value, int $depth, int &$remaining): array
    {
        $mapped = [];
        foreach ($value as $key => $entry) {
            $mapped[$key] = $this->identityValue($entry, $depth, $remaining);
        }

        return $mapped;
    }

    /**
     * @return array<string, array<array-key, mixed>|scalar|null>
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    private function identityObject(object $value, int $depth, int &$remaining): array
    {
        return match (true) {
            $value instanceof FactoryDefinition => ['factory' => $this->identityValue($value->signature(), $depth, $remaining)],
            $value instanceof ServiceReference => ['service' => $value->id],
            $value instanceof AliasDefinition => ['alias' => $value->target],
            $value instanceof InputDefinition => ['input' => true],
            $value instanceof ValueDefinition => ['value' => $this->identityValue($value->value, $depth, $remaining)],
            $value instanceof AutowireDefinition => [
                'autowire' => $value->class,
                'arguments' => $this->identityValue($value->arguments, $depth, $remaining),
                'properties' => $this->identityValue($value->properties, $depth, $remaining),
            ],
            $value instanceof RuntimeFactoryDefinition => ['opaque' => 'runtime-factory'],
            $value instanceof Container => ['runtime' => 'container'],
            default => ['opaque' => $value::class],
        };
    }

    /**
     * @return array<array-key, mixed>|bool|float|int|string|null
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    private function identityValue(mixed $value, int $depth, int &$remaining): array|bool|float|int|string|null
    {
        if (--$remaining < 0) {
            throw new ContainerException('Static runtime graph identity exceeds its node limit.');
        }
        if ($depth >= self::MAX_IDENTITY_DEPTH) {
            throw new ContainerException('Static runtime graph identity exceeds its depth limit.');
        }
        if (is_scalar($value) || $value === null) {
            return $value;
        }
        if (is_array($value)) {
            return $this->identityArray($value, $depth + 1, $remaining);
        }
        if (is_object($value)) {
            return $this->identityObject($value, $depth + 1, $remaining);
        }

        return ['opaque' => get_debug_type($value)];
    }

    /**
     * @phpstan-param ServicePlan $plan
     * @psalm-param ServicePlan $plan
     */
    private function serviceFallbackReason(DefinitionGraph $graph, string $id, array $plan): ?string
    {
        $property = array_find($plan['properties'], static fn(array $property): bool => ($property['runtime'] ?? null) === 'attribute');
        $method = $plan['postMethod'] ?? $plan['invocation'] ?? null;

        return match (true) {
            $property !== null => "property '{$property['declaring']}::\${$property['property']}' needs a runtime attribute resolver",
            $method !== null && ($method['runtime'] ?? false) => "method '{$method['method']}' needs runtime argument resolution",
            $graph->hasResolvingHook($id), $graph->hasResolvedHook($id) => 'resolution hooks need the runtime graph',
            default => null,
        };
    }
}
