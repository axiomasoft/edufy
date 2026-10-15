<?php

declare(strict_types=1);

namespace AiCore\Tests\Support;

use AiCore\Application\Ports\Identity\ConsentRecord;
use AiCore\Application\Ports\Identity\ConsentRequest;
use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Application\Ports\Identity\SchoolMembershipData;
use AiCore\Application\Ports\Identity\SchoolMembershipReader;
use AiCore\Contracts\LibrarySegment;
use AiCore\Contracts\LibrarySegmentPort;
use AiCore\Contracts\TopicRef;
use AiCore\Contracts\TopicResolutionPort;
use Illuminate\Support\Str;

/**
 * C4.2-X3: owner doubles for the facts an interactive AI session reads from other services: school membership and
 * consent (identity) and knowledge topics (content). AiCore binds Unavailable adapters for them until their wiring
 * iterations; tests bind this world instead of creating identity/contingent/content rows. No foreign model, no table.
 */
final class InteractiveWorld implements ConsentService, LibrarySegmentPort, SchoolMembershipReader, TopicResolutionPort
{
    /** @var array<string, array<string, true>> schoolId => studentId set */
    private array $students = [];

    /** @var array<string, ConsentRecord> */
    private array $consents = [];

    /** @var array<string, TopicRef> topicKey => topic */
    private array $topics = [];

    public static function bind(): self
    {
        $world = new self;
        app()->bind(SchoolMembershipReader::class, fn (): self => $world);
        // instance(), not bind(): AiCoreServiceProvider extends ConsentService with ConsentCeilingRelay behind
        // 'ai.identity.consent_ceiling', which is absent from the ai service catalog (gap recorded in C4.2-X3 proposals:
        // revocation must reach ai as an identity event). Relay-dependent cases stay red until then.
        app()->instance(ConsentService::class, $world);
        app()->bind(TopicResolutionPort::class, fn (): self => $world);
        app()->instance(LibrarySegmentPort::class, $world);
        app()->instance(self::class, $world);

        return $world;
    }

    public static function world(): self
    {
        return app()->bound(self::class) ? app(self::class) : self::bind();
    }

    public function enroll(string $schoolId, string $studentId): void
    {
        $this->students[$schoolId][$studentId] = true;
    }

    public function topic(?string $key = null): TopicRef
    {
        $topic = new TopicRef((string) Str::uuid7(), $key ?? 'topic-'.Str::lower(Str::random(10)));

        return $this->topics[$topic->topicKey] = $topic;
    }

    /** A consent decision as identity would hold it (school-scoped when $schoolId is set, platform-scoped otherwise). */
    public function consent(string $actorId, string $studentId, ?string $schoolId, string $type, bool $granted = true): ConsentRecord
    {
        $request = new ConsentRequest(actorId: $actorId, studentId: $studentId, type: $type, scope: $schoolId === null ? ConsentScope::Platform : ConsentScope::School, schoolId: $schoolId, policyVersion: 'test');

        return $this->record($request, $granted);
    }

    public function grant(ConsentRequest $request): ConsentRecord
    {
        return $this->record($request, true);
    }

    public function revoke(ConsentRequest $request): ConsentRecord
    {
        return $this->record($request, false);
    }

    public function current(string $studentId, string $type, ConsentScope $scope, ?string $schoolId): ?ConsentRecord
    {
        return $this->consents[$this->key($studentId, $type, $scope === ConsentScope::School ? $schoolId : null)] ?? null;
    }

    public function currentScoped(string $studentId, string $type, string $scopeType, string $scopeId): ?ConsentRecord
    {
        return $this->consents[$this->key($studentId, $type, $scopeType.':'.$scopeId)] ?? null;
    }

    public function isGranted(string $studentId, string $type, ?string $schoolId = null): bool
    {
        return ($this->consents[$this->key($studentId, $type, $schoolId)] ?? null)?->granted === true;
    }

    public function schoolIds(string $userId): array
    {
        return array_keys(array_filter($this->students, fn (array $ids): bool => isset($ids[$userId])));
    }

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData
    {
        return new SchoolMembershipData(student: isset($this->students[$schoolId][$userId]), parent: false, positions: [], homeroomClassIds: []);
    }

    public function activeStaffUserIds(): array
    {
        return [];
    }

    public function adminDirectorStaffUserIds(): array
    {
        return [];
    }

    public function resolveForTopic(string $topicId): ?LibrarySegment
    {
        return null; // Content reports no published library segment for these topics.
    }

    public function resolveByKey(string $topicKey): ?TopicRef
    {
        return $this->topics[$topicKey] ?? null;
    }

    public function resolveById(string $topicId): ?TopicRef
    {
        foreach ($this->topics as $topic) {
            if ($topic->id === $topicId) {
                return $topic;
            }
        }

        return null;
    }

    private function record(ConsentRequest $request, bool $granted): ConsentRecord
    {
        $scope = $request->scopeType !== null ? $request->scopeType.':'.$request->scopeId : ($request->scope === ConsentScope::School ? $request->schoolId : null);

        return $this->consents[$this->key($request->studentId, $request->type, $scope)] = new ConsentRecord(
            id: (string) Str::uuid7(),
            actorId: $request->actorId,
            studentId: $request->studentId,
            type: $request->type,
            schoolId: $request->schoolId,
            policyVersion: $request->policyVersion,
            granted: $granted,
            grantedAt: now()->toIso8601String(),
        );
    }

    private function key(string $studentId, string $type, ?string $scope): string
    {
        return $studentId.'|'.$type.'|'.($scope ?? '-');
    }
}
