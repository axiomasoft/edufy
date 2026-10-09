# ND-R1 — общий контракт DI до parameter factory

Свежий gpt-6.1-sol high, только Edufy; detail author и отдельный reviewer.
Проверить cwd/Gitroot. Никаких SKILL.md/Swiss/Insiders/других проектов/.env/DB/
global Docker. Read status/current checkpoint, Notifications detail/recheck и
девять независимых target cases. Product source и common runtime пока held.

Доказанный механизм: Laravel resolvePrimitive сначала ищет contextual '$name',
затем default. RealType|Closure|null и drivers=[] сами по себе не предотвращают
factory при direct build. Три точных counterexample: '$drivers', '$accounts',
'$container'. FQN contextual cases и named real injection — другие ветви.
Actual RuntimeApplication наследует этот механизм. В текущих app/bootstrap/
Modules/packages таких DI declarations source scan не нашёл; это prospective
construction guarantee, не утверждение о существующей активной business bug.

Root decision: это common closed DI admission dependency, не очередная правка
nullable wording владельца. Не давать Notifications source lease до принятого
конкретного контракта. Unknown implicit parameter-name factories отклонять до
registration/execution; поддерживаемые должны иметь immutable source/provider/
target/parameter/role attribution и явную admission перед factory. Допустимо
оставить неподдерживаемые dynamic/contextual paths явно unavailable.

Детализировать по реальному коду RuntimeApplication, CompositionManifest,
RegistrationScope, compiler/schema и точному Laravel13 Container/BoundMethod:

- Реальный supported runtime против plain standalone Container. Не выдавать
  plain Container prototype за product RuntimeApplication proof. Не обещать
  защиту arbitrary caller effects, исполненных до входа в контролируемый runtime.
- Самая ранняя безопасная interception point, aliases/direct build/makeWith/
  contextual attributes/BoundMethod applicability. Финитный supported binding
  grammar и explicit rejected paths. Никаких namespace-only разрешений.
- Exact metadata/registrar/source attribution/trace fields, touched common files,
  как предотвращается обход регистрации либо поздняя подмена. Сохранить defaults,
  named supplied real values, constructible local helpers и локальные ветви.
- Не копировать бизнес-правила в Kernel и не ставить blanket owner business gate.
  Common technical admission проверяет invocation/binding provenance; конкретные
  business operations по-прежнему принадлежат владельцу.
- Проверить representative Academy/Government applicability отдельно: существующие
  bounded replays не покрывали '$parameter' factories. Не повторять все их suite,
  не отменять узкую сохранённую приёмку; full source остаётся pending.

Own новые execution/A2-contextual-di-admission-detail.md,
artifacts/A2/contextual-di-admission-detail/**, ignored scratch. Только concrete
detail/necessary own prototypes, common/owner source не менять. Target fixtures
readonly/networknone/noports/noDB, exact owned cleanup и реальный RuntimeApplication
case помимо plain Container. Сохранить original nine-case RED и actual argv/exits.

Ready criteria: точный implementable common contract, реальные early-rejection
и named/default/local positive cases, finite grammar/IDs/files/owner followups,
independent detail PASS перед source lease. ND-H1–H4, LA1/LA2, B5 audience/channel
gaps, full source/112boots/A2 остаются самостоятельными зависимостями.
