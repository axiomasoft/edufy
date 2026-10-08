from pathlib import Path
import json,re,hashlib
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).parent
scope=json.loads((OUT.parent/'academy-detail-recheck/terminal-result.json').read_text())['root_may_grant_exact_paths']
original={p:(ROOT/p).read_text() for p in scope if (ROOT/p).exists()}
(OUT/'original-source-hashes.json').write_text(json.dumps({p:hashlib.sha256(s.encode()).hexdigest() for p,s in original.items()},indent=2)+'\n')
signatures=json.loads((OUT.parent/'academy-detail-recheck/actual-signature-map.json').read_text())['paths']
# Each existing promoted collaborator retains its exact declared type and name.
for entry in signatures:
 p=entry['path']
 if p not in original or '/src/' not in p or p.endswith('ClubsServiceProvider.php'):continue
 s=original[p]
 params=next((m['parameters'] for m in entry['public_methods'] if m['method']=='__construct'),[])
 if params:
  for param in params:
   typ,name=param['declared_type'],param['name']
   s,n=re.subn(r'private '+re.escape(typ)+r' \$'+name+r'\b',lambda m:'private '+typ+'|\\Closure|null $'+name+' = null',s)
   assert n==1,(p,name,n)
   s=re.sub(r'\$this->'+name+r'\b',lambda m:'AcademyAdmission::resolve($this->'+name+', '+typ+'::class)',s)
 if params or 'RegisterCategories' in p or 'OrphanSchoolMembershipDetector' in p:
  s=re.sub(r'(namespace [^;]+;)',r'\1\n\nuse Clubs\\Infrastructure\\Composition\\AcademyAdmission;',s,count=1)
 (ROOT/p).write_text(s)
# Admission at body entry for operations with no local success/denial branch.
plans={
 'Application/Membership/ClubMembershipWriter.php':('academy.membership.execute',['request','requestAction','activate','reject','withdraw','leave','remove','closeByProcess','recordParentApproval','transitionAction']),
 'Application/Vetting/ClubVettingProcessHandler.php':('academy.vetting.execute',['submit','fastTrack','startPrescreen','applyModerationResolution','fire','submitAction','fastTrackAction','startPrescreenAction','hold','notes','resubmit','resolve']),
 'Application/Materialization/MaterializeClubSessionsJob.php':('academy.sessions.materialize',['materialize']),
 'Application/Sessions/CreateAdHocSession.php':('academy.sessions.ad_hoc',['create']),
 'Application/Overlap/LessonOverlapCheck.php':('academy.sessions.lesson_overlap',['check']),
 'Domain/Fsm/Guards/ClubVettingGuard.php':('academy.vetting.school_sanctions',['approval']),
 'Domain/Fsm/Policies/ClubVettingPolicy.php':('academy.vetting.review_authority',['reviewer','moderator','reviewerIds']),
 'Domain/Predicates/IsMinorStudent.php':('academy.membership.parent_relationship',['__invoke']),
 'Infrastructure/Files/ClubVerificationAttachable.php':('academy.files.verification_visibility',['canView','canAttach']),
 'Infrastructure/Notifications/RegisterCategories.php':('academy.events.notifications_category',['register']),
 'Domain/Detectors/MinorWithoutParentApprovalDetector.php':('academy.detectors.parent_age',['memberIds']),
 'Domain/Detectors/SessionOnExcludedDayDetector.php':('academy.detectors.school_calendar',['sessionIds']),
 'Domain/Detectors/OrphanSchoolMembershipDetector.php':('academy.detectors.school_enrollment',['memberIds']),
}
def edit(p,fn):
 assert p in scope
 path=ROOT/p;path.write_text(fn(path.read_text()))
def guard(s,method,cap):
 pattern=r'(public function '+method+r'\([^)]*\)(?:: [^{]+)?\s*\{)'
 s,n=re.subn(pattern,lambda m:m[0]+"\n        AcademyAdmission::require('"+cap+"');",s,count=1)
 assert n==1,method
 return s
for f,(cap,methods) in plans.items():
 for method in methods:edit('Modules/Clubs/src/'+f,lambda s,m=method,c=cap:guard(s,m,c))
# Branch-local input checks happen before admission.
def replace(p,a,b):
 def change(s):
  assert a in s,(p,a);return s.replace(a,b,1)
 edit('Modules/Clubs/src/'+p,change)
