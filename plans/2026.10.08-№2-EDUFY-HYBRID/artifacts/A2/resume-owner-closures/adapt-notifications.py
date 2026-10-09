from pathlib import Path
import json,re,hashlib
root=Path.cwd()
evidence=root/'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/resume-owner-closures'
accepted=evidence.parent/'notifications-detail-correction'
read=lambda n:json.loads((accepted/n).read_text())
helper='NotificationsAdmission'
texts={a['path']:(root/a['path']).read_text() for a in read('implementation-envelope.json')['existing_owner_paths']}
baseline={p:hashlib.sha256(t.encode()).hexdigest() for p,t in texts.items()}
for signature in read('parameter-map.json')['signatures']:
 p=signature['source']['path'];t=texts[p]
 assert t.count(signature['existing_signature'])==1,(p,'signature')
 params=signature['fixture_parameters']
 declarations=[a['planned_declaration'] for a in params]
 planned='public function '+signature['method']+'('+(',\n        '.join(['\n        '+declarations[0]]+declarations[1:])+',\n    ' if len(params)>2 else ', '.join(declarations))+')'
 t=t.replace(signature['existing_signature'],planned)
 if signature['method']=='__construct':
  body=t.index(')',t.index('public function __construct'))+1
  head,tail=t[:body],t[body:]
  for a in params:
   if a['name']=='drivers':continue
   name=a['name'];typ=a['planned_real_type']
   sentinel='__NOTIFICATIONS_LAZY_'+name+'__'
   tail=re.sub(r'\$this->'+name+r'\b\s*\?\?\s*app\([^)]*\)',lambda m:sentinel,tail)
   tail=re.sub(r'\$this->'+name+r'\b',lambda m:sentinel,tail)
   tail=tail.replace(sentinel,f'{helper}::resolve($this->{name}, \\{typ}::class)')
  t=head+tail
 else:
  for a in params:
   t=t.replace('$'+a['name']+'->',helper+'::resolve($'+a['name']+', \\'+a['planned_real_type']+'::class)->')
 texts[p]=t
for method in read('method-map.json')['methods']:
 p=method['source']['path'];t=texts[p];name=method['key'].split('.')[-1]
 match=re.search(r'\bfunction '+name+r'\s*\([^)]*\)[^{]*\{',t)
 assert match,(p,name)
 start=match.end()
 guard="\n        "+helper+"::require('"+method['capability']+"');"
 if method['key'] in ['ResolveRecipients.potentialParentIds','TrustedNotificationProducer.forEvent','ChannelAllowlist.allows']:
  marker={'ResolveRecipients.potentialParentIds':'        $studentIds = match','TrustedNotificationProducer.forEvent':'        $definition = ','ChannelAllowlist.allows':'        $scopeIds = '}[method['key']]
  at=t.index(marker,start);t=t[:at]+guard.lstrip('\n')+'\n'+t[at:]
 else:t=t[:start]+guard+t[start:]
 texts[p]=t
for p,t in list(texts.items()):
 if '/database/migrations/' in p:
  for method in ['up','down']:
   t=re.sub(r'(public function '+method+r'\(\): void\s*\{)',r"\1\n        NotificationsAdmission::require('notifications.migrations.execute');",t)
 if p.endswith(('Notify.php','DigestJob.php')):
  t=re.sub(r'(catch \(Throwable \$(\w+)\) \{)',lambda m:m.group(1)+'\n                if ($'+m.group(2)+' instanceof \\App\\Runtime\\CapabilityUnavailable) {\n                    throw $'+m.group(2)+';\n                }',t)
 if p.endswith('UnconfiguredChannelDriver.php'):
  t=t.replace('        throw new LogicException(',"        NotificationsAdmission::require('notifications.channels.'.$this->channel->value);\n        throw new LogicException(")
 if 'NotificationsAdmission::' in t:
  m=re.search(r'namespace [^;]+;',t);at=m.end() if m else t.index('<?php')+5
  t=t[:at]+'\n\nuse Notifications\\Infrastructure\\Composition\\NotificationsAdmission;'+t[at:]
 texts[p]=t
