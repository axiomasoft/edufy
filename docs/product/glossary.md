# Product glossary

## People and authority

| Term | Meaning in Edufy | Owner |
| --- | --- | --- |
| Account | The Identity record for a person using the platform. One account can have relationships with several schools. | Identity |
| Principal | The identity an owner establishes from a credential for the intended audience. The owner still checks whether that person can perform this action on this object. | Identity validates the credential. The owner of the object decides access. |
| Tenant context | The boundary in which an operation runs, such as a particular school or the platform. Selecting a school identifies the records involved. Performing an action there also requires current authority. | The runtime carries the context. Each domain enforces it. |
| Parent link | The recorded relationship between an adult and a specific student. A parent can have different consent decisions for each child and purpose. | Identity |
| Jurisdiction | The relationship between a ministry and a school over time. A ministry official's current appointment and the school's jurisdiction both matter for reporting. | Government |

See [Access and privacy](./access-and-privacy.md) and [Ministry appointments and reporting access](./services/ministry-oversight.md).

## Enrollment, teaching and learning

| Term | Meaning in Edufy | Owner |
| --- | --- | --- |
| Admission request | A family's request for the school to consider the student. An approved request can await activation. | Showcase |
| School enrollment | An episode recording the student's relationship with one school, with an entry basis and an eventual exit. | Contingent |
| Class placement | The dated assignment of a student to a class. Changing class can close one placement and open another during the same school enrollment. | Contingent |
| School transfer | A process coordinating the student's exit from one school and entry at another. Its completion changes the relevant enrollment episodes. | Contingent |
| Lesson session | A dated school lesson derived from the timetable, with a teacher, audience and journal history. | Timetable supplies the schedule. Journal owns the session record. |
| Learning session | A learner's topic, turns, history and continuation in the tutoring experience. | AiCore |
| Assessment proposal | The output of an AI assessment task, which can be reviewed and confirmed or rejected. | AiCore |
| Mark | The academic result recorded for a student and subject. Recording or correcting a mark requires Journal's authority and rules, including any required AI attestation. | Journal |

See [Enrollment and transfers](./school/enrollment.md), [Teaching and assessment](./school/teaching.md) and [Agent runs and approval](../ai/application/run-lifecycle.md).

## Review and decisions

| Term | Meaning in Edufy | Owner |
| --- | --- | --- |
| Held case | A submission that needs a review decision before the submitting owner can release it. The decision binds the object and revision under review. | Moderation owns the verdict. The submitting domain owns publication or delivery. |
| Complaint | A reported problem with a subject, such as a teacher at a particular school. A reviewer can dismiss or resolve it. | Moderation |
| Sanction | An authorized restriction on a person, with its own scope and lifecycle. A complaint can close without one. | Moderation |
| Appeal | The sanctioned person's request for review of a specific sanction by another authorized reviewer. | Moderation |
| Revision | The owner's version of a specific record or decision. An approval for one revision cannot automatically qualify a changed object. | The owner of the record |

See [Complaints, sanctions and appeals](./services/complaints-and-appeals.md) and [Learning materials](./learning/materials.md).

## Work in progress and recorded effects

| Term | Meaning in Edufy | Owner |
| --- | --- | --- |
| Intent | A durable record of work accepted for processing. For example, Notifications can retain a delivery intent while it waits for current recipient information. | The domain performing the operation |
| Receipt | Evidence about a particular owner's operation. A Notifications inbox receipt attests delivery. A Files download receipt authorizes a scoped retrieval subject to current access and expiry. Interpret it in the issuing owner's context. | The issuing domain |
| Entitlement | A decision about whether a paying account is eligible to use a particular feature or service. | Billing |
| Credit reservation | Credits set aside for one billable operation. The reservation can be captured, released or retained while an uncertain outcome is reconciled. | Billing |
| Debit | A consumption entry in the paying account's ledger when Billing captures a reservation. A release ends the reservation without this entry. | Billing |

See [Marketplace and billing](./services/commerce.md), [Community and moderation](./services/community.md) and [File transfer and binding](../architecture/reference/file-transfer.md).
