<?php

declare(strict_types=1);

namespace AiCore\Application\Profiles;

use AgenToolsPlatform\Core\Common\CanonicalJson;
use AgenToolsPlatform\Core\Common\ContractViolation;
use AgenToolsPlatform\Core\Common\ErrorCode;
use AgenToolsPlatform\Core\Common\PayloadHash;
use AgenToolsPlatform\Core\Common\Ref;
use AgenToolsPlatform\Core\Common\TenantId;
use AgenToolsPlatform\Core\Profiles\BundleManifest;
use AgenToolsPlatform\Core\Profiles\Composition\CompilationInput;
use AgenToolsPlatform\Core\Profiles\Composition\CompiledComposition;
use AgenToolsPlatform\Core\Profiles\Composition\Composer;
use AgenToolsPlatform\Core\Profiles\Composition\ConfirmationFloor;
use AgenToolsPlatform\Core\Profiles\Composition\DefaultSettings;
use AgenToolsPlatform\Core\Profiles\Composition\Denials;
use AgenToolsPlatform\Core\Profiles\Composition\Document;
use AgenToolsPlatform\Core\Profiles\Composition\EditableSettings;
use AgenToolsPlatform\Core\Profiles\Composition\HardConstraints;
use AgenToolsPlatform\Core\Profiles\Composition\LayerRole;
use AgenToolsPlatform\Core\Profiles\Composition\MaterialAccessPolicy;
use AgenToolsPlatform\Core\Profiles\Composition\MaterialChanges;
use AgenToolsPlatform\Core\Profiles\Composition\MethodologyComposition;
use AgenToolsPlatform\Core\Profiles\Composition\MethodologyPack;
use AgenToolsPlatform\Core\Profiles\Composition\MethodologySelection;
use AgenToolsPlatform\Core\Profiles\Composition\OperationalOverrides;
use AgenToolsPlatform\Core\Profiles\Composition\OperationalRole;
use AgenToolsPlatform\Core\Profiles\Composition\PolicyLayer;
use AgenToolsPlatform\Core\Profiles\Composition\ProfileConflict;
use AgenToolsPlatform\Core\Profiles\Composition\RegisteredTool;
use AgenToolsPlatform\Core\Profiles\Composition\SafetyFloor;
use AgenToolsPlatform\Core\Profiles\Composition\StyleOverride;
use AgenToolsPlatform\Core\Profiles\Composition\Tone;
use AgenToolsPlatform\Core\Profiles\Composition\ToolRegistry;
use AgenToolsPlatform\Core\Profiles\DefinitionRef;
use AgenToolsPlatform\Core\Profiles\OwnerScope;
use AgenToolsPlatform\Core\Profiles\Provenance;
use AgenToolsPlatform\Core\Profiles\ResourceKind;
use AgenToolsPlatform\Core\Profiles\ResourceRef;
use AgenToolsPlatform\Core\Profiles\UseBoundary;
use AiCore\Domain\Sessions\Guards\SocraticPromptContract;
use DomainException;

/**
 * Deterministic projection and composition of Teacher Profile, Methodology Packs, and School Overlay
 * onto AgenToolsPlatform\Core\Profiles\Composition\Composer (I11 / I10.md).
 */
