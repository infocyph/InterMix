<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Serializer;

use Closure;
use Infocyph\InterMix\Exceptions\RequirementException;
use InvalidArgumentException;
use Throwable;

use function Opis\Closure\{serialize as opis_serialize, unserialize as opis_unserialize};

final readonly class SignedClosureSerializer
{
    private const string HMAC_ALGORITHM = 'sha3-256';

    private const string PREFIX = 'imxcs2.';

    private const int SIGNATURE_BASE64_BYTES = 44;

    private const int SIGNATURE_BYTES = 32;

    /**
     * Require a non-empty signing key and a positive envelope-size limit in bytes.
     * @throws \InvalidArgumentException
     */
    public function __construct(
        #[\SensitiveParameter]
        private string $key,
        private int $maxPayloadSize = ClosureSerializer::DEFAULT_MAX_PAYLOAD_SIZE,
    ) {
        if ($this->key === '') {
            throw new InvalidArgumentException('Closure signing key cannot be empty.');
        }
        if ($this->maxPayloadSize < 1) {
            throw new InvalidArgumentException('Maximum Closure payload size must be positive.');
        }
    }

    /**
     * Encode a size-bounded closure with an HMAC signature covering its serialized body.
     * @throws \InvalidArgumentException
     * @throws \Infocyph\InterMix\Exceptions\RequirementException
     */
    public function serialize(Closure $closure): string
    {
        self::requireOpis();
        $serialized = opis_serialize($closure);
        $encodedBodyBudget = $this->maxPayloadSize - strlen(self::PREFIX) - self::SIGNATURE_BASE64_BYTES - 1;
        if ($encodedBodyBudget < 0 || strlen($serialized) > intdiv($encodedBodyBudget, 4) * 3) {
            throw new InvalidArgumentException('Signed Closure payload exceeds the configured size limit.');
        }

        $signature = hash_hmac(self::HMAC_ALGORITHM, $serialized, $this->key, true);

        return self::PREFIX . base64_encode($signature) . '.' . base64_encode($serialized);
    }

    /**
     * Enforce the envelope-size bound and verify its HMAC before executing closure deserialization.
     * @throws \InvalidArgumentException
     * @throws \Infocyph\InterMix\Exceptions\RequirementException
     */
    public function unserialize(string $payload): Closure
    {
        if (strlen($payload) > $this->maxPayloadSize) {
            throw new InvalidArgumentException('Signed Closure payload exceeds the configured size limit.');
        }
        if (!str_starts_with($payload, self::PREFIX)) {
            throw new InvalidArgumentException('Signed InterMix Closure payload expected.');
        }

        $envelope = substr($payload, strlen(self::PREFIX));
        $separator = strpos($envelope, '.');
        if ($separator === false) {
            throw new InvalidArgumentException('Invalid signed Closure payload format.');
        }

        $signature = base64_decode(substr($envelope, 0, $separator), true);
        $serialized = base64_decode(substr($envelope, $separator + 1), true);
        if ($signature === false || strlen($signature) !== self::SIGNATURE_BYTES || $serialized === false || $serialized === '') {
            throw new InvalidArgumentException('Invalid signed Closure payload encoding.');
        }

        $expected = hash_hmac(self::HMAC_ALGORITHM, $serialized, $this->key, true);
        if (!hash_equals($expected, $signature)) {
            throw new InvalidArgumentException('Signed Closure payload verification failed.');
        }

        self::requireOpis();

        try {
            $closure = opis_unserialize($serialized);
        } catch (Throwable $throwable) {
            throw new InvalidArgumentException('Invalid signed Closure payload.', previous: $throwable);
        }

        if (!$closure instanceof Closure) {
            throw new InvalidArgumentException('Signed payload did not contain a Closure.');
        }

        return $closure;
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\RequirementException
     */
    private static function requireOpis(): void
    {
        if (!function_exists('Opis\\Closure\\serialize') || !function_exists('Opis\\Closure\\unserialize')) {
            throw new RequirementException(
                'Closure serialization requires the optional opis/closure package (^4.5).',
            );
        }
    }
}
