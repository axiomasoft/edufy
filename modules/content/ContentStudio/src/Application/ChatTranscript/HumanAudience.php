<?php

declare(strict_types=1);

namespace ContentStudio\Application\ChatTranscript;

use ContentStudio\Application\Ports\Platform\ScopeLevelDescriptor;
use ContentStudio\Contracts\KbContext;
use DateTimeImmutable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Illuminate\Support\Str;
use SensitiveParameter;

/** Current human audience facts. Agent KB applicability and caller IDs grant nothing. */
final readonly class HumanAudience
{
    public function __construct(private WireClient $identity, private WireClient $school,
        private WireClient $platform) {}

    /** @return array{context:KbContext,levels:list<ScopeLevelDescriptor>,proof:string} */
    public function current(string $actor, string $learner, string $school, string $class, #[SensitiveParameter] string $credential): array
    {
        return $this->resolve($actor, $learner, $school, $class, $credential, 'community', 'content.transcript.visibility');
    }

    /** @return array{context:KbContext,levels:list<ScopeLevelDescriptor>,proof:string} */
    public function student(string $actor, string $learner, string $school, string $class, #[SensitiveParameter] string $credential): array
    {
        if ($actor !== $learner) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return $this->resolve($actor, $learner, $school, $class, $credential, 'ai', 'content.passages.read');
    }

    /** @return array{context:KbContext,levels:list<ScopeLevelDescriptor>,proof:string} */
    private function resolve(string $actor, string $learner, string $school, string $class, #[SensitiveParameter] string $credential,
        string $audience, string $purpose): array
    {
        foreach ([$actor, $learner, $school, $class] as $id) {
            if (! Str::isUuid($id)) {
                throw new WireException(ErrorCode::Forbidden);
            }
        }

        if ($credential === '') {
            throw new WireException(ErrorCode::Forbidden);
        }
        $principal = $this->call($this->identity, 'identity.principals.validate', ['audience' => $audience],
            null, 'identity', 'principals.validate', $credential);
        $expires = $principal['expires_at'] ?? null;

        if (($principal['account_id'] ?? null) !== $actor || ! is_string($expires)
            || new DateTimeImmutable($expires) <= new DateTimeImmutable) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $ids = array_values(array_unique([$actor, $learner]));
        $resolved = $this->call($this->identity, 'identity.principal.resolve', ['account_ids' => $ids],
            null, 'identity', 'principal.resolve');
        $accounts = $resolved['accounts'] ?? null;

        if (! is_array($accounts) || count($accounts) !== count($ids)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $checked = [];
        foreach ($accounts as $row) {
            $id = is_array($row) ? ($row['account_id'] ?? null) : null;

            if (! is_string($id) || ! in_array($id, $ids, true) || isset($checked[$id])
                || ($row['canonical_id'] ?? null) !== $id || ($row['exists'] ?? null) !== true
                || ($row['status'] ?? null) !== 'active' || ($row['writable'] ?? null) !== true) {
                throw new WireException(ErrorCode::Forbidden);
            }
            $checked[$id] = $row;
        }
        $ageFacts = $checked[$learner]['age'] ?? null;
        $age = is_array($ageFacts) ? ($ageFacts['years'] ?? null) : null;

        if (! is_int($age) || $age < 0) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $viewer = $this->membership($actor, $school, $purpose);
        $subject = $actor === $learner ? $viewer : $this->membership($learner, $school, $purpose);

        if (($subject['student'] ?? null) !== true) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $enrollment = $this->call($this->school, 'school.enrollment.verify',
            ['school_id' => $school, 'student_ids' => [$learner]], $school, 'school', 'enrollment.verify');
        $students = $enrollment['students'] ?? null;
        $student = is_array($students) && count($students) === 1 ? $students[0] : null;

        if (! is_array($student) || ($student['student_id'] ?? null) !== $learner
            || ($student['enrolled'] ?? null) !== true || ! is_array($student['class_ids'] ?? null)
            || ! in_array($class, $student['class_ids'], true)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $structure = $this->call($this->school, 'school.structure.read',
            ['school_id' => $school, 'class_ids' => [$class], 'include' => ['school', 'classes']],
            $school, 'school', 'structure.read');
        $schoolFacts = $structure['school'] ?? null;
        $classes = $structure['classes'] ?? null;
        $classFacts = is_array($classes) && count($classes) === 1 ? $classes[0] : null;

        if (! is_array($schoolFacts) || ($schoolFacts['id'] ?? null) !== $school
            || ($schoolFacts['is_active'] ?? null) !== true || ! is_array($classFacts)
            || ($classFacts['id'] ?? null) !== $class || ($classFacts['school_id'] ?? null) !== $school
            || ($classFacts['is_active'] ?? null) !== true || ($classFacts['year_is_current'] ?? null) !== true) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $relationship = null;

        if ($actor === $learner && ($viewer['student'] ?? null) === true) {
            $relationship = 'self';
        } elseif (($viewer['parent'] ?? null) === true) {
            $guardianship = $this->call($this->identity, 'identity.guardianship.read',
                ['parent_id' => $actor, 'student_ids' => [$learner]], null, 'identity', 'guardianship.read');
            $links = $guardianship['links'] ?? null;
            $link = is_array($links) && count($links) === 1 ? $links[0] : null;

            if (is_array($link) && ($link['parent_id'] ?? null) === $actor && ($link['student_id'] ?? null) === $learner) {
                $relationship = $link;
            }
        }
        $homeroom = $viewer['homeroom_class_ids'] ?? [];
        $teaching = $viewer['teaching_class_ids'] ?? [];

        if (! is_array($homeroom) || ! is_array($teaching)) {
            throw new WireException(ErrorCode::Forbidden);
        }

        if ($relationship === null && ($viewer['staff_verified'] ?? null) === true
            && in_array($class, [...$homeroom, ...$teaching], true)) {
            $relationship = 'assigned-teacher';
        }

        if ($relationship === null) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $rows = $this->call($this->platform, 'platform.scope_level_registry.active_levels_for',
            ['resolver' => 'kb'], null, 'platform', 'scope_level_registry.active_levels_for');

        if (! array_is_list($rows) || $rows === []) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $levels = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_string($row['key'] ?? null) || ! is_int($row['precedence'] ?? null)
                || ! array_key_exists('carrier_table', $row)
                || ($row['carrier_table'] !== null && ! is_string($row['carrier_table']))) {
                throw new WireException(ErrorCode::Forbidden);
            }
            $levels[] = new ScopeLevelDescriptor($row['key'], $row['precedence'], $row['carrier_table']);
        }
        $carriers = ['org_schools' => $school, 'org_classes' => $class,
            'org_countries' => $schoolFacts['country_id'] ?? null, 'org_regions' => $schoolFacts['region_id'] ?? null];
        $scopes = [];
        foreach ($levels as $level) {
            if ($level->carrierTable === null) {
                continue;
            }

            if (! array_key_exists($level->carrierTable, $carriers)) {
                throw new WireException(ErrorCode::Forbidden);
            }
            $id = $carriers[$level->carrierTable];

            if ($id !== null && (! is_string($id) || ! Str::isUuid($id))) {
                throw new WireException(ErrorCode::Forbidden);
            }
            $scopes[$level->key] = $id;
        }

        if (new DateTimeImmutable($expires) <= new DateTimeImmutable) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return ['context' => new KbContext($scopes, $age), 'levels' => $levels,
            'proof' => hash('sha256', json_encode([$checked, $viewer, $subject, $relationship, $student,
                $schoolFacts, $classFacts, $levels, $principal, $audience, $purpose], JSON_THROW_ON_ERROR))];
    }

    /** @return array<array-key,mixed> */
    private function membership(string $actor, string $school, string $purpose): array
    {
        $result = $this->call($this->school, 'school.actor_context.resolve',
            ['actor_id' => $actor, 'school_id' => $school, 'permissions' => [], 'purpose' => $purpose],
            $school, 'school', 'school.actor_context.resolve');
        $rows = $result['memberships'] ?? null;
        $row = is_array($rows) && count($rows) === 1 ? $rows[0] : null;

        if (($result['actor_id'] ?? null) !== $actor || ! is_array($row) || ($row['school_id'] ?? null) !== $school) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return $row;
    }

    /** @param array<string,mixed> $payload
     * @return array<array-key,mixed> */
    private function call(WireClient $client, string $operation, array $payload, ?string $school,
        string $owner, string $purpose, #[SensitiveParameter] ?string $credential = null): array
    {
        $reply = $client->call($operation, $payload, new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => $school === null ? 'platform' : 'school', 'owner' => $owner, 'id' => $school, 'purpose' => $purpose],
            actorCredential: $credential));
        $body = is_array($reply->data) ? ($reply->data['result'] ?? null) : null;

        if (! $reply->ok() || $reply->pending() || ! is_array($body)) {
            throw new WireException(in_array($reply->error, [ErrorCode::Forbidden, ErrorCode::Unauthenticated], true)
                ? ErrorCode::Forbidden : ErrorCode::Unavailable);
        }

        return $body;
    }
}
