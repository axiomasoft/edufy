# Enrollment and transfers

Showcase owns the public application to a school. Contingent owns the student's school enrollment and class placement. The Showcase application action can accept a family’s request before staff identify the student account. The registered site route is a read-only page at `GET /showcase/{slug}`. Its middleware checks the private site lookup capability before invoking the controller. The default configuration returns HTTP 503 for the entire page, even for a published school. A browser intake form would need a submission endpoint connected to the owner action. [Showcase routes](https://github.com/axiomasoft/edufy/blob/main/modules/public/Showcase/routes.php) · [Service capabilities](https://github.com/axiomasoft/edufy/blob/main/architecture/manifests/capabilities.json)

## Set up the school and child account

School creation requires the onboarding capability, an authorized actor and an active country and region pair from Government. SchoolOrg associates the school key with that territory. Repeating a request for the same key and territory returns the existing school. Using the key for another territory fails. For a new installation, follow [First administrator and school](../../operations/runbooks/bootstrap.md).

Identity reads the school's child-account creation setting to determine the allowed route. In administrator-only mode the school creates the child's account. In parent self-service mode the decision calls for an invitation and a parent link. Hybrid mode accepts either channel. The link operation connects existing parent and student accounts. Consent for a particular purpose has a separate record. See [Access and privacy](../access-and-privacy.md).

## Read the school's public identity

The public school card has its own publication decision. SchoolOrg authorizes the mutation, records the revision and publishes a reference to the approved card. Withdrawing the card or deactivating its school records a withdrawal. Older publication events cannot restore a withdrawn revision during delivery or rebuild.

When Showcase renders a card, it asks SchoolOrg to confirm the reference and revision. An anonymous reader receives only the public reference and display name. A withdrawal, conflicting revision, unavailable owner or invalid reply produces no card. The SchoolOrg mutation authority and the Showcase owner reader have unavailable default bindings. Publishing an enrollment site is a separate workflow. [School card owner](https://github.com/axiomasoft/edufy/blob/main/modules/school/SchoolOrg/src/Application/PublicCard/PublicSchoolCardService.php) · [Anonymous rendering](https://github.com/axiomasoft/edufy/blob/main/modules/public/Showcase/src/Application/PublicCard/PublicSchoolCardShowcaseService.php)

## Admit a student

1. The intake action accepts the parent’s contact details for a published school site. An unpublished site refuses anonymous requests.
2. Authorized school staff take the request into review. They can record the child's grade level at review or supply a missing grade level later. Approval requires this information.
3. Staff approve or reject the request. An approved request is eligible for activation.
4. Activation sends the school, student, education form, effective date, actor and optional class and order references to the school enrollment owner. When School confirms the enrollment identifier, Showcase records it against the request.

A school enrollment records the student's relationship with the school over time. A class enrollment records placement. Changing classes within the school has a dedicated transition. For leave, promotion, expulsion and education form changes, see [Changes to a student’s school record](./student-record-changes.md).

## Move between schools

For a transfer between participating schools, the transfer process identifies the student, sending and receiving schools and active enrollment. The sending school records an agreed exit date and its exit order. Acceptance opens the receiving school enrollment with the transfer entry basis. Completion closes the sending enrollment, outstanding class placements and open leave episodes using the effective date.

The owner publishes the school enrollment changes. Clubs can close membership in the sending school's club while preserving memberships elsewhere. Historical records keep their original school context. Transfers with an external sending or receiving school use distinct transitions because only one school maintains its records in Edufy.

The application workflow lives in `modules/public/Showcase/src/Application/Enrollment/`. Activation and transfer decisions live in `modules/school/Contingent/src/Application/`. The enrollment request, transfer and club closure cases cover these boundaries.
