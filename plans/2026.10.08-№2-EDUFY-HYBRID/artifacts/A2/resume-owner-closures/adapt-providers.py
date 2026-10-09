from pathlib import Path
import re,json,hashlib
root=Path.cwd();evidence=root/'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/resume-owner-closures'
modules={'AiCore':'ai','ContentStudio':'content','Billing':'commerce','Marketplace':'commerce','Moderation':'moderation','Social':'community','Messenger':'community'}
changes={}
for module,profile in modules.items():
 path=root/'Modules'/module/'src'/f'{module}ServiceProvider.php';s=path.read_text();changes[str(path.relative_to(root))]=hashlib.sha256(s.encode()).hexdigest()
 s=s.replace('use Platform\\Contracts\\DataLifecycleRegistry;','use Edufy\\Kernel\\Lifecycle\\LifecycleRegistrar;').replace('DataLifecycleRegistry::class','LifecycleRegistrar::class')
 s=s.replace('use Platform\\Contracts\\StateMachinePort;','use Edufy\\Kernel\\StateMachine\\StateMachineRegistrar;').replace('StateMachinePort::class','StateMachineRegistrar::class')
 s=s.replace('use Files\\Contracts\\AttachableRegistry;','use Edufy\\Kernel\\Attachments\\AttachmentRegistrar;').replace('AttachableRegistry::class','AttachmentRegistrar::class')
 s=s.replace('use Platform\\Contracts\\RetentionHoldFacts;','use Edufy\\Kernel\\Lifecycle\\RetentionReaderRegistrar;')
 s=s.replace('use Illuminate\\Support\\ServiceProvider;','use Illuminate\\Support\\ServiceProvider;\nuse App\\Runtime\\RuntimeSelection;\nuse '+module+'\\Infrastructure\\Composition\\OwnerAdmission;')
 s=s.replace("if (is_dir($modulePath.'/database/migrations'))", "if ($this->app->make(RuntimeSelection::class)->isProcess('console') && is_dir($modulePath.'/database/migrations'))")
 # Routes are real HTTP entrypoints only.
 s=s.replace("if (is_file($modulePath.'/routes.php'))", "if ($this->app->make(RuntimeSelection::class)->isProcess('http') && is_file($modulePath.'/routes.php'))")
 # Real commands available only at scheduler and console; schedules only scheduler.
 for match in reversed(list(re.finditer(r'        \$this->commands\(\[.*?\n        \]\);',s,re.S))):
  code=match[0];s=s[:match.start()]+"        if ($this->app->make(RuntimeSelection::class)->isProcess('console') || $this->app->make(RuntimeSelection::class)->isProcess('scheduler')) {\n"+'\n'.join('    '+line for line in code.splitlines())+'\n        }'+s[match.end():]
 match=re.search(r'        \$schedule = \$this->app->make\(Schedule::class\);\n(?:        \$schedule->command[^\n]*\n)+',s)
 if match:
  code=match[0];s=s[:match.start()]+"        if ($this->app->make(RuntimeSelection::class)->isProcess('scheduler')) {\n"+'\n'.join('    '+line for line in code.rstrip().splitlines())+'\n        }\n'+s[match.end():]
 if module=='Messenger':
  s=s.replace('$this->app->make(RetentionHoldFacts::class)->register($this->app->make(MessengerRetentionHoldReader::class));',"$this->app->make(RetentionReaderRegistrar::class)->register(id: 'community.messenger.retention_hold', readerClass: MessengerRetentionHoldReader::class, factory: fn () => $this->app->make(MessengerRetentionHoldReader::class));")
 if module=='Moderation':
  s=s.replace('visibility: $this->app->make(ReportAttachmentVisibility::class),',"visibility: function () {\n                OwnerAdmission::require('moderation.files.report_visibility');\n                return $this->app->make(ReportAttachmentVisibility::class);\n            },")
  s=s.replace('$this->app->make(RetentionHoldFacts::class)->register($this->app->make(ModerationRetentionHoldReader::class));',"$this->app->make(RetentionReaderRegistrar::class)->register(id: 'moderation.retention_hold', readerClass: ModerationRetentionHoldReader::class, factory: fn () => $this->app->make(ModerationRetentionHoldReader::class));")
 if module=='Marketplace':
  start=s.index('        $this->app->make(WebhookProcessingObserver::class)->listen(');end=s.index('\n\n',start)
  block=s[start:end]
  # Local Billing port belongs to same commerce composition; retain listener registration.
  s=s.replace('visibility: fn () => $this->app->make(LiveSessionRecordingVisibility::class),',"visibility: function () {\n                OwnerAdmission::require('commerce.files.live_recording_visibility');\n                return $this->app->make(LiveSessionRecordingVisibility::class);\n            },")
 if module=='ContentStudio':
  # Foreign models may not be registered as executable morph targets in this owner.
  s=s.replace("        Relation::morphMap([\n            'org_schools' => School::class,\n            'org_classes' => SchoolClass::class,\n        ]);", "        // School scopes are scalar owner references until C1/C4 integration.")
  s=s.replace('use SchoolOrg\\Domain\\Models\\School;\n','').replace('use SchoolOrg\\Domain\\Models\\SchoolClass;\n','')
  # State-change collaborators remain lazy until their registered callbacks execute.
  s=s.replace('        $moduleStateChanges = $this->app->make(ContentModuleStateChanges::class);\n','')
  s=s.replace('changes: static fn (string $target, array $payload): array => $moduleStateChanges->apply(target: $target, payload: $payload),',"changes: static function (string $target, array $payload): array {\n                    OwnerAdmission::require('content.publication.state_changes');\n                    return app(ContentModuleStateChanges::class)->apply(target: $target, payload: $payload);\n                },")
 if module=='AiCore':
  # Decorating a foreign service resolution remains unavailable when exercised.
  s=s.replace('            return new ConsentCeilingRelay(inner: $inner, app: $app);',"            OwnerAdmission::require('ai.identity.consent_ceiling');\n            return new ConsentCeilingRelay(inner: $inner, app: $app);")
 path.write_text(s)
 # Lifecycle registration helper signatures consume registration-only local contract.
 for f in (root/'Modules'/module/'src').rglob('*.php'):
  text=f.read_text()
  if re.search(r'public static function register\(DataLifecycleRegistry \$registry\)',text):
   changes.setdefault(str(f.relative_to(root)),hashlib.sha256(text.encode()).hexdigest())
   text=text.replace('public static function register(DataLifecycleRegistry $registry)','public static function register(\\Edufy\\Kernel\\Lifecycle\\LifecycleRegistrar $registry)')
   f.write_text(text)
 directory=root/'Modules'/module/'src/Infrastructure/Composition';directory.mkdir(parents=True,exist_ok=True)
 (directory/'OwnerAdmission.php').write_text('''<?php

declare(strict_types=1);

namespace '''+module+'''\\Infrastructure\\Composition;

use App\\Runtime\\CapabilityUnavailable;
use App\\Runtime\\CompositionManifest;

final class OwnerAdmission
{
    public static function require(string $capability): void
    {
        if (! app()->bound(CompositionManifest::class)) {
            throw new CapabilityUnavailable($capability, '''+repr(profile)+''', 'runtime_selection_missing');
        }
        app(CompositionManifest::class)->requireCapability($capability);
    }

    public static function resolve(object|false|null $dependency, string $contract): object
    {
        $resolved = is_object($dependency) ? $dependency : app($contract);
        if (! $resolved instanceof $contract) {
            throw new \\LogicException('Owner collaborator does not implement '.$contract);
        }

        return $resolved;
    }
}
''')
(evidence/'providers-baseline.json').write_text(json.dumps(changes,indent=2)+'\n')
print('Providers/helpers adapted',len(changes))
