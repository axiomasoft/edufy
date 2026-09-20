<?php

declare(strict_types=1);

namespace Tests\Arch;

use Clubs\Domain\Enums\ClubStaffVerificationStatus;
use Clubs\Domain\Fsm\ClubVettingMachine;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

final class ClubVettingContractsTest extends TestCase
{
    public function test_enum_equals_frozen_create_check_and_eight_canonical_states(): void
    {
        $expected = ['submitted', 'prescreen', 'prescreen_hold', 'in_review', 'changes_requested', 'approved', 'rejected', 'withdrawn'];
        self::assertSame($expected, array_column(ClubStaffVerificationStatus::cases(), 'value'));
        $path = glob(base_path('Modules/Clubs/database/migrations/*_create_org_club_staff_verifications_table.php'));
        self::assertCount(1, $path);
        $ddl = file_get_contents($path[0]);
        self::assertSame(1, preg_match('/org_club_vetting_status_domain CHECK \(status IN \(([^)]+)\)\)/', $ddl, $match));
        preg_match_all("/'([^']+)'/", $match[1], $values);
        self::assertSame($expected, $values[1]);
        self::assertStringNotContainsString('ClubStaffVerificationStatus', $ddl, 'Historical DDL must not import a mutable enum.');
        self::assertSame(1, preg_match('/org_club_vetting_open_unique ON org_club_staff_verifications \(club_staff_id\) WHERE status NOT IN \(([^)]+)\)/', $ddl, $match));
        preg_match_all("/'([^']+)'/", $match[1], $terminal);
        self::assertSame(['approved', 'rejected', 'withdrawn'], $terminal[1]);
    }

    public function test_machine_has_exact_fourteen_edge_identities_and_canonical_mermaid_topology(): void
    {
        $machine = app(ClubVettingMachine::class);
        $edges = [$machine->creation(), $machine->fastTrackCreation(), ...$machine->transitions()];
        $names = array_map(static fn ($edge): string => $edge->name, $edges);
        self::assertCount(14, $names);
        self::assertCount(14, array_unique($names));
        self::assertEqualsCanonicalizing(array_map(static fn (string $name): string => 'club_vetting.'.$name, ['submit', 'start_prescreen', 'prescreen_allow', 'prescreen_hold', 'prescreen_reject', 'prescreen_resolved_allow', 'prescreen_resolved_reject', 'request_changes', 'resubmit', 'approve', 'reject', 'withdraw', 'fast_track_from_existing', 'revoke']), $names);
        $canonical = file_get_contents(base_path('docs/03_Dev/design/processes/FSM-22_club-staff-vetting.md'));
        preg_match('/```mermaid\s*(.*?)```/s', $canonical, $mermaid);
        preg_match_all('/(\[\*\]|[a-z_]+) --> ([a-z_]+): (club_vetting\.[a-z_]+)/', $mermaid[1], $arrows, PREG_SET_ORDER);
        $expected = array_map(static fn (array $arrow): string => $arrow[1].'|'.$arrow[2].'|'.$arrow[3], $arrows);
        $actual = [];
        foreach ($edges as $edge) {
            self::assertIsString($edge->to, 'FSM-22 has a fixed topology.');
            foreach ((array) $edge->from as $from) {
                $actual[] = $from.'|'.$edge->to.'|'.$edge->name;
            }
        }
        self::assertEqualsCanonicalizing($expected, $actual);
    }

