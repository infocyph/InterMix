# InterMix

[![Security & Standards](https://github.com/infocyph/InterMix/actions/workflows/security-standards.yml/badge.svg)](https://github.com/infocyph/InterMix/actions/workflows/security-standards.yml)
![Packagist Downloads](https://img.shields.io/packagist/dt/infocyph/intermix?color=green&link=https%3A%2F%2Fpackagist.org%2Fpackages%2Finfocyph%2Fintermix)
[![License: MIT](https://img.shields.io/badge/License-MIT-green.svg)](https://opensource.org/licenses/MIT)
![Packagist Version](https://img.shields.io/packagist/v/infocyph/intermix)
![Packagist PHP Version](https://img.shields.io/packagist/dependency-v/infocyph/intermix/php)
![GitHub Code Size](https://img.shields.io/github/languages/code-size/infocyph/intermix)
[![Documentation](https://img.shields.io/badge/Documentation-InterMix-blue?logo=readthedocs&logoColor=white)](https://docs.infocyph.com/projects/intermix/)

InterMix is a PHP 8.4+ dependency-injection and runtime utility library focused on explicit configuration, immutable runtime wiring, scoped execution, compiled resolution, and low host overhead.

InterMix 11 separates configuration from execution. The [11.3 release notes](docs/release-11.3.rst) cover the latest compiler and lifecycle corrections, integration targets, and Fence migration.

The runtime architecture remains:

- ContainerBuilder owns definitions and configuration.
- Container and ProductionContainer execute a finalized graph.
- RuntimeContainerInterface is the common runtime contract.
- Scoped work uses structured scope callbacks instead of manual enter/leave pairs.
- Optional Runwire and CacheLayer integration remains host-owned.

## Key features

- **Dependency injection** — A PSR-11 runtime with explicit value, autowire,
  factory, alias, and host-input definitions.
- **Invocation** — Resolve services, construct fresh objects, invoke callables,
  inject attributes, and discover tagged services through one runtime contract.
- **Automatic parameter binding** — Opt into class-defined conversion of scalar
  bindings into typed objects, including in source-free compiled runtimes.
- **Scoped execution** — Isolate request and job state, seed declared inputs, and
  propagate explicit scope contexts across structured Fiber or coroutine work.
- **Compiled production runtime** — Generate and validate immutable resolution
  artifacts with native scoped inputs while retaining narrow fallbacks for dynamic behavior.
- **Definition caching** — Warm eligible factory results through a caller-owned
  PSR-6 pool, including the tested optional CacheLayer 4.2 series, with bounded persistence and configurable fail-open handling.
- **Runwire integration** — Accept the host's active Runwire 4.0.1 runtime and
  request/task context, forward it to compatible capabilities such as
  CacheLayer, and leave worker and event-loop ownership with the host.
- **Closure serialization** — Serialize versioned Closure payloads with
  explicit unsigned and signed modes through the optional Opis integration.
- **Fence** — Guard singleton and keyed multiton construction, with configurable
  instance limits and optional startup requirements.
- **Remix and MacroMix** — Add fluent conditionals, tap proxies, reusable
  traits, and dynamic object or class macros.
- **Optional functional helpers** — Load focused utilities such as `tap()`,
  `when()`, `pipe()`, `measure()`, and `retry()` only when wanted.

## Installation

~~~bash
composer require infocyph/intermix
~~~

Optional integrations:

~~~bash
composer require infocyph/cachelayer:^4.2
composer require infocyph/runwire:^4.0.1
composer require opis/closure:^4.5
~~~

## Quick start

~~~php
<?php

declare(strict_types=1);

use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Support\LifetimeEnum;

final class Clock {}

final class RequestContext
{
    public function __construct(public string $requestId) {}
}

final class Handler
{
    public function __construct(
        public Clock $clock,
        public RequestContext $request,
    ) {}
}

$builder = ContainerBuilder::create('app')
    ->autowire(Clock::class, Clock::class)
    ->input(RequestContext::class)
    ->autowire(
        Handler::class,
        Handler::class,
        lifetime: LifetimeEnum::Scoped,
        tags: ['request-handler'],
    );

$runtime = $builder->build();

$result = $runtime->withinScope(
    'request-123',
    static fn ($active) => $active->get(Handler::class),
    [RequestContext::class => new RequestContext('request-123')],
);
~~~

## Explicit definition kinds

Use one builder operation per intent:

~~~php
$builder
    ->value('app.name', 'InterMix')
    ->autowire(Logger::class, JsonLogger::class)
    ->factory('token', static fn () => bin2hex(random_bytes(16)))
    ->alias(Psr\Log\LoggerInterface::class, Logger::class)
    ->input(RequestContext::class);
~~~

A value is always returned literally. A factory is always executed as a factory. Class construction is declared with autowire.

For compilation-safe construction recipes use FactoryDefinition:

~~~php
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\ServiceReference;

$builder->factory(
    Mailer::class,
    FactoryDefinition::construct(Mailer::class, [
        new ServiceReference(MailerConfig::class),
    ]),
);
~~~

## Contextual wiring

Register consumer-specific values before finalizing the graph:

~~~php
$builder->when(Checkout::class)->needs('$limit')->giveValue(0);
$builder->when(Report::class)->needs('$limit')->giveValue(100);
~~~

Explicit named arguments take precedence. Contextual lookup uses the concrete
consumer, including inherited constructors, while relative parameter types retain
their declaring-class semantics. Strict compilation supports statically representable
contextual bindings. See [wiring and providers](docs/di/registration.rst).

## Runtime operations

The runtime contract is intentionally small:

~~~php
$service = $runtime->get(Service::class);
$fresh = $runtime->make(Job::class, ['name' => 'daily']);
$result = $runtime->invoke([$service, 'handle'], ['payload' => $payload]);

foreach ($runtime->tagged('listener') as $id => $listener) {
    $listener->handle($event);
}
~~~

Named arguments match parameter names directly, preserving supplied zero, false,
and nullable null values. To convert an identifier such as `['logger' => 32]`
into a typed `Logger` parameter, opt in with `$builder->enableAutoBind()` and
define a public static `Logger::fromBoundValue(mixed $value): static` method.
Conversion is disabled by default. See [runtime invocation](docs/di/invocation.rst)
for the contract, error handling, and scope ownership rules.

## Scopes

Declare request/job supplied values before finalization, then seed them when a scope begins:

~~~php
$builder
    ->input(RequestContext::class)
    ->autowire(
        RequestService::class,
        RequestService::class,
        lifetime: LifetimeEnum::Scoped,
    );

$runtime = $builder->build();

$response = $runtime->withinScope(
    'request-42',
    static fn ($active) => $active->get(RequestService::class),
    [RequestContext::class => $context],
);
~~~

For child work, capture the active ScopeContext and attach it on a separate execution carrier with withinScopeContext. Reattaching on the owning carrier is rejected. Borrowers attach and detach only; the host joins child work before the owner closes the scope. See [structured scopes](docs/di/scopes.rst).

## Compiled production runtime

~~~php
$builder = ContainerBuilder::create('app')
    ->releaseIdentity('2026-10-01')
    ->autowire(Logger::class, JsonLogger::class)
    ->autowire(Mailer::class, Mailer::class);

$report = $builder->compile(__DIR__ . '/var/intermix.php', strict: true);
$runtime = $builder->production(__DIR__ . '/var/intermix.php');
~~~

The generated artifact is validated against the finalized graph, InterMix ABI, PHP runtime, environment identity, release identity, and fallback requirements before activation.

For a fully compiled deployment with no fallback requirements, cold SAPI
bootstrap can load the artifact without rebuilding its configuration runtime:

~~~php
$runtime = ContainerBuilder::loadProductionArtifact(
    path: __DIR__ . '/var/intermix.php',
    expectedGraphIdentity: $deployment['intermix_graph'],
    expectedEnvironment: 'production',
);
~~~

Record `compile()`'s `graph` in immutable deployment metadata and pass that
expected identity at bootstrap. This path still validates the artifact digest,
build identity, ABI, PHP version, graph and environment. It rejects artifacts
that require runtime factories, hooks or other fallback configuration;
use the configured builder's `production()` for those applications. Source-free
runtimes also support `make()` and `invoke()` with the artifact's frozen injection,
attribute, and auto-binding options. They do not reconstruct the original builder.

Declared `input()` entries compile natively with scoped lifetime. Supply them
through `withinScope()` seeds; missing inputs and undeclared seeds fail closed.
Inputs require an active scope and cannot be captured by singleton construction.

InterMix 11.3 retains compiled artifact ABI 3. Rebuild deployment artifacts and
preloads when upgrading to pick up compiler corrections, and deploy matching graph
and digest metadata. See [compiled runtimes](docs/di/compiled-resolvers.rst) for
trusted prevalidated loading.

## Definition cache

Definition caching is explicit, PSR-6 based, and opt-in per eligible factory definition:

~~~php
$builder
    ->definitionCache($pool, namespace: 'app', generation: '2026-10-01')
    ->factory('settings', SettingsFactory::definition())
    ->cacheDefinition('settings');

$report = $builder->warmDefinitionCache();
~~~

Cache failures can remain fail-open when configured, but unsupported or over-budget values are never forced into external persistence.

## Runwire integration

InterMix does not create or own a Runwire runtime. The host supplies its existing runtime/request/coroutine context through Infocyph\InterMix\Integration\Runwire\RunwireIntegration. See docs/integrations.rst.

## Upgrade to 11.3

The `Single`, `Multi` and `Limit` Fence traits now declare native `bool`
and `int` constant types. Remove redundant consumer declarations or make them
match the trait's type, visibility and value. Subclass overrides must obey PHP's
constant type rules. Review the [11.3 release notes](docs/release-11.3.rst) before upgrading.

## Upgrade from 10.1

InterMix 11 intentionally removes mutable runtime configuration, manager proxies, process-global container lookup, descriptor-style invocation, and manual scope lifecycle APIs. See docs/upgrade-11.0.rst for the migration table.

## Security

Do not disclose suspected vulnerabilities in a public issue, discussion or pull request. Follow [SECURITY.md](SECURITY.md) and use [GitHub private vulnerability reporting](https://github.com/infocyph/InterMix/security/advisories/new).

InterMix is protected by [PHPForge](https://github.com/infocyph/PHPForge), which provides automated tests, static and taint analysis, dependency auditing, architecture checks and release-readiness gates. Automated controls do not replace responsible disclosure or manual review.


---

<div align="center">
  <sub><strong>Made with ❤️ for the PHP community</strong></sub><br />
  <sub><a href="LICENSE">MIT Licensed</a></sub><br />
  <a href="https://docs.infocyph.com/projects/InterMix/">Documentation</a> •
  <a href="SECURITY.md">Security</a> •
  <a href="CODE_OF_CONDUCT.md">Code of Conduct</a> •
  <a href="CONTRIBUTING.md">Contributing</a><br />
  <span title="Issue templates" aria-label="Issue templates">🗂️</span>
  <a href="https://github.com/infocyph/InterMix/issues/new?template=bug_report.yml">Bug</a> •
  <a href="https://github.com/infocyph/InterMix/issues/new?template=feature_request.yml">Feature</a> •
  <a href="https://github.com/infocyph/InterMix/issues/new?template=docs_improvement.yml">Documentation</a> •
  <a href="https://github.com/infocyph/InterMix/issues/new?template=question.yml">Question</a> •
  <a href="https://github.com/infocyph/InterMix/issues/new?template=ci_failure.yml">CI failure</a><br />
  <span title="Pull request templates" aria-label="Pull request templates">🔀</span>
  <a href="https://github.com/infocyph/InterMix/compare/main...HEAD?quick_pull=1&amp;template=PULL_REQUEST_TEMPLATE.md">General</a> •
  <a href="https://github.com/infocyph/InterMix/compare/main...HEAD?quick_pull=1&amp;template=bug_fix.md">Bug fix</a> •
  <a href="https://github.com/infocyph/InterMix/compare/main...HEAD?quick_pull=1&amp;template=feature.md">Feature</a> •
  <a href="https://github.com/infocyph/InterMix/compare/main...HEAD?quick_pull=1&amp;template=refactor.md">Refactor</a> •
  <a href="https://github.com/infocyph/InterMix/compare/main...HEAD?quick_pull=1&amp;template=performance.md">Performance</a> •
  <a href="https://github.com/infocyph/InterMix/compare/main...HEAD?quick_pull=1&amp;template=security_reliability.md">Security &amp; reliability</a> •
  <a href="https://github.com/infocyph/InterMix/compare/main...HEAD?quick_pull=1&amp;template=documentation.md">Documentation</a> •
  <a href="https://github.com/infocyph/InterMix/compare/main...HEAD?quick_pull=1&amp;template=maintenance.md">Maintenance</a>
</div>