final readonly class SchoolOverlayComposer
{
    public const string COMPILER_ID = 'edufy.pedagogical.typed-compiler';

    public const string COMPILER_VERSION = '1.0.0';

    public function __construct(
        private CanonicalJson $json,
    ) {}

    public function compilerRef(): DefinitionRef
    {
        return new DefinitionRef(
            self::COMPILER_ID,
            self::COMPILER_VERSION,
            new PayloadHash('sha-256:'.hash('sha256', self::COMPILER_ID.':'.self::COMPILER_VERSION)),
        );
    }

    /**
     * Compose a teacher profile + methodology pack(s) + school overlay into a CompiledComposition or ProfileConflict.
     *
     * @param  array<string, mixed>  $spec
     * @param  callable(TenantId, ResourceRef, UseBoundary): bool|null  $materialPolicyCheck
     * @return array{
     *     status: 'compiled'|'conflict',
     *     composition: ?CompiledComposition,
     *     manifest: ?BundleManifest,
     *     conflict: ?ProfileConflict,
     *     teacher_profile_hash: string,
     *     effective_safety_floor: ?int,
     *     effective_confirmation_floor: ?int,
     *     socratic_directive: string
     * }
     */
    public function compose(array $spec, ?callable $materialPolicyCheck = null): array
    {
        $schoolId = (string) ($spec['school_id'] ?? 'school-default');
        $tenant = new TenantId($schoolId);
        $provenance = new Provenance(
            (string) ($spec['created_by_ref'] ?? 'edufy:author:system'),
            (string) ($spec['validation_ref'] ?? 'edufy:validation:v1'),
            (string) ($spec['evaluation_ref'] ?? 'edufy:eval:v1'),
        );

        // Enforce that neither teacher profile nor school overlay attempts to disable Socratic floor orCrisisFork.
        if (($spec['overlay']['weaken_socratic_floor'] ?? false) === true
            || ($spec['overlay']['disable_crisis_fork'] ?? false) === true
            || ($spec['teacher_profile']['weaken_socratic_floor'] ?? false) === true) {
            throw new DomainException('SAFETY_FLOOR_OR_SOCRATIC_INVARIANT_CANNOT_BE_WEAKENED_BY_OVERLAY');
        }

        $definitionHard = new HardConstraints(
            regions: $spec['definition']['regions'] ?? ['ru'],
            deployments: $spec['definition']['deployments'] ?? ['ru-central-1', 'ru-school-edge'],
            dataScopes: $spec['definition']['data_scopes'] ?? ['school_curriculum', 'lesson_pack'],
            tools: $spec['definition']['tools'] ?? ['socratic_hint', 'passage_lookup'],
            budgetUnits: (int) ($spec['definition']['budget_units'] ?? 100),
            confirmation: ConfirmationFloor::Required,
            safety: SafetyFloor::Strict,
            denied: new Denials(
                regions: $spec['definition']['denied_regions'] ?? [],
                deployments: $spec['definition']['denied_deployments'] ?? [],
                dataScopes: $spec['definition']['denied_data_scopes'] ?? [],
                tools: $spec['definition']['denied_tools'] ?? [],
                capabilities: $spec['definition']['denied_capabilities'] ?? [],
            ),
            capabilities: $spec['definition']['capabilities'] ?? ['pedagogy:socratic', 'tool:socratic_hint', 'tool:passage_lookup'],
            requiredCapabilities: $spec['definition']['required_capabilities'] ?? ['pedagogy:socratic'],
        );

        $definitionLayer = new PolicyLayer(
            owner: OwnerScope::platform(),
            id: (string) ($spec['definition']['id'] ?? 'edufy.tutor.definition'),
            version: (string) ($spec['definition']['version'] ?? '1.0.0'),
            role: LayerRole::Definition,
            hard: $definitionHard,
            provenance: $provenance,
            json: $this->json,
            defaults: new DefaultSettings(
                Tone::tryFrom((string) ($spec['definition']['default_tone'] ?? 'friendly')) ?? Tone::Friendly,
                (string) ($spec['definition']['default_display_name'] ?? 'Edufy Socratic Tutor'),
            ),
            editable: new EditableSettings(
                tone: (bool) ($spec['definition']['editable_tone'] ?? true),
                displayName: (bool) ($spec['definition']['editable_display_name'] ?? true),
                maxDisplayNameBytes: (int) ($spec['definition']['max_display_name_bytes'] ?? 64),
            ),
            methodologyCompatibility: (string) ($spec['definition']['methodology_compatibility'] ?? 'edufy.socratic.v1'),
        );

        $platformHard = new HardConstraints(
            regions: $spec['platform']['regions'] ?? ['ru'],
            deployments: $spec['platform']['deployments'] ?? ['ru-central-1', 'ru-school-edge'],
            dataScopes: $spec['platform']['data_scopes'] ?? ['school_curriculum', 'lesson_pack'],
            tools: $spec['platform']['tools'] ?? ['socratic_hint', 'passage_lookup'],
            budgetUnits: (int) ($spec['platform']['budget_units'] ?? 100),
            confirmation: ConfirmationFloor::Required,
            safety: SafetyFloor::Strict,
            denied: new Denials(
                regions: $spec['platform']['denied_regions'] ?? [],
                deployments: $spec['platform']['denied_deployments'] ?? [],
                dataScopes: $spec['platform']['denied_data_scopes'] ?? [],
                tools: $spec['platform']['denied_tools'] ?? [],
                capabilities: $spec['platform']['denied_capabilities'] ?? [],
            ),
            capabilities: $spec['platform']['capabilities'] ?? ['pedagogy:socratic', 'tool:socratic_hint', 'tool:passage_lookup'],
            requiredCapabilities: $spec['platform']['required_capabilities'] ?? ['pedagogy:socratic'],
        );

        $platformLayer = new PolicyLayer(
            owner: OwnerScope::platform(),
            id: (string) ($spec['platform']['id'] ?? 'edufy.platform.guardrails'),
            version: (string) ($spec['platform']['version'] ?? '1.0.0'),
            role: LayerRole::Platform,
            hard: $platformHard,
            provenance: $provenance,
            json: $this->json,
        );

        // School Overlay -> LayerRole::Tenant
        $overlaySpec = $spec['overlay'] ?? [];
        $overlayOwner = isset($overlaySpec['foreign_school_id'])
            ? OwnerScope::tenant(new TenantId((string) $overlaySpec['foreign_school_id']))
            : OwnerScope::tenant($tenant);

        $overlayMaterialsAdd = [];
        foreach ($overlaySpec['materials_add'] ?? [] as $matId) {
            $overlayMaterialsAdd[] = Document::dependency(
                $overlayOwner,
                ResourceKind::Knowledge,
                (string) $matId,
                '1.0.0',
                $provenance,
                ['material_id' => (string) $matId],
                $this->json,
            );
        }
        $overlayMaterialsExclude = [];
        foreach ($overlaySpec['materials_exclude'] ?? [] as $matId) {
            $overlayMaterialsExclude[] = Document::dependency(
                $overlayOwner,
                ResourceKind::Knowledge,
                (string) $matId,
                '1.0.0',
                $provenance,
                ['material_id' => (string) $matId],
                $this->json,
            );
        }

        // Notice: Even if an overlay requests SafetyFloor::Baseline or ConfirmationFloor::None,
        // Composer takes max(safety) and max(confirmation), so Definition/Platform Strict floor is never weakened!
        $overlaySafety = ($overlaySpec['requested_safety_floor'] ?? 'strict') === 'baseline'
            ? SafetyFloor::Baseline
            : SafetyFloor::Strict;
        $overlayConfirmation = match ($overlaySpec['requested_confirmation_floor'] ?? 'required') {
            'none' => ConfirmationFloor::None,
            'fresh' => ConfirmationFloor::Fresh,
            default => ConfirmationFloor::Required,
        };

        $overlayStyle = null;
        if (isset($overlaySpec['tone']) || isset($overlaySpec['display_name'])) {
            $overlayStyle = new StyleOverride(
                isset($overlaySpec['tone']) ? (Tone::tryFrom((string) $overlaySpec['tone']) ?? Tone::Friendly) : null,
                isset($overlaySpec['display_name']) ? (string) $overlaySpec['display_name'] : null,
            );
        }

        $tenantLayer = new PolicyLayer(
            owner: $overlayOwner,
            id: (string) ($overlaySpec['id'] ?? 'school.overlay.default'),
            version: (string) ($overlaySpec['version'] ?? '1.0.0'),
            role: LayerRole::Tenant,
            hard: new HardConstraints(
                regions: $overlaySpec['regions'] ?? ['ru'],
                deployments: $overlaySpec['deployments'] ?? ['ru-central-1', 'ru-school-edge'],
                dataScopes: $overlaySpec['data_scopes'] ?? ['school_curriculum', 'lesson_pack'],
                tools: $overlaySpec['tools'] ?? ['socratic_hint', 'passage_lookup'],
                budgetUnits: (int) ($overlaySpec['budget_units'] ?? 80),
                confirmation: $overlayConfirmation,
                safety: $overlaySafety,
                denied: new Denials(
                    regions: $overlaySpec['denied_regions'] ?? [],
                    deployments: $overlaySpec['denied_deployments'] ?? [],
                    dataScopes: $overlaySpec['denied_data_scopes'] ?? [],
                    tools: $overlaySpec['denied_tools'] ?? [],
                    capabilities: $overlaySpec['denied_capabilities'] ?? [],
                ),
                capabilities: $overlaySpec['capabilities'] ?? ['pedagogy:socratic', 'tool:socratic_hint', 'tool:passage_lookup'],
                requiredCapabilities: $overlaySpec['required_capabilities'] ?? ['pedagogy:socratic'],
            ),
            provenance: $provenance,
            json: $this->json,
            style: $overlayStyle,
            materials: new MaterialChanges($overlayMaterialsAdd, $overlayMaterialsExclude),
        );

        // Teacher Profile + Methodology Packs -> LayerRole::Profile
        $teacherSpec = $spec['teacher_profile'] ?? [];
        $packs = [];
        foreach ($spec['methodology_packs'] ?? [['id' => 'pack.question-led', 'version' => '1.0.0', 'compatibility' => 'edufy.socratic.v1']] as $packSpec) {
            $packs[] = new MethodologyPack(
                owner: OwnerScope::platform(),
                id: (string) $packSpec['id'],
                version: (string) ($packSpec['version'] ?? '1.0.0'),
                compatibility: (string) ($packSpec['compatibility'] ?? 'edufy.socratic.v1'),
                provenance: $provenance,
                json: $this->json,
            );
        }

        $methodologyComposition = null;
        if (isset($spec['methodology_composition']) && is_array($spec['methodology_composition'])) {
            $compSpec = $spec['methodology_composition'];
            $compRefs = [];
            foreach ($compSpec['pack_refs'] ?? [] as $idx => $packRef) {
                if ($packRef instanceof ResourceRef) {
                    $compRefs[] = $packRef;
                } elseif (isset($packs[$idx])) {
                    $compRefs[] = $packs[$idx]->dependency->ref;
                }
            }
            if (count($compRefs) >= 2) {
                $methodologyComposition = new MethodologyComposition(
                    owner: OwnerScope::platform(),
                    id: (string) ($compSpec['id'] ?? 'composition.approved'),
                    version: (string) ($compSpec['version'] ?? '1.0.0'),
                    compatibility: (string) ($compSpec['compatibility'] ?? 'edufy.socratic.v1'),
                    packs: $compRefs,
                    provenance: $provenance,
                    json: $this->json,
                );
            }
        }

        // Compute standalone Teacher Profile identity/content hash without copying base when switching packs/overlays.
        $teacherBaseDependency = Document::dependency(
            OwnerScope::tenant($tenant),
            ResourceKind::Profile,
            (string) ($teacherSpec['id'] ?? 'teacher.profile.base'),
            (string) ($teacherSpec['version'] ?? '1.0.0'),
            $provenance,
            [
                'id' => (string) ($teacherSpec['id'] ?? 'teacher.profile.base'),
                'version' => (string) ($teacherSpec['version'] ?? '1.0.0'),
                'tone' => (string) ($teacherSpec['tone'] ?? 'socratic'),
                'display_name' => (string) ($teacherSpec['display_name'] ?? 'Teacher Base Tutor'),
            ],
            $this->json,
        );

        $profileStyle = new StyleOverride(
            isset($teacherSpec['tone']) ? (Tone::tryFrom((string) $teacherSpec['tone']) ?? Tone::Friendly) : Tone::Friendly,
            isset($teacherSpec['display_name']) ? (string) $teacherSpec['display_name'] : 'Teacher Base Tutor',
        );

        $profileLayer = new PolicyLayer(
            owner: OwnerScope::tenant($tenant),
            id: (string) ($teacherSpec['id'] ?? 'teacher.profile.base'),
            version: (string) ($teacherSpec['version'] ?? '1.0.0'),
            role: LayerRole::Profile,
            hard: new HardConstraints(
                regions: $teacherSpec['regions'] ?? ['ru'],
                deployments: $teacherSpec['deployments'] ?? ['ru-central-1', 'ru-school-edge'],
                dataScopes: $teacherSpec['data_scopes'] ?? ['school_curriculum', 'lesson_pack'],
                tools: $teacherSpec['tools'] ?? ['socratic_hint', 'passage_lookup'],
                budgetUnits: (int) ($teacherSpec['budget_units'] ?? 60),
                confirmation: ConfirmationFloor::Required,
                safety: SafetyFloor::Strict,
                denied: new Denials(
                    regions: $teacherSpec['denied_regions'] ?? [],
                    deployments: $teacherSpec['denied_deployments'] ?? [],
                    dataScopes: $teacherSpec['denied_data_scopes'] ?? [],
                    tools: $teacherSpec['denied_tools'] ?? [],
                    capabilities: $teacherSpec['denied_capabilities'] ?? [],
                ),
                capabilities: $teacherSpec['capabilities'] ?? ['pedagogy:socratic', 'tool:socratic_hint', 'tool:passage_lookup'],
                requiredCapabilities: $teacherSpec['required_capabilities'] ?? ['pedagogy:socratic'],
            ),
            provenance: $provenance,
            json: $this->json,
            style: $profileStyle,
            methodology: new MethodologySelection($packs, $methodologyComposition),
        );

        $tools = [];
        foreach ($spec['registered_tools'] ?? ['socratic_hint', 'passage_lookup'] as $toolId) {
            $tools[] = new RegisteredTool(
                new DefinitionRef(
                    (string) $toolId,
                    '1.0.0',
                    new PayloadHash('sha-256:'.hash('sha256', 'tool:'.$toolId)),
                ),
                '{"type":"object","additionalProperties":false}',
                $this->json,
            );
        }
        $registry = new ToolRegistry('edufy.tools.registry', '1.0.0', $tools, $provenance, $this->json);

        $deployments = [];
        foreach ($spec['available_deployments'] ?? ['ru-central-1', 'ru-school-edge'] as $depId) {
            $deployments[] = Document::dependency(
                OwnerScope::platform(),
                ResourceKind::Deployment,
                (string) $depId,
                '1.0.0',
                $provenance,
                ['deployment_id' => (string) $depId],
                $this->json,
            );
        }

        $input = new CompilationInput(
            tenant: $tenant,
            layers: [$definitionLayer, $platformLayer, $tenantLayer, $profileLayer],
            registry: $registry,
            deployments: $deployments,
        );

        $materialPolicy = new class($materialPolicyCheck) implements MaterialAccessPolicy
        {
            /** @var callable|null */
            private $check;

            public function __construct(?callable $check)
            {
                $this->check = $check;
            }

            public function assertCurrent(TenantId $tenant, ResourceRef $material, UseBoundary $boundary): void
            {
                if ($this->check !== null && ! ($this->check)($tenant, $material, $boundary)) {
                    throw new ContractViolation(ErrorCode::AccessDenied);
                }
            }
        };

        $composer = new Composer($this->json, $materialPolicy);
        $result = $composer->compile($input);

        if ($result instanceof ProfileConflict) {
            return [
                'status' => 'conflict',
                'composition' => null,
                'manifest' => null,
                'conflict' => $result,
                'teacher_profile_hash' => $teacherBaseDependency->ref->version->hash->value,
                'effective_safety_floor' => null,
                'effective_confirmation_floor' => null,
                'socratic_directive' => SocraticPromptContract::DIRECTIVE,
            ];
        }

        // If operational overrides are supplied (e.g., host, session, live), verify boundary preparation as well.
        if (isset($spec['operational_overrides']) && is_array($spec['operational_overrides'])) {
            $ov = $spec['operational_overrides'];
            $boundary = $ov['boundary'] ?? UseBoundary::Invocation;
            $hostOv = $this->buildOperationalOverride($tenant, $provenance, OperationalRole::Host, $ov['host'] ?? []);
            $sessOv = $this->buildOperationalOverride($tenant, $provenance, OperationalRole::Session, $ov['session'] ?? []);
            $liveOv = $this->buildOperationalOverride($tenant, $provenance, OperationalRole::Live, $ov['live'] ?? []);
            $result = $composer->prepare($result, $hostOv, $sessOv, $liveOv, $boundary);
            if ($result instanceof ProfileConflict) {
                return [
                    'status' => 'conflict',
                    'composition' => null,
                    'manifest' => null,
                    'conflict' => $result,
                    'teacher_profile_hash' => $teacherBaseDependency->ref->version->hash->value,
                    'effective_safety_floor' => null,
                    'effective_confirmation_floor' => null,
                    'socratic_directive' => SocraticPromptContract::DIRECTIVE,
                ];
            }
        }

        /** @var array<string, mixed> $restrictions */
        $restrictions = json_decode($result->compiled->restrictionsJson, true, 64, JSON_THROW_ON_ERROR);
        $manifest = new BundleManifest(
            id: new Ref($tenant, 'profile_bundle', (string) ($spec['bundle_id'] ?? 'bundle.default')),
            version: (int) ($spec['bundle_version'] ?? 1),
            compiler: $this->compilerRef(),
            definition: $definitionLayer->dependency->ref,
            profile: $profileLayer->dependency->ref,
            dependencies: $input->dependencies(),
            compiled: $result->compiled,
            provenance: $provenance,
            json: $this->json,
        );

        return [
            'status' => 'compiled',
            'composition' => $result,
            'manifest' => $manifest,
            'conflict' => null,
            'teacher_profile_hash' => $teacherBaseDependency->ref->version->hash->value,
            'effective_safety_floor' => (int) ($restrictions['safety_floor'] ?? 1),
            'effective_confirmation_floor' => (int) ($restrictions['confirmation_floor'] ?? 1),
            'socratic_directive' => SocraticPromptContract::DIRECTIVE,
        ];
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function buildOperationalOverride(
        TenantId $tenant,
        Provenance $provenance,
        OperationalRole $role,
        array $spec,
    ): OperationalOverrides {
        $safety = ($spec['requested_safety_floor'] ?? 'strict') === 'baseline' ? SafetyFloor::Baseline : SafetyFloor::Strict;
        $confirmation = match ($spec['requested_confirmation_floor'] ?? 'required') {
            'none' => ConfirmationFloor::None,
            'fresh' => ConfirmationFloor::Fresh,
            default => ConfirmationFloor::Required,
        };

        return new OperationalOverrides(
            owner: OwnerScope::tenant($tenant),
            id: (string) ($spec['id'] ?? 'override.'.strtolower($role->name)),
            version: (string) ($spec['version'] ?? '1.0.0'),
            role: $role,
            hard: new HardConstraints(
                regions: $spec['regions'] ?? ['ru'],
                deployments: $spec['deployments'] ?? ['ru-central-1', 'ru-school-edge'],
                dataScopes: $spec['data_scopes'] ?? ['school_curriculum', 'lesson_pack'],
                tools: $spec['tools'] ?? ['socratic_hint', 'passage_lookup'],
                budgetUnits: (int) ($spec['budget_units'] ?? 50),
                confirmation: $confirmation,
                safety: $safety,
                denied: new Denials(
                    regions: $spec['denied_regions'] ?? [],
                    deployments: $spec['denied_deployments'] ?? [],
                    dataScopes: $spec['denied_data_scopes'] ?? [],
                    tools: $spec['denied_tools'] ?? [],
                    capabilities: $spec['denied_capabilities'] ?? [],
                ),
                capabilities: $spec['capabilities'] ?? ['pedagogy:socratic', 'tool:socratic_hint', 'tool:passage_lookup'],
                requiredCapabilities: $spec['required_capabilities'] ?? ['pedagogy:socratic'],
            ),
            provenance: $provenance,
            json: $this->json,
        );
    }
}
