from pathlib import Path
import shutil
root=Path('/home/vostrikov/projects/edufy'); out=root/'storage/hybrid/contextual-di-runtime-implementation'; fixture=out/'fixture'; fixture.mkdir(exist_ok=True)
if not (fixture/'vendor').exists(): shutil.copytree(root/'vendor',fixture/'vendor',ignore=shutil.ignore_patterns('.env','.git'))
shutil.copy2(root/'vendor/composer/autoload_classmap.php',fixture/'vendor/composer/autoload_classmap.php')
for name in ('app/Runtime','bootstrap','tests/Unit/Runtime'):
 target=fixture/name
 shutil.copytree(root/name,target,dirs_exist_ok=True,ignore=shutil.ignore_patterns('.env'))
for name in ('runtime','architecture/composition','storage'):(fixture/name).mkdir(parents=True,exist_ok=True)

for name in ('Modules/Clubs/src/Application/Sessions/CreateAdHocSession.php','Modules/Government/src/Application/Ministry/GovernmentEvents.php'):
 target=fixture/name;target.parent.mkdir(parents=True,exist_ok=True);shutil.copy2(root/name,target)
