# Education data terminology

A school class, a teaching assignment and a club have distinct identities. This distinction matters when comparing Edufy records to the Ed-Fi and OneRoster vocabularies. The table records the conceptual correspondence used by the Clubs naming invariant. Wire operations and database migrations define the actual exchange and storage formats.

## Education data mapping

| Edufy record | Ed-Fi concept | OneRoster concept |
| --- | --- | --- |
| org_schools | School | Org |
| org_academic_years / org_terms | Session / GradingPeriod | AcademicSession |
| org_classes + idt_class_subjects | Section and CourseOffering | Class |
| idt_student_enrollments / idt_school_staff | StudentSectionAssociation / StaffSchoolAssociation | Enrollment |
| jrn_marks | Grade | LineItem and Result |

## Clubs

Clubs manages extracurricular membership, staff vetting, schedules and attendance in the School service. Keep a club's identifier distinct from the class and subject assignment used for a taught course. The module verifies this distinction in `Inv90NamingAndMappingTest`.