    public function test_registry_exact_name_version_class_fields_and_subscribers_match_d246_and_fsm22(): void
    {
        $document = json_decode(file_get_contents(base_path('Modules/Clubs/resources/events-registry.json')), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('P7', $document['phase']);
        $events = array_values(array_filter($document['events'], static fn (array $event): bool => str_starts_with($event['name'], 'clubs.staff_verification.')));
        self::assertCount(2, $events);
        $uuidFields = array_map(static fn (string $name): array => ['name' => $name, 'type' => 'uuid', 'required' => true], ['user_id', 'club_id', 'club_staff_id', 'verification_id']);
        $expected = [
            ['name' => 'clubs.staff_verification.updated', 'class' => 'Clubs\\Domain\\Events\\ClubStaffVerificationUpdated', 'payload_fields' => [...$uuidFields, ['name' => 'status', 'type' => 'enum', 'required' => true, 'values' => ['submitted', 'prescreen', 'prescreen_hold', 'in_review', 'changes_requested']]]],
            ['name' => 'clubs.staff_verification.resolved', 'class' => 'Clubs\\Domain\\Events\\ClubStaffVerificationResolved', 'payload_fields' => [...$uuidFields, ['name' => 'status', 'type' => 'enum', 'required' => true, 'values' => ['approved', 'rejected', 'withdrawn']], ['name' => 'resolution_kind', 'type' => 'enum', 'required' => true, 'values' => ['approved', 'rejected', 'revoked', 'withdrawn']]]],
        ];
        foreach ($expected as $index => $entry) {
            $entry += ['schema_version' => 1, 'owner_module' => 'Clubs', 'emitters' => ['Clubs'], 'subscribers' => ['notify.route_event'], 'cancellable' => false, 'status' => 'active', 'deprecated_since' => null, 'replaced_by' => null];
            self::assertEquals($entry, $events[$index]);
            self::assertSame($entry['name'], $entry['class']::name());
            self::assertSame(1, $entry['class']::version());
            foreach (['plans/2026.08.06-EDUFY-BUILD/decisions/D246-club-vetting-contract.md', 'docs/03_Dev/design/processes/FSM-22_club-staff-vetting.md'] as $path) {
                $human = file_get_contents(base_path($path));
                self::assertSame(1, preg_match('/^\| '.preg_quote($entry['name'], '/').' \| '.preg_quote($entry['class'], '/').' \| (.*) \|$/m', $human, $row), $path);
                self::assertStringContainsString('status enum', $row[1]);
                if ($index === 0) {
                    self::assertStringContainsString('user_id', $row[1]);
                    self::assertStringContainsString('club_id', $row[1]);
                    self::assertStringContainsString('club_staff_id', $row[1]);
                    self::assertStringContainsString('verification_id', $row[1]);
                } else {
                    self::assertStringContainsString('resolution_kind enum approved/rejected/revoked/withdrawn', $row[1]);
                }
            }
        }
    }

    public function test_clubs_has_no_foreign_files_contingent_models_or_moderation_sql_and_dag_uses_contract_edges(): void
    {
        foreach (File::allFiles(base_path('Modules/Clubs/src')) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            self::assertDoesNotMatchRegularExpression('/\b(?:Files|Contingent)\\\\(?:Domain\\\\Models|Infrastructure|Application)\\\\/', $source, $file->getPathname());
            self::assertDoesNotMatchRegularExpression('/\bmod_[a-z_]+\b|\bModKit\\\\/', $source, $file->getPathname());
        }
        $map = file_get_contents(base_path('docs/03_Dev/design/19_MODULE_MAP.md'));
        preg_match('/```json\s*(\{.*?\})\s*```/s', $map, $json);
        $modules = array_column(json_decode($json[1], true, flags: JSON_THROW_ON_ERROR)['modules'], null, 'name');
        self::assertContains('Files', $modules['Clubs']['depends_on']);
        self::assertContains('Clubs', $modules['Notifications']['depends_on']);
        self::assertNotContains('Notifications', $modules['Clubs']['depends_on']);
        $deptrac = file_get_contents(base_path('deptrac.yaml'));
        self::assertSame(1, preg_match('/^    Clubs: \[([^\]]+)\]$/m', $deptrac, $clubs));
        self::assertSame(1, preg_match('/^    Notifications: \[([^\]]+)\]$/m', $deptrac, $notifications));
        $clubDependencies = array_map('trim', explode(',', $clubs[1]));
        $notificationDependencies = array_map('trim', explode(',', $notifications[1]));
        self::assertContains('FilesContracts', $clubDependencies);
        self::assertContains('ClubsContracts', $notificationDependencies);
        foreach (['Files', 'Contingent', 'Notifications'] as $foreignImplementation) {
            self::assertNotContains($foreignImplementation, $clubDependencies);
        }
    }
}
