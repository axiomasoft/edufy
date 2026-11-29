# Community and moderation

Messenger handles school messaging policy around Chatom channels and messages. Social handles posts, groups and polls with a school and audience context. Showcase owns the public news reader for a published school site. The ordinary site route requires a private owner lookup that defaults to unavailable.

## Send a protected message

Messenger resolves the actor and channel context and applies school messaging policy. Where prescreening applies, Moderation evaluates the submission. A held message enters the holding queue and stays outside the delivered conversation while it awaits a decision. Resolution determines whether the message can be released. Message history, hiding and investigation access have their own authorization checks.

The Chatom host requires explicit enablement in Community. A deployment also needs current school membership, identity and moderation decisions for the operations that use them.

## Promote school news

A school post starts with an audience. Public promotion is a separate action that identifies the source post, school and proposed public content. Social checks publication metadata, including the students depicted or named where applicable. Showcase builds public news from an explicitly promoted item. The original audience's access to the source post does not give the public access to the school feed.

The ordinary Social catalog currently closes actor resolution for publication and the approval step for promotion. A publication or promotion attempt through those actions stops before the driver and emits no post event. Showcase can read admitted public content. Its read path alone cannot publish a new school post. [Social publication boundary cases](https://github.com/axiomasoft/edufy/blob/main/modules/community/Social/tests/Feature/Contours/SocialModerationContourTest.php)

## Resolve a report

Moderation tracks complaints, held-content decisions, sanctions and appeals. A complaint records a reported problem. A sanction records a separate decision affecting an actor and can expire or be revoked. Consumers such as Marketplace can check current sanctions when deciding whether an author is eligible to teach. See [Complaints, sanctions and appeals](./complaints-and-appeals.md) for the reviewer, scope and handoff to School.

## Deliver a notification

Notifications resolves the category, eligible recipients, delivery channels and digest preferences. It persists a delivery intent so workers can resume after a failure. Parent delivery rechecks current kinship and visibility. A change of relationship can prevent delivery even after the notification was prepared.

A mandatory crisis category requires immediate in-app delivery even when optional channels are disabled or ordinary updates go into a digest. The worker retains outstanding work if it cannot establish the current recipient. The recorded inbox delivery and its receipt let other services verify what happened.

The relevant implementations live under `modules/community/`, `modules/moderation/Moderation/` and `modules/notifications/Notifications/`. The public news cases live in `modules/public/Showcase/tests/Feature/PublicNewsTest.php`.
