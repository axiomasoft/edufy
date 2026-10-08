# A2 Identity — bounded owner detail

2026-10-08; checkpoint `55c650f9110cbc75d474bbb4c342647145142b10`.
Owning paths: `Modules/Identity/**`, `architecture/composition/identity.json`, this
report/detail and `artifacts/A2/identity/**`. No commits, shared edits or DB runs.

## Contract and concrete changes

1. Remove User's Chatable import/implementation and all three Chatom methods.
   Preserve Authenticatable, credential hiding/casts, auth session/reset models
   and local Eloquent credential provider; pin `User::class` instead of dynamic
   `AUTH_MODEL`. B2 Principal is not implemented by this A2 work.
2. Owner config: auth and AzGuard UUID/strict explicit panels, only Admin/API.
   Real package register/boot invokes those nested providers. Trace real package
   middleware/events/migrations and all 22 core + 2 context commands. Console
   tools only console; grant-changing operations explicitly unavailable until
   account-only contracts. Zero existing owner routes/morph/policies/schedules
   must be proven, not populated with invented functionality.
3. Replace eager foreign DataLifecycleRegistry boot resolution with kernel
   LifecycleRegistrar; preserve real Identity erasure declaration and five
   local models. Migrations loaded only console, no execution.
4. Settings `user` callback: null id denies; school path admits named membership
   capability BEFORE User query, reader resolution or any side effect. Keep
   true platform-only local authorization branch. School grant classes leave
   Identity; no copied grant rules or Contingent provider resolution.
5. Preserve Identity platform account Admin rule in a local IdentityPermissionLayer.
   Deny other panels. Platform admin membership validation uses explicit typed
   unavailable seam before query, never treats missing protocol as no memberships.
   Rebind in boot because AzGuardContext register currently overwrites its layer.
6. New `Identity\Contracts\AccountRetentionClock` owns account facts. Local
   reader implements/binds it. Old Platform abstract is an explicitly pending
   string binding, never foreign implements/type resolution or new kernel export.
7. Typed school membership/permission unavailable adapters throw exact named
   operation/dependency owner/reason on every method. Original constructor-dependent
   school context/onboarding/privacy/school-creation/account-merge
   entrypoints have guarded factories before original concrete resolution,
   including direct/nested concrete container requests, plus early public method gates.
   Consent reads stay active through explicit local factories; AuditPort is lazy,
   grant/revoke have admission before DB. Все семеро actions имеют optional
   interface|Closure|null constructor captures; build() не autowire ports,
   typed lazy getters вызываются только после operation gate. Original
   named/positional injection сохранён. Actual build/new descriptor constructor
   и каждый public method проверяются независимо. Keep local canonical,
   account, parent, age, bootstrap, consent history/writer bindings active.

## Physical school transfer, coordinated with root

Source `Modules/Identity/src/Infrastructure/Authorization/<name>.php` to
`Modules/SchoolOrg/src/Infrastructure/Authorization/<name>.php`, namespace
`Identity\Infrastructure\Authorization` → `SchoolOrg\Infrastructure\Authorization`:
`AppPanelProvider`, `ContingentPermission`, `StudentRole`, `ParentRole`,
`TeacherRole`, `SchoolAdminRole`, `DirectorRole`, `MethodistRole`, `SecretaryRole`,
`HomeroomTeacherRole`, `MembershipRoleSource`, `MembershipPermissionReader`,
`MembershipPermissionLayer`.

School layer removes Identity admin/gov branches. School code's current Identity
User ORM must use named public account protocol admission before resolution/query;
no business duplicate remains Identity. Exact additional path ownership requires
root assignment before transfer. Out-of-owner callers needing owner repair:
`tests/Feature/Identity/{SchoolContextTest,AuditedContingentReadTest}.php` and
`tests/Feature/Government/MinistryAccessTest.php`. No edits to those callers here.

## Verification and limits

In-memory actual provider/registrar/package calls through pinned PHP 8.5.8 helper,
no DB. Real container interface/concrete/alias calls and registered settings
callback probe exact unavailable envelope before foreign autoload/constructor/
callback/query/network/dispatch/serialization. Local User/auth/casts positive
checks; strict package role admission checks. Record literal commands and outcomes,
toolchain digest, runner/source hashes, actual provider invocation registrations.
Mutations challenge missing early settings gate, wrong envelope and effect sentinel.

Full PHP file/hash inventory and site/span classifications remain pending until
common semantic integration. Unknown/dynamic sites remain explicit unresolved.
Current common harness supports HTTP/console, so container/callback receipts are
bounded owner evidence and cannot accept inert source edges. Physical foreign
absence requires a staged owner/kernel/package tree, not merely a loader trap in
full checkout. No accepted flag or business readiness by bootstrap evidence.
Independent reviewer challenges source completeness, early callback admission,
permission ownership, direct/nested container paths and package role admission.