p='Modules/Notifications/src/NotificationsServiceProvider.php';t=texts[p]
t=t.replace('use Platform\\Contracts\\DataLifecycleRegistry;','use Edufy\\Kernel\\Lifecycle\\LifecycleRegistrar;\nuse App\\Runtime\\RuntimeSelection;\nuse Notifications\\Infrastructure\\Composition\\NotificationsOperations;')
t=t.replace('DataLifecycleRegistry::class','LifecycleRegistrar::class')
t=t.replace('    public function register(): void\n    {','''    public function register(): void
    {
        $this->app->beforeResolving(function ($abstract): void {
            $capability = NotificationsOperations::pending()[ltrim($abstract, '\\\\')] ?? null;
            if ($capability !== null) {
                NotificationsAdmission::require($capability);
            }
        });''')
t=t.replace('$this->app->bind(NotificationBus::class, function (): Notify {',"$this->app->bind(NotificationBus::class, function (): Notify {\n            NotificationsAdmission::require('notifications.delivery.send');")
commands='        $this->commands(commands: [SendDigestCommand::class, RelayNotificationDeliveryIntentsCommand::class]);'
t=t.replace(commands,"        $selection = $this->app->make(RuntimeSelection::class);\n        if ($selection->isProcess('console', 'scheduler')) {\n    "+commands+'\n        }')
schedule="        $this->app->make(Schedule::class)->command('notifications:send-digest')->everyMinute()->withoutOverlapping();\n        $this->app->make(Schedule::class)->command('notifications:relay-delivery-intents')->everyMinute()->withoutOverlapping();"
t=t.replace(schedule,"        if ($selection->isProcess('scheduler')) {\n"+'\n'.join('    '+line for line in schedule.splitlines())+'\n        }')
t=t.replace("if (is_dir($modulePath.'/database/migrations'))", "if ($selection->isProcess('console') && is_dir($modulePath.'/database/migrations'))")
if 'use Notifications\\Infrastructure\\Composition\\NotificationsAdmission;' not in t:t=t.replace('namespace Notifications;','namespace Notifications;\n\nuse Notifications\\Infrastructure\\Composition\\NotificationsAdmission;')
texts[p]=t
for p,t in texts.items():(root/p).write_text(t)
composition=root/'Modules/Notifications/src/Infrastructure/Composition';composition.mkdir(parents=True,exist_ok=True)
(composition/'NotificationsAdmission.php').write_text('''<?php

declare(strict_types=1);

namespace Notifications\\Infrastructure\\Composition;

use App\\Runtime\\CapabilityUnavailable;
use App\\Runtime\\CompositionManifest;

final class NotificationsAdmission
{
    public static function require(string $capability): void
    {
        if (! app()->bound(CompositionManifest::class)) {
            throw new CapabilityUnavailable($capability, 'notifications', 'runtime_selection_missing');
        }
        app(CompositionManifest::class)->requireCapability($capability);
    }

    public static function resolve(object|false|null $dependency, string $contract): object
    {
        $resolved = is_object($dependency) ? $dependency : app($contract);
        if (! $resolved instanceof $contract) {
            throw new \\LogicException('Notifications collaborator does not implement '.$contract);
        }

        return $resolved;
    }
}
''')
(composition/'NotificationsOperations.php').write_text('''<?php

declare(strict_types=1);

namespace Notifications\\Infrastructure\\Composition;

final class NotificationsOperations
{
    public static function pending(): array
    {
        return [
'''+''.join('            \\'+a['target']+"::class => '"+a['capability']+"',\n" for a in read('default-map.json')['defaults'])+'''        ];
    }
}
''')
(evidence/'notifications-baseline.json').write_text(json.dumps(baseline,indent=2)+'\n')
(evidence/'notifications-capabilities-proposal.json').write_text(json.dumps({a['capability']:{k:a[k] for k in ['available','owner','reason']} for a in read('capability-map.json')['capabilities']},indent=2)+'\n')
print('Adapted',len(texts),'existing + 2 new Notifications paths')
