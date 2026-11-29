.. _start:

===============
Getting Started
===============

InterMix is a lightweight, high-performance PHP dependency injection and runtime
utility toolkit. DI and invocation are its primary capabilities; Closure
serialization, Fence, and Remix provide focused supporting utilities.

What Is this?
##############

InterMix combines explicit dependency resolution, invocation, scoped lifetimes,
compiled resolvers, and direct factories in one framework-agnostic package.

Requirements
############

infocyph/InterMix |version| requires the following:

* PHP >= 8.4

Closure serialization is optional. Install ``opis/closure`` only when the
application uses :doc:`serializer`:

.. code-block:: bash

    composer require opis/closure:^4.5

Installation
############

Use the following command to add infocyph/InterMix to your project using `Composer <https://getcomposer.org>`_:

.. code-block:: bash

    composer require infocyph/intermix
