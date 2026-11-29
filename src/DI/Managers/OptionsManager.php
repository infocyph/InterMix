<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Managers;

use ArrayAccess;
use Infocyph\InterMix\DI\Internal\ConfigurationContainer;
use Infocyph\InterMix\DI\Invoker\GenericCall;
use Infocyph\InterMix\DI\Invoker\InjectedCall;
use Infocyph\InterMix\DI\Resolver\Repository;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\DI\Support\PreloadGenerator;
use Infocyph\InterMix\DI\Support\TraceLevelEnum;
use Infocyph\InterMix\Exceptions\ContainerException;

/**
 * Handles toggling injection, method attributes, property attributes, etc.
 * Optionally environment / debug toggles if you want them all in one place.
 *
 * @implements ArrayAccess<string, mixed>
 * @internal
 */
final class OptionsManager implements ArrayAccess
{
    use ManagerProxy;

    /**
     * Constructs an OptionsManager.
     *
     * @param Repository $repository The repository instance for managing definitions and instances.
     * @param ConfigurationContainer $container The container this manager is associated with.
     */
    public function __construct(
        protected Repository $repository,
        protected ConfigurationContainer $container,
    ) {}

    /**
     * Binds a concrete implementation to an interface for a specific environment.
     *
     * The given interface will be resolved to the given concrete implementation
     * only if the current environment matches the given environment.
     *
     * @param string $env the environment for which the binding should be applied
     * @param string $interface the interface to bind
     * @param string $concrete the concrete implementation to bind to
     *
     * @throws ContainerException if the container is locked
     */
    public function bindInterfaceForEnv(string $env, string $interface, string $concrete): self
    {
        $this->repository->bindInterfaceForEnv($env, $interface, $concrete);

        return $this;
    }

    /**
     * Returns the definition manager for the container.
     *
     * The definition manager is the central hub for all definitions,
     * and provides methods for retrieving, adding, and modifying
     * definitions.
     *
     * @return DefinitionManager The definition manager for the container.
     */
    public function definitions(): DefinitionManager
    {
        return $this->container->definitions();
    }

    /**
     * Opt into public static fromBoundValue conversion before configuration is locked.
     *
     * Disabled by default; compatible objects and nullable null arguments pass through unchanged.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function enableAutoBind(bool $enable = true): self
    {
        $this->repository->enableAutoBind($enable);

        return $this;
    }

    /**
     * Enables or disables debug tracing for the container.
     *
     * Node tracing records the outer graph; verbose tracing records every
     * resolution event.
     *
     * @param bool $enable Whether to enable debug tracing. Defaults to true.
     * @param TraceLevelEnum $level The trace level to use. Defaults to `TraceLevelEnum::Node`.
     */
    public function enableDebugTracing(bool $enable = true, TraceLevelEnum $level = TraceLevelEnum::Node): self
    {
        $this->repository->tracer()->setLevel($enable ? $level : TraceLevelEnum::Off);

        return $this;
    }

    /**
     * Enables or disables lazy loading for the container.
     *
     * If lazy loading is enabled, the container will only resolve definitions
     * when they are explicitly requested. This can improve performance by
     * avoiding unnecessary resolutions. Disabling lazy loading changes how
     * future class bindings are stored; it does not eagerly resolve definitions
     * that are already registered.
     *
     * @param bool $lazy Whether to enable lazy loading. Defaults to true.
     *
     * @throws ContainerException
     */
    public function enableLazyLoading(bool $lazy = true): self
    {
        $this->repository->enableLazyLoading($lazy);

        return $this;
    }

    /**
     * Generates a preload file containing a list of class files to include.
     *
     * The preload file contains absolute paths for classes discoverable from
     * current registration metadata. It does not traverse the entire autowired
     * dependency graph and must be regenerated when deployment paths change.
     *
     * @param string $path The path to the preload file.
     *
     * @throws \ReflectionException
     * @throws \RuntimeException
     */
    public function generatePreload(string $path): self
    {
        new PreloadGenerator()->generate($this->container, $path);

        return $this;
    }

    /**
     * Returns the invocation manager for the container.
     *
     * The invocation manager is responsible for resolving definitions and
     * calling methods or functions with the correct parameters.
     *
     * @return InvocationManager The invocation manager for the container.
     */
    public function invocation(): InvocationManager
    {
        return $this->container->invocation();
    }

    /**
     * Registers an attribute resolver class.
     *
     * The resolver class is associated with the given attribute class.
     *
     * @param string $attributeFqcn The fully qualified class name of the attribute.
     * @param string $resolverFqcn The fully qualified class name of the resolver.
     *
     * @throws ContainerException
     */
    public function registerAttributeResolver(
        string $attributeFqcn,
        string $resolverFqcn,
    ): self {
        $this->repository
            ->attributeRegistry()
            ->register($attributeFqcn, $resolverFqcn);

        return $this;
    }

    /**
     * Returns the registration manager for the container.
     *
     * The registration manager is used to register definitions, and
     * provides methods for registering classes, methods, and properties.
     *
     * @return RegistrationManager The registration manager for the container.
     */
    public function registration(): RegistrationManager
    {
        return $this->container->registration();
    }

    /**
     * Override definition lifetime/tags for a specific environment.
     *
     * @param string $id Definition id
     * @param array<int, string>|null $tags
     *
     * @throws ContainerException
     */
    public function setDefinitionMetaForEnv(
        string $env,
        string $id,
        ?LifetimeEnum $lifetime = null,
        ?array $tags = null,
    ): self {
        $meta = [];
        if ($lifetime !== null) {
            $meta['lifetime'] = $lifetime;
        }
        if ($tags !== null) {
            $meta['tags'] = $tags;
        }

        $this->repository->setDefinitionMetaForEnv($env, $id, $meta);

        return $this;
    }

    /**
     * Sets the environment for the container.
     *
     * This method allows you to specify the environment name, which can be
     * used for environment-specific configurations or bindings.
     *
     * @param string $env The name of the environment to set.
     * @throws ContainerException
     */
    public function setEnvironment(string $env): self
    {
        $this->repository->setEnvironment($env);

        return $this;
    }

    /**
     * Set container options, such as enabling/disabling injection, method
     * attributes, and property attributes, and setting a default method.
     *
     * The container will not be modified if it is locked.
     *
     * @param bool $injection Whether to enable injection. Defaults to true.
     * @param bool $methodAttributes Whether to enable method attributes. Defaults to false.
     * @param bool $propertyAttributes Whether to enable property attributes. Defaults to false.
     * @param string|null $defaultMethod The default method to call if none is specified. Defaults to null.
     *
     * @throws ContainerException
     */
    public function setOptions(
        bool $injection = true,
        bool $methodAttributes = false,
        bool $propertyAttributes = false,
        ?string $defaultMethod = null,
    ): self {
        // The repository does its own lock check
        $this->repository->enableMethodAttribute($methodAttributes);
        $this->repository->enablePropertyAttribute($propertyAttributes);
        $this->repository->setDefaultMethod($defaultMethod);

        // Switch container’s $resolver
        $this->container->setResolverClass(
            $injection ? InjectedCall::class : GenericCall::class,
        );

        return $this;
    }
}
