<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Clients\Identity;

use AiCore\Application\Ports\Identity\AgeBand;
use AiCore\Application\Ports\Identity\StudentAgeReader;
use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;

/** C4.2 B2c-age: age facts (minor flag, band, years) come from identity.student_age_reader.*; an unanswered read fails closed. */
final readonly class HttpStudentAgeReader implements StudentAgeReader
{
    /** @param Closure(string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function isMinor(string $studentId): ?bool
    {
        $minor = $this->read('is_minor', ['student_id' => $studentId]);
        if ($minor !== null && ! is_bool($minor)) {
            throw $this->unavailable('is_minor', 'contract_violation');
        }

        return $minor;
    }

    public function ageBand(string $userId): AgeBand
    {
        $band = $this->read('age_band', ['user_id' => $userId]);
        $value = is_string($band) ? AgeBand::tryFrom($band) : null;

        return $value ?? throw $this->unavailable('age_band', 'contract_violation');
    }

    public function ageYears(string $userId): ?int
    {
        $years = $this->read('age_years', ['user_id' => $userId]);
        if ($years !== null && ! is_int($years)) {
            throw $this->unavailable('age_years', 'contract_violation');
        }

        return $years;
    }

    /** @param array<string, mixed> $payload */
    private function read(string $operation, array $payload): mixed
    {
        $result = $this->client->call('identity.student_age_reader.'.$operation, $payload, ($this->context)('student_age_reader.'.$operation));
        if (! $result->ok() || ! is_array($result->data) || ! array_key_exists('result', $result->data)) {
            throw $this->unavailable($operation, ($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }

        return $result->data['result'];
    }

    private function unavailable(string $operation, string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable('ai.identity.student_age_reader.'.$operation, 'identity', 'wire:'.$reason);
    }
}
