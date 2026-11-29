.. _serializer:

=====================
Closure serialization
=====================

Closure serialization is optional. InterMix 11.3 tests the Opis Closure 4.5 series; install ``opis/closure:^4.5`` when using this capability.

Unsigned payloads are trusted executable input only. Signing authenticates the producer; it does not sandbox code.

.. code-block:: php

   use Infocyph\InterMix\Serializer\ClosureSerializer;

   $payload = ClosureSerializer::serialize(
       static fn (): string => 'hello',
   );

   $closure = ClosureSerializer::unserialize($payload);
   $result = $runtime->invoke($closure);

Signed mode
-----------

.. code-block:: php

   $serializer = ClosureSerializer::signed($key);
   $payload = $serializer->serialize(static fn () => 'trusted');
   $closure = $serializer->unserialize($payload);

Signed mode applies the configured maximum payload size to the complete envelope on both encoding and decoding. Encoding rejects an oversized serialized body before signing or base64 expansion. Signed parsing validates size and HMAC before deserialization. Keep keys secret and rotate them through the host's normal secret-management process.

InterMix does not implicitly execute serialized payload strings. Deserialize explicitly, then invoke the resulting Closure through the runtime if execution is intended.
