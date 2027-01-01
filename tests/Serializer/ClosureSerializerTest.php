<?php

declare(strict_types=1);

use Infocyph\InterMix\Serializer\ClosureSerializer;

it('round-trips a Closure', function () {
    $closure = ClosureSerializer::unserialize(
        ClosureSerializer::serialize(static fn(): string => 'ok'),
    );

    expect($closure())->toBe('ok');
});

it('round-trips captured scalars objects and nested data', function () {
    $scalar = 7;
    $object = (object) ['value' => 11];
    $nested = ['items' => [['value' => 13]]];

    $closure = ClosureSerializer::unserialize(ClosureSerializer::serialize(
        static fn(): int => $scalar + $object->value + $nested['items'][0]['value'],
    ));

    expect($closure())->toBe(31);
});

it('recognizes only the unsigned InterMix envelope', function () {
    $payload = ClosureSerializer::serialize(static fn(): null => null);

    expect($payload)->toStartWith('imxc1.')
        ->and(ClosureSerializer::isEnvelope($payload))->toBeTrue()
        ->and(ClosureSerializer::isEnvelope('not-a-payload'))->toBeFalse()
        ->and(ClosureSerializer::isEnvelope('imxcs2.signature.payload'))->toBeFalse();
});

it('rejects missing malformed and non-Closure payloads', function (string $payload) {
    expect(fn() => ClosureSerializer::unserialize($payload))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'missing envelope' => 'not-a-payload',
    'empty body' => 'imxc1.',
    'invalid base64' => 'imxc1.*',
    'ordinary serialized value' => 'imxc1.' . base64_encode(serialize(['value'])),
]);

it('round-trips a signed Closure', function () {
    $serializer = ClosureSerializer::signed(random_bytes(32));
    $payload = $serializer->serialize(static fn(int $value): int => $value * 2);
    $closure = $serializer->unserialize($payload);

    expect($payload)->toStartWith('imxcs2.')
        ->and($closure(6))->toBe(12);
});

it('enforces the complete signed envelope size in both directions', function () {
    $captured = str_repeat('x', 1024);
    $closure = static fn(): string => $captured;
    $key = random_bytes(32);
    $payload = ClosureSerializer::signed($key)->serialize($closure);
    $limit = strlen($payload);
    $exact = ClosureSerializer::signed($key, $limit);
    $encoded = $exact->serialize($closure);

    expect(strlen($encoded))->toBe($limit)
        ->and(($exact->unserialize($encoded))())->toBe($captured);

    $tooSmall = ClosureSerializer::signed($key, $limit - 1);
    expect(fn(): string => $tooSmall->serialize($closure))
        ->toThrow(InvalidArgumentException::class, 'exceeds the configured size limit')
        ->and(fn(): Closure => $tooSmall->unserialize($payload))
        ->toThrow(InvalidArgumentException::class, 'exceeds the configured size limit')
        ->and(fn(): string => ClosureSerializer::signed($key, 1)->serialize($closure))
        ->toThrow(InvalidArgumentException::class, 'exceeds the configured size limit');
});

it('rejects an empty signing key', function () {
    expect(fn() => ClosureSerializer::signed(''))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects a wrong signing key and tampering', function () {
    $serializer = ClosureSerializer::signed(random_bytes(32));
    $payload = $serializer->serialize(static fn(): string => 'safe');
    $parts = explode('.', $payload, 3);
    if (count($parts) !== 3 || $parts[2] === '') {
        throw new RuntimeException('Expected a complete signed closure envelope.');
    }
    $parts[2] = ($parts[2][0] === 'A' ? 'B' : 'A') . substr($parts[2], 1);
    $tampered = implode('.', $parts);

    expect(fn() => ClosureSerializer::signed(random_bytes(32))->unserialize($payload))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => $serializer->unserialize($tampered))
        ->toThrow(InvalidArgumentException::class);
});

it('keeps signed and unsigned envelopes separate', function () {
    $unsigned = ClosureSerializer::serialize(static fn(): null => null);
    $signedSerializer = ClosureSerializer::signed(random_bytes(32));
    $signed = $signedSerializer->serialize(static fn(): null => null);

    expect(fn() => $signedSerializer->unserialize($unsigned))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => ClosureSerializer::unserialize($signed))
        ->toThrow(InvalidArgumentException::class);
});
