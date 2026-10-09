#!/usr/bin/env python3
"""Retain exact task-owned inert fixtures as deduplicated reconstructable bytes. No cleanup."""
import hashlib,importlib.util,io,json,os,stat,tarfile
from pathlib import Path
ROOT=Path('/home/vostrikov/projects/edufy');assert Path.cwd()==ROOT
spec=importlib.util.spec_from_file_location('native',ROOT/'scripts/hybrid/build-native-authority.py')
m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)
names=['correction-controls-1791514769015411867','correction-controls-1791514860403964041']
for name in names:
 source=m.SCRATCH/name
 inventory=m.root_inventory(source)
 inventory={k:dict(v,mode=stat.S_IMODE((source/k).lstat().st_mode)) for k,v in inventory.items()}
 raw=json.dumps(inventory,sort_keys=True,separators=(',',':')).encode()
 directory=m.SCRATCH/'fixture-retention';m.owned(directory).mkdir(exist_ok=True)
 archive_path=directory/(name+'.tar.gz')
 if archive_path.exists():raise ValueError('fixture archive exists; preserve prior evidence')
 unique={}
 for path,item in inventory.items():
  if item['type']=='regular_file':unique.setdefault(item['sha256'],path)
 with tarfile.open(archive_path,'w:gz') as archive:
  def add(path,data):
   info=tarfile.TarInfo(path);info.size=len(data);info.mode=0o600;info.mtime=1784073600;archive.addfile(info,io.BytesIO(data))
  add('inventory.json',raw)
  for digest,path in sorted(unique.items()):add('blobs/sha256/'+digest,m.read(source/path,digest))
 verified=set()
 with tarfile.open(archive_path,'r:gz') as archive:
  members=archive.getmembers()
  if len(members)!=1+len(unique) or any(not x.isfile() for x in members):raise ValueError('unexpected retained archive structure')
  if archive.extractfile('inventory.json').read()!=raw:raise ValueError('retained inventory differs')
  for member in members:
   if member.name=='inventory.json':continue
   digest=member.name.removeprefix('blobs/sha256/')
   if digest not in unique or digest in verified:raise ValueError('retained blob set differs')
   handle=archive.extractfile(member);hasher=hashlib.sha256()
   for chunk in iter(lambda:handle.read(1024*1024),b''):hasher.update(chunk)
   if hasher.hexdigest()!=digest:raise ValueError('retained raw bytes differ')
   verified.add(digest)
 if verified!=set(unique):raise ValueError('retained bytes incomplete')
 after=m.root_inventory(source)
 after={k:dict(v,mode=stat.S_IMODE((source/k).lstat().st_mode)) for k,v in after.items()}
 if after!=inventory:raise ValueError('source changed during retention')
 hasher=hashlib.sha256()
 with archive_path.open('rb') as handle:
  for chunk in iter(lambda:handle.read(1024*1024),b''):hasher.update(chunk)
 m.save(m.ART/'fixture-retention'/(name+'.json'),{'source':str(source),'archive':str(archive_path),'archive_sha256':hasher.hexdigest(),'inventory_sha256':m.sha(raw),'unique_blob_count':len(unique),'source_path_count':len(inventory),'all_paths_types_modes_hashes_retained':True,'source_before_after_equal':True,'cleanup_performed':False,'restore_rule':'inventory dirs/modes first; each regular path receives exact blobs/sha256/<hash> bytes as a regular file; symlinks receive exact stored target; verify full inventory afterward'})
 print(name+': verified reconstructable archive '+str(archive_path),flush=True)