replace('Application/Sessions/MarkAttendance.php','        return DB::transaction(',"        AcademyAdmission::require('academy.sessions.attendance');\n\n        return DB::transaction(")
replace('Application/Materialization/CalendarFilter.php','        foreach (',"        AcademyAdmission::require('academy.sessions.calendar');\n\n        foreach (")
replace('Domain/Fsm/Guards/ClubMembershipGuard.php','        $club = Club::query()',"        AcademyAdmission::require('academy.membership.settings');\n        AcademyAdmission::require('academy.membership.parent_relationship');\n        $club = Club::query()")
replace('Domain/Fsm/Policies/ClubMembershipPolicy.php','        if (in_array(',"        AcademyAdmission::require('academy.membership.parent_relationship');\n        AcademyAdmission::require('academy.membership.settings');\n        if (in_array(")
replace('Domain/Fsm/Policies/ClubMembershipPolicy.php',"        return $actorId !== null && ($actorId === $studentId || in_array($studentId, AcademyAdmission::resolve($this->parents, ParentRelationshipReader::class)->childrenAmong($actorId, [$studentId]), true));", "        if ($actorId === null) {\n            return false;\n        }\n        if ($actorId === $studentId) {\n            return true;\n        }\n        AcademyAdmission::require('academy.membership.parent_relationship');\n\n        return in_array($studentId, AcademyAdmission::resolve($this->parents, ParentRelationshipReader::class)->childrenAmong($actorId, [$studentId]), true);")
replace('Domain/Fsm/Guards/ClubVettingGuard.php',"        return is_string($userId) && $this->creation($payload)\n            && AcademyAdmission::resolve($this->teaching, TeachingSanctionReader::class)->hasNoActiveTeachingSanction(userId: $userId)\n            && AcademyAdmission::resolve($this->fastTrack, SanctionGate::class)->permitsFastTrack(userId: $userId);", "        if (! is_string($userId) || ! $this->creation($payload)) {\n            return false;\n        }\n        AcademyAdmission::require('academy.vetting.school_sanctions');\n\n        return AcademyAdmission::resolve($this->teaching, TeachingSanctionReader::class)->hasNoActiveTeachingSanction(userId: $userId)\n            && AcademyAdmission::resolve($this->fastTrack, SanctionGate::class)->permitsFastTrack(userId: $userId);")
replace('Infrastructure/Vetting/ClubVettingAudienceReaderImpl.php','        // Status',"        if (in_array($status, ['submitted', 'in_review', 'approved'], true) || $resolutionKind === 'revoked') {\n            AcademyAdmission::require('academy.vetting.review_authority');\n        }\n        // Status")
replace('Policies/ClubAttendancePolicy.php','        $club = Club::query()',"        if ($schoolId !== null) {\n            AcademyAdmission::require('academy.sessions.attendance');\n        }\n        $club = Club::query()")
replace('Infrastructure/Listeners/SchoolEnrollmentClosedListener.php','        AcademyAdmission::resolve',"        AcademyAdmission::require('academy.events.school_enrollment_closed');\n        AcademyAdmission::resolve")
# Named unavailable is never swallowed by conservative fallback catches.
for f in ['Application/Vetting/ClubVettingProcessHandler.php','Domain/Predicates/IsMinorStudent.php','Domain/Fsm/Guards/ClubMembershipGuard.php']:
 edit('Modules/Clubs/src/'+f,lambda s:s.replace('        } catch (Throwable)', '        } catch (\\App\\Runtime\\CapabilityUnavailable $exception) {\n            throw $exception;\n        } catch (Throwable)'))
# Three BoundMethod entrypoints: union defaults prevent pre-body dependency resolution.
commands={'ExpireClubPrescreenHoldCommand':'academy.vetting.expire_holds','MaterializeClubSessionsCommand':'academy.sessions.materialize','RunClubDetectorsCommand':'academy.detectors.run'}
for name,cap in commands.items():
 p='Modules/Clubs/src/Presentation/Console/'+name+'.php';entry=next(e for e in signatures if e['path']==p)
 params=next(m['parameters'] for m in entry['public_methods'] if m['method']=='handle')
 s=(ROOT/p).read_text();s=re.sub(r'(namespace [^;]+;)',r'\1\n\nuse Clubs\\Infrastructure\\Composition\\AcademyAdmission;',s,count=1)
 start=s.index('public function handle');end=s.index('): int',start)
 signature=s[start:end]
 for param in params:
  typ,n=param['declared_type'],param['name'];signature=signature.replace(typ+' $'+n,typ+'|\\Closure|null $'+n+' = null')
 s=s[:start]+signature+s[end:];s=guard(s,'handle',cap)
 resolution='\n'.join('        $'+p['name']+' = AcademyAdmission::resolve($'+p['name']+', '+p['declared_type']+'::class);' for p in params)
 s=s.replace("AcademyAdmission::require('"+cap+"');","AcademyAdmission::require('"+cap+"');\n"+resolution,1)
 (ROOT/p).write_text(s)
for p in scope:
 if '/migrations/' in p:
  s=(ROOT/p).read_text();s=re.sub(r'(use Illuminate\\Database\\Migrations\\Migration;)',r'use Clubs\\Infrastructure\\Composition\\AcademyAdmission;\n\1',s,count=1)
  for m in ['up','down']:s=guard(s,m,'academy.migrations.cross_owner_fk')
  (ROOT/p).write_text(s)
(OUT/'pending-method-plan.json').write_text(json.dumps(plans,indent=2)+'\n')
print(json.dumps({'modified_existing':len(original),'constructor_targets':sum(any(m['method']=='__construct' for m in e['public_methods']) for e in signatures),'commands':3,'migration_bodies':14}))
