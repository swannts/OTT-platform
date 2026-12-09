# Pay-Per-View access lifecycle

The catalog's `available_for` value is the number of days after purchase during
which a customer may begin playback. For rentals, `access_duration` is the
number of days of playback access after first play. Verified payment
fulfillment snapshots those values separately into the purchase record:
`view_expiry_date` is the initial start deadline and `access_duration` is the
post-start duration. A one-time purchase has no post-start rental duration.

The first authorized playback request serializes on the customer's purchase,
sets `first_play_date`, and clears `view_expiry_date`. A purchase that has not
started is eligible only before its start deadline; a started rental remains
eligible only through `first_play_date + access_duration`. A started one-time
purchase remains eligible without a rental-duration cutoff. The legacy
`start-date` endpoint now uses the authenticated account and the same verified
purchase lookup; its client-supplied user ID is ignored.

Full refunds and explicit entitlement revocations are checked independently
from the date window. Confirmed full refunds use the existing `refunded`
payment state. Explicit revocation also records
`gateway_metadata.entitlement_revoked_at`, preserving partial-refund payment
status while denying playback. Existing refund policies determine whether a
partial refund revokes access.

Legacy purchases with a missing duration retain their stored pre-play expiry as
the compatibility boundary; the system does not invent a historical rental
duration. The source changes add no database migration. Regression tests cover
the configured availability window, first-play transition, duration expiry,
and explicit revocation, but database-backed and client runtime verification
remain deferred.
