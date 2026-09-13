JUSTIFIED — независимое read-only ревью /root/p25_boundary_review.
NamedStateMachine::fire требует существующую строку до Action, затем обязательно UPDATE status.
StateMachineRegistry требует Model с HasStateMachine; enrollment-модели его не используют.
D27 требует создания нового эпизода без строки заявки. Честного in-scope варианта не найдено.
Подставное предварительное active нарушает Guard 92; повторное использование left нарушает re_enrollment.
Синтетический Model/query подделывает носитель; локальный FSM заменяет предусмотренное переиспользование P1.4.
Минимальный путь: явная поддержка creation-edge в Platform и scope для enrollment-моделей.
