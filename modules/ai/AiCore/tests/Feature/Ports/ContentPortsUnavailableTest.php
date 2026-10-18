<?php

declare(strict_types=1);

use AiCore\Contracts\LibrarySegmentPort;
use AiCore\Contracts\SessionKnowledgePort;
use AiCore\Contracts\TopicResolutionPort;
use Edufy\Runtime\CapabilityUnavailable;

// Content-owned reads resolve in the ai app and refuse by capability name without a configured owner client.
it('refuses content-owned reads by name without a configured owner client', function (callable $call, string $capability): void {
    expect($call)->toThrow(CapabilityUnavailable::class, $capability);
})->with([
    'topic by key' => [fn () => app(TopicResolutionPort::class)->resolveByKey('math.fractions'), 'ai.content.topic_resolution.resolve_by_key'],
    'topic by id' => [fn () => app(TopicResolutionPort::class)->resolveById('t-1'), 'ai.content.topic_resolution.resolve_by_id'],
    'session knowledge' => [fn () => app(SessionKnowledgePort::class)->forTopic('t-1', null, null), 'ai.content.session_knowledge.for_topic'],
    'library segment' => [fn () => app(LibrarySegmentPort::class)->resolveForTopic('t-1'), 'ai.content.library_segment.resolve_for_topic'],
]);
