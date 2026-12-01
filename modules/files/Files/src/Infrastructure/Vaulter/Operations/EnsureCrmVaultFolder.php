<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter\Operations;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Files\Infrastructure\Vaulter\EdufyVaulterTenantResolver;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Actions\Nodes\CreateFolderAction;
use Vaulter\Drive\Content\ScanPolicyResolver;
use Vaulter\Drive\Data\Access\GrantInput;
use Vaulter\Drive\Data\Nodes\CreateFolderInput;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\NodeKind;
use Vaulter\Drive\Support\NodeName;
use Vaulter\Drive\Repositories\Changes\ChangeHeadRepository;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Profiles\ProfileRegistry;
use Vaulter\Drive\Repositories\Access\GrantStoreRepository;
use Vaulter\Drive\Repositories\DriveStoreRepository;
use Vaulter\Drive\Repositories\NodeStoreRepository;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\ValueObjects\Access\Actor;

final readonly class EnsureCrmVaultFolder
{
    public function __construct(
        private VaulterDatabase $database,
        private EdufyVaulterTenantResolver $tenant,
        private ProfileRegistry $profiles,
        private DriveStoreRepository $drives,
        private NodeStoreRepository $nodes,
        private GrantStoreRepository $grants,
        private ScanPolicyResolver $scanPolicies,
        private ChangeHeadRepository $heads,
        private CreateFolderAction $folders,
        private OperationGuard $access,
    ) {}

    public function execute(array $payload, string $environment, Actor $actor, string $correlation): array
    {
        $drive = $this->drive($payload['drive_profile'], $payload['owner_ref'], $environment, $actor);
        $context = DriveContext::for($drive, $actor, $correlation);
        [$node, $created] = $this->folder($context, $payload['folder_path'], $payload['properties']);

        return ['drive_id' => (string) $drive->id, 'node_id' => (string) $node->id,
            'folder_path' => $payload['folder_path'], 'created' => $created];
    }

    public function owner(string $profile, ?string $reference): string
    {
        $tenant = $this->tenant->current();
        $types = match ($profile) {
            'billing-legal-docs' => ['billing_account'],
            'crm-school-vault' => ['school_crm'],
            'school-materials' => ['school', 'ministry'],
        };
        $reference ??= $types[0].':'.$tenant;
        if (!preg_match('/\A([a-z_]+):([a-f0-9-]{36})\z/', $reference, $parts)
            || !\Illuminate\Support\Str::isUuid($parts[2]) || !in_array($parts[1], $types, true)
            || ($parts[1] !== 'billing_account' && $parts[2] !== $tenant)) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return $reference;
    }

    public function drive(string $profile, string $reference, string $environment, ?Actor $creator = null): ?Drive
    {
        [$ownerType, $ownerId] = explode(':', $this->owner($profile, $reference), 2);
        $identity = ['tenant_id' => $this->tenant->current(), 'profile' => $profile,
            'owner_type' => $ownerType.':'.$this->tenant->current().':'.$environment, 'owner_id' => $ownerId];
        if ($creator !== null) {
            $this->database->advisoryLock('files:document-vault:'.implode(':', $identity));
        }
        $existing = Drive::query()->where($identity)->whereNotIn('status', ['deleting', 'deleted'])->first();
        if ($existing !== null || $creator === null) {
            return $existing;
        }
        $options = $this->profiles->get($profile);
        $drive = $this->drives->create($identity + [
            'name' => $reference, 'disk' => $options->getDisk(), 'quota_bytes' => $options->getDefaultQuota(),
            'created_by' => $creator->ref()->id,
        ]);
        $root = $this->nodes->create(['drive_id' => $drive->id, 'kind' => NodeKind::Folder, 'name' => '']);
        $this->drives->setRootNode($drive, $root->id);
        $this->heads->create($drive->id, $drive->tenant_id);
        if (! $creator->isSystem()) {
            $this->grants->grant($root, new GrantInput(Subject::make('user', $creator->ref()->id), RoleRegistry::OWNER));
        }
        $this->scanPolicies->initialize($drive, DriveContext::system($drive, 'document vault provisioning'));

        return $drive;
    }

    public function find(string $id, string $environment): Drive
    {
        $drive = Drive::query()->whereKey($id)->where('tenant_id', $this->tenant->current())
            ->whereIn('profile', ['billing-legal-docs', 'crm-school-vault', 'school-materials'])
            ->whereNotIn('status', ['deleted', 'deleting'])->first();
        if ($drive === null || (str_contains($drive->owner_type, ':')
            ? !str_ends_with($drive->owner_type, ':'.$environment) : $environment !== 'live')) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return $drive;
    }

    public function folder(DriveContext $context, string $path, array $properties = []): array
    {
        $this->database->lockAggregate('drives', $context->driveId());
        $parent = $context->drive->rootNode()->firstOrFail();
        $segments = explode('/', substr($path, 1));
        foreach ($segments as $index => $name) {
            if (in_array($name, ['', '.', '..'], true) || strlen($name) > 180) {
                throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/folder_path', 'reason' => 'invalid_folder_path']]);
            }
            $this->access->authorizeCreate($context, $parent);
            $node = $parent->children()->where('name_key', NodeName::key($name))->whereNull('trashed_at')->first();
            $created = $node === null;
            if ($created) {
                $node = $this->folders->execute($context, new CreateFolderInput($context->drive, $name, $parent));
                if ($properties !== [] && $index === array_key_last($segments)) {
                    $this->nodes->update($node, ['properties' => ['files' => $properties]]);
                }
            }
            if ($node->kind !== NodeKind::Folder) {
                throw new WireException(ErrorCode::Conflict);
            }
            $parent = $node;
        }
        $this->access->authorize($context, Ability::View, $parent);

        return [$parent, $created];
    }

    public function assertUpload(string $profile, string $mime, int $size, string $name): void
    {
        $policy = $this->profiles->get($profile)->getUploadPolicy();
        if ($size < 1 || ($policy->maxFileSize !== null && $size > $policy->maxFileSize)
            || ($policy->allowedMimeTypes !== [] && !in_array($mime, $policy->allowedMimeTypes, true))
            || preg_match('~[/\\\\\x00-\x1f\x7f]~', $name) === 1 || in_array(trim($name), ['', '.', '..'], true)) {
            throw new WireException(ErrorCode::Invalid, [['reason' => 'files.upload_policy_rejected']]);
        }
    }
}
