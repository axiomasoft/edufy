# Marketplace and billing

Marketplace manages authors, listings, purchases and author settlement. Billing manages entitlements, payments, invoices and AI credit accounts. A buyer's purchase of learning material and a school's reservation of AI credits follow different processes.

## Publish and purchase a listing

1. An adult author submits a profile for verification and a listing for moderation. Publication requires prescreening and human approval.
2. The buyer selects the listing and the student who will receive access. An eligible adult student can buy for themselves. A purchase for a minor requires an eligible adult with the parent link. Missing age information or an unavailable age threshold prevents the purchase.
3. Marketplace creates a pending purchase. Payment confirmation changes its status and the settlement process records the author's share. Withdrawing the listing leaves an existing paid purchase recorded as paid.

Course listings need a readable underlying course before they can enter moderation. The default unavailable course reader blocks this step. Current sanctions or an open moderation report can also affect eligibility. A deployment needs the corresponding services and payment provider to complete the purchase. The module cases use controlled providers to exercise these decisions.

## Attend a paid live session

The Marketplace workflow checks listing-specific participation consent. Consent attached to another listing cannot authorize a seat. It checks the author's current verification and sanctions at start. If a minor holds a paid seat, recording is required. The check runs again when the session starts because a minor may have purchased access after scheduling. A refunded seat no longer counts toward that requirement.

Completing a session that requires recording needs the recording file. Permission to distribute the recording has its own consent. Starting a live session requires a configured conference provider. The marketplace tests include a refused start when that dependency is missing. [Live session cases](https://github.com/axiomasoft/edufy/blob/main/modules/commerce/Marketplace/tests/Feature/LiveSessionGuardTest.php)

## Reconcile an author payout or school invoice

For a confirmed author payout, a platform-authorized actor records the canonical author, reference and amount in RUB. Repeating the same payout returns its existing outcome. A conflicting reference payload, a different currency or a failed audit write leaves no new payout. A student's paid Marketplace access survives a transfer to another school. [Author payout cases](https://github.com/axiomasoft/edufy/blob/main/modules/commerce/Marketplace/tests/Feature/AuthorPayoutTest.php) · [Paid access after transfer](https://github.com/axiomasoft/edufy/blob/main/modules/commerce/Marketplace/tests/Feature/TransferAccessRetentionTest.php)

For school credit purchases, postpaid invoicing credits the account on issue. Prepaid invoicing credits the account on payment. Cancelling an issued postpaid invoice creates a compensating adjustment. Marking an invoice overdue leaves credits in the ledger. The school’s overdue policy can still block a new AI run. A payment refund and its ledger adjustment commit together. [Payment and invoice cases](https://github.com/axiomasoft/edufy/blob/main/modules/commerce/Billing/tests/Feature/Payments/PaymentsTest.php)

## Account for paid AI usage

An entitlement determines access to a feature. A credit reservation sets aside funds on the paying account for one operation. Billing checks available credits when admitting the reservation, including funds already committed to outstanding work.

| Outcome | Billing record |
| --- | --- |
| Request repeats with the same operation identity | The caller recovers the existing reservation. |
| The owner captures the reservation | Billing links one consumption entry to the reservation and paying account. |
| The owner releases it | Billing closes the reservation without a consumption entry. |
| The hold expires while settlement is unresolved | Funds remain reserved until explicit settlement resolves the outstanding work. |

The ledger retains immutable entries. School account reads preserve school scope and a fixed sequence boundary for paginated history. Invoices and provider payments have separate lifecycles, including confirmation, cancellation or refund where applicable.

Marketplace cases live in `modules/commerce/Marketplace/tests/Feature/`. Reservation, ledger and payment cases live in `modules/commerce/Billing/tests/Feature/`.
