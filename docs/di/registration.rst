.. _di.registration:

========================
Wiring and providers
========================

Constructor and property wiring is declared directly on autowire().

.. code-block:: php

   $builder->autowire(
       Mailer::class,
       Mailer::class,
       arguments: [
           'dsn' => 'smtp://localhost',
       ],
       properties: [
           'enabled' => true,
       ],
   );

Explicit arguments take precedence over automatic resolution. Positional and named constructor arguments must not be mixed in one definition.

Contextual wiring
-----------------

Contextual bindings select a dependency for a particular concrete consumer
class, including classes that inherit their constructor. Register separate
bindings when two consumers need different values.

Usage:

.. code-block:: php

   $builder->when(Checkout::class)->needs('$limit')->giveValue(0);
   $builder->when(Report::class)->needs('$limit')->giveValue(100);

Named contextual bindings use the parameter name prefixed with a dollar sign.
Type-based bindings select a class or interface dependency. Use the explicit
value, class, reference or factory terminal to distinguish binding kinds.
Explicit constructor arguments take precedence over contextual bindings;
contextual bindings take precedence over automatic definition resolution.
Literal zero, false and null remain distinct supplied values.

Inherited parameters retain the PHP type semantics of their declaring class.
Both dynamic and strict compiled construction use the concrete consumer for
contextual lookup. Strict compilation supports statically representable
contextual values and dependencies; runtime-only bindings require hybrid
compilation with the configured fallback graph.

Service providers
-----------------

ServiceProviderInterface::register() receives ContainerBuilder.

.. code-block:: php

   use Infocyph\InterMix\DI\ContainerBuilder;
   use Infocyph\InterMix\DI\Support\ServiceProviderInterface;

   final class MailProvider implements ServiceProviderInterface
   {
       public function register(ContainerBuilder $builder): void
       {
           $builder
               ->value('mail.channel', 'transactional')
               ->autowire(Mailer::class, Mailer::class);
       }
   }

   $builder->import(new MailProvider());

The application/bootstrap layer constructs provider instances and therefore owns provider constructor dependencies. InterMix does not instantiate provider classes implicitly.
