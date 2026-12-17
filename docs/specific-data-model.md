# Data Model (Agent-First)

Data model for La Caracola (single-property rental management).

**Database type:** MySQL (prod) / SQLite (test)  
**Primary keys:** auto-increment on operational tables; `settings.key` is a string primary key.  
**Soft deletes:** enabled on `people` and `bookings`.

## Quick map

- Availability: `bookings` + `availability_blocks` + eligible `external_calendar_events` + serialized `property_availability_locks`
- Pricing: `pricing_rules` + `stay_discount_rules`
- Runtime DB settings: booking mode, editable pricing values, and non-secret Stripe payment policy
- Config source of truth: `config/apartment.php`
- Newsletter: `newsletter_templates` + immutable `newsletter_campaigns` snapshots + per-recipient `newsletter_deliveries` + `newsletter_suppressions`

---

## Entities

### Newsletter campaigns

`newsletter_templates` stores reusable bilingual structured-block documents. A send creates an immutable `newsletter_campaigns` snapshot, then one `newsletter_deliveries` row per normalized recipient. Delivery statuses are tracked independently so retries never recreate successful rows. `newsletter_suppressions` stores signed unsubscribe addresses and can be reactivated by an administrator with `manage_newsletter`.

Newsletter blocks are validated server-side; arbitrary HTML is not accepted. Images are uploaded through the protected admin endpoint and rendered with absolute URLs for email clients.

### 1. **users**

Admin accounts for the apartment management system. Supports multiple users with different roles.

| Field        | Type         | Notes                                     |
| ------------ | ------------ | ----------------------------------------- |
| `id`         | BIGINT PK    | Auto-increment                            |
| `role_id`    | BIGINT FK    | References `roles.id` (nullable, SET NULL) |
| `name`       | VARCHAR(255) | Admin display name                        |
| `email`      | VARCHAR(255) | Unique, used for login                    |
| `phone`      | VARCHAR(32)  | Contact phone, used for host keeper emails (nullable) |
| `tax_code` | VARCHAR(16) | Host owner's tax code (nullable) |
| `address_street` | VARCHAR(255) | Host owner's fiscal street address (nullable) |
| `address_zip` | VARCHAR(10) | Host owner's postal code (nullable) |
| `address_city` | VARCHAR(255) | Host owner's city (nullable) |
| `payment_beneficiary` | VARCHAR(255) | Bank-transfer beneficiary (nullable) |
| `payment_iban` | VARCHAR(34) | Bank-transfer IBAN (nullable) |
| `payment_bic` | VARCHAR(11) | Bank-transfer BIC/SWIFT (nullable) |
| `payment_enabled` | BOOLEAN | Selects this host owner as payment-data source (default false) |
| `password`   | VARCHAR(255) | Hashed (Laravel bcrypt)                   |
| `telegram_chat_id` | VARCHAR(64) | Telegram chat ID for notifications (nullable) |
| `telegram_notifications_enabled` | BOOLEAN | Effective per-user Telegram recipient flag (default false) |
| `created_at` | TIMESTAMP    |                                           |
| `updated_at` | TIMESTAMP    |                                           |

**Notes:**

- Multiple admin users supported with role-based access control
- `role_id` is nullable: a user without a role has no permissions (no access beyond login)
- Password change available in admin panel (`/admin/impostazioni/sicurezza`)
- Super admin created via `RoleSeeder` (assigned to `cronycles@gmail.com`)
- Telegram recipients require both a non-null `telegram_chat_id` and this flag set to true
- Payment details are used only for users with the `host_owner` role; the enabled host owner is the source for booking payment emails. At most one should be enabled operationally.

**Relations:**

- N → 1 `roles` (user belongs to one role)
- N ↔ N `permissions` via `user_permissions` (per-user overrides)

---

### 2. **people**

Guest/contact database. Records are created during booking requests or manually in admin panel.

| Field                      | Type         | Notes                                               |
| -------------------------- | ------------ | --------------------------------------------------- |
| `id`                       | BIGINT PK    | Auto-increment                                      |
| `first_name`               | VARCHAR(255) | Guest first name                                    |
| `last_name`                | VARCHAR(255) | Guest last name                                     |
| `email`                    | VARCHAR(255) | Email (nullable, unique)                            |
| `phone`                    | VARCHAR(30)  | Contact phone (nullable)                            |
| `birth_date`               | DATE         | Birth date (nullable)                               |
| `country_code`             | VARCHAR(3)   | ISO 3166-1 alpha-2/3 code (nullable)                |
| `document_type`            | VARCHAR(30)  | passport, id_card, driving_license, etc. (nullable) |
| `document_number`          | VARCHAR(60)  | Document ID number (nullable)                       |
| `newsletter_subscribed`    | BOOLEAN      | Default: false                                      |
| `newsletter_subscribed_at` | TIMESTAMP    | Subscription timestamp (nullable)                   |
| `created_at`               | TIMESTAMP    |                                                     |
| `updated_at`               | TIMESTAMP    |                                                     |
| `deleted_at`               | TIMESTAMP    | Soft delete timestamp (nullable)                    |

**Notes:**

- Soft deletes enabled; historical guest records are preserved
- Used for tracking guest information, contacts, and newsletter subscriptions
- Multiple bookings can reference the same person (returning guests)

**Relations:**

- 1 → N `bookings` (guest can have multiple stays)

---

### 3. **bookings**

Individual stay/reservation records linked to a primary guest.

| Field          | Type             | Notes                                              |
| -------------- | ---------------- | -------------------------------------------------- |
| `id`           | BIGINT PK        | Auto-increment                                     |
| `person_id`    | BIGINT FK        | References `people.id` (RESTRICT on delete)        |
| `booking_request_id` | BIGINT FK  | References `booking_requests.id` (nullable, SET NULL on delete) |
| `checkin`      | DATE             | Check-in date (inclusive)                          |
| `checkout`     | DATE             | Check-out date (exclusive)                         |
| `adults`       | UNSIGNED TINYINT | Number of adult guests (1-6)                       |
| `children`     | UNSIGNED TINYINT | Number of children (0-6)                           |
| `babies`       | UNSIGNED TINYINT | Number of babies (0-6)                             |
| `pets`         | UNSIGNED TINYINT | Number of pets (0-4, nullable)                     |
| `source`       | VARCHAR(30)      | Booking source: direct, airbnb, booking, interhome |
| `external_ref` | VARCHAR(60)      | Platform reference ID (nullable)                   |
| `notes`        | TEXT             | Internal notes (nullable)                          |
| `income_amount`| DECIMAL(8,2)     | Booking amount, whether received or still due (nullable) |
| `income_paid`  | BOOLEAN          | Incasso marcato come pagato (default: false)       |
| `income_paid_at` | DATE           | Actual booking receipt date (nullable; no checkout fallback) |
| `income_includes_cleaning` | BOOLEAN | Cleaning is included in the booking amount (default false) |
| `income_includes_linen` | BOOLEAN | Linen is included in the booking amount (default false) |
| `income_includes_parking` | BOOLEAN | Parking is included in the booking amount (default false) |
| `cleaning_amount` | DECIMAL(8,2)  | Costo pulizie associato alla prenotazione (nullable) |
| `cleaning_paid` | BOOLEAN         | Pulizie marcate come pagate (default: false)       |
| `linen_amount` | DECIMAL(8,2)     | Costo biancheria associato alla prenotazione (nullable) |
| `linen_paid`   | BOOLEAN          | Biancheria marcata come pagata (default: false)    |
| `parking_amount` | DECIMAL(8,2)   | Costo posto auto (ingresso) associato alla prenotazione (nullable, default 10€/notte) |
| `parking_paid` | BOOLEAN          | Posto auto marcato come incassato (default: false) |
| `parking_paid_at` | DATE          | Actual parking receipt date (nullable; follows booking receipt when included) |
| `services_paid_at` | DATE         | Shared cleaning and linen payment date (nullable; no checkout fallback) |
| `income_tax`   | BOOLEAN          | Incasso incluso nella dichiarazione dei redditi (default from config: true) |
| `cleaning_tax` | BOOLEAN          | Pulizie incluse nella dichiarazione dei redditi (default from config: true) |
| `linen_tax`    | BOOLEAN          | Biancheria inclusa nella dichiarazione dei redditi (default from config: true) |
| `parking_tax`  | BOOLEAN          | Posto auto incluso nella dichiarazione dei redditi (default from config: false) |
| `created_at`   | TIMESTAMP        |                                                    |
| `updated_at`   | TIMESTAMP        |                                                    |
| `canceled_at`  | TIMESTAMP        | Cancellation marker (nullable, indexed)            |
| `confirmation_sent_at` | TIMESTAMP | When the "booking confirmed — pay within 48h" email was manually sent (nullable) |
| `payment_received_sent_at` | TIMESTAMP | When the payment-received email was last sent (nullable) |
| `checkin_token` | VARCHAR(64)     | High-entropy public check-in token (nullable, unique; generated lazily on first need) |
| `checkin_token_expires_at` | TIMESTAMP | Token expiry, set to end of the checkout day when generated (nullable) |
| `checkin_completed_at` | TIMESTAMP | When the guest explicitly confirmed the online check-in (nullable) |
| `checkin_reminder_enabled` | BOOLEAN | Whether the automatic check-in reminder is enabled (default: true) |
| `checkin_reminder_sent_at` | TIMESTAMP | When the check-in reminder email was last sent, manually or automatically (nullable) |
| `review_token` | VARCHAR(64) | High-entropy public guest-review token (nullable, unique) |
| `review_token_expires_at` | TIMESTAMP | Review link expiry: checkout plus `config/apartment.php` review days (nullable) |
| `review_request_sent_at` | TIMESTAMP | When the guest review email was last sent (nullable) |
| `telegram_notified_at` | TIMESTAMP | When the booking summary was last sent via Telegram (nullable) |
| `locale`       | VARCHAR(5)       | Locale for the check-in page/emails (nullable, e.g. `it`/`en`/`fr`/`de`) |
| `deleted_at`   | TIMESTAMP        | Soft delete timestamp (nullable)                   |

**Notes:**

- The inclusion migration initializes existing cleaning and linen flags from their paid statuses and leaves parking excluded; it does not change payment dates or amounts.
- Soft deletes enabled for historical tracking
- `canceled_at` marks a booking as "canceled" without hard deletion (reversible)
- When `canceled_at IS NULL`, the booking is active; dates are blocked by its associated `availability_block`
- When `canceled_at IS NOT NULL`, the booking is inactive; the associated `availability_block` remains but is ignored in availability queries
- Availability blocks linked to canceled bookings can be safely deleted when the booking is fully deleted
- Indexed on `(checkin, checkout)` for efficient range queries
- `person_id` uses RESTRICT (not CASCADE) to prevent accidental deletion of bookings if a person is deleted
- `booking_request_id` links a booking back to the public availability request it originated from (for legal consent proof and traceability); set automatically when an admin confirms a pending request from the "Richieste" queue (see `docs/specific-tech-backend-doc.mdc` § Conferma richieste di disponibilità), or left NULL for bookings created directly/imported; set to NULL if the request is deleted
- `confirmation_sent_at` prevents accidentally sending the payment-confirmation email twice; the send action warns before resending if already set
- `checkin_token`/`checkin_token_expires_at` power the public online check-in link (see `docs/specific-tech-backend-doc.mdc` § Online check-in pubblico); not backfilled for existing bookings, generated on first need (e.g. when `BookingConfirmedMail` is sent)
- `checkin_completed_at` is the single source of truth for "guest completed online check-in"; the guest can still edit data afterwards without clearing this flag
- `review_token` is available from booking creation and expires after the configured post-checkout window; canceled bookings are rejected by the public review flow

**Relations:**

- N → 1 `people` (primary guest)
- N → 1 `booking_requests` (optional, originating public request)
- 1 → 1 `availability_blocks` (optional, via `booking_id`)

---

### 3b. **booking_requests**

Public "availability request" submissions (direct/private booking leads), kept as legal proof of consent to the House Rules and Short-Term Tourist Lease Agreement.

| Field                | Type             | Notes                                              |
| -------------------- | ---------------- | -------------------------------------------------- |
| `id`                 | BIGINT PK        | Auto-increment                                     |
| `first_name`         | VARCHAR(100)     | Requester first name (min 3 chars, enforced in `BookingController::requestAvailability`) |
| `last_name`          | VARCHAR(100)     | Requester last name (min 3 chars, enforced in `BookingController::requestAvailability`) |
| `email`              | VARCHAR(150)     | Requester email                                    |
| `phone`              | VARCHAR(30)      | Requester phone (nullable)                         |
| `checkin`            | DATE             | Requested check-in date                            |
| `checkout`           | DATE             | Requested check-out date                           |
| `adults`             | UNSIGNED TINYINT | Number of adult guests                             |
| `children`           | UNSIGNED TINYINT | Number of children (default: 0)                    |
| `message`            | TEXT             | Free-text message from the requester (nullable)    |
| `newsletter`         | BOOLEAN          | Newsletter opt-in (default: false)                 |
| `terms_accepted_at`  | TIMESTAMP        | When the House Rules / Lease Agreement checkbox was accepted |
| `terms_snapshot`     | JSON NULL        | Localized accepted section titles/text and content hash; nullable for legacy requests |
| `policy_snapshot`    | JSON NULL        | Non-secret cancellation/payment policy accepted with the request; nullable for legacy requests |
| `ip_address`         | VARCHAR(45)      | Requester IP address at submission time (nullable) |
| `user_agent`         | VARCHAR(255)     | Requester user agent at submission time (nullable) |
| `locale`             | VARCHAR(5)       | Locale captured at submission time (nullable, e.g. `it`/`en`/`fr`/`de`) |
| `stripe_payment_eligible` | BOOLEAN | Snapshot that Stripe was enabled when the request was submitted (default false) |
| `declined_at`        | TIMESTAMP        | When the owner declined the request without creating a booking (nullable) |
| `created_at`         | TIMESTAMP        |                                                     |
| `updated_at`         | TIMESTAMP        |                                                     |

**Notes:**

- `ip_address`/`user_agent` are stored solely as proof of legal consent for direct/private bookings; treat as personal data under GDPR (same handling as other guest data in this app).
- New requests persist the localized terms (`locale`, version hash, and rendered sections) and the non-secret policy values effective at consent. Approved offers inherit these snapshots; direct-checkout fallback copies the original offer snapshots. Existing rows remain null because their historical rendered terms cannot be reconstructed reliably.
- The cancellation-days value shown in the terms and saved in each snapshot comes from `PaymentPolicySettings`; later setting changes apply only to new consent and do not rewrite existing snapshots.
- `stripe_payment_eligible` prevents later activation from changing the payment path of requests submitted before Stripe was enabled; it is set at request submission and copied into the approved-request offer flow only after owner approval.
- Not soft-deleted; these are lightweight lead records, not reservations.
- "Pending" (awaiting owner action) means `declined_at IS NULL` AND no linked `Booking` exists (`BookingRequest::scopePending()`), **counting soft-deleted bookings as still existing** (relation query uses `withTrashed()`) — otherwise deleting the linked `Booking` later would resurrect an already-confirmed request into the queue. Declining keeps the row (and its consent proof) but removes it from the admin queue instead of deleting it.
- `first_name`/`last_name` are passed as-is (no string splitting/guessing) into `BookingCreationService::findOrCreatePerson()` when the request is confirmed, mirroring `people.first_name`/`last_name`.

**Relations:**

- 1 → 1 `bookings` (optional; set once the owner manually creates the confirmed admin booking for this request)

---

### 4. **financial_entries**

Financial records for extra money movements not linked directly to a booking.

| Field        | Type              | Notes                                                      |
| ------------ | ----------------- | ---------------------------------------------------------- |
| `id`         | BIGINT PK         | Auto-increment                                             |
| `type`       | ENUM('income','expense') | Ingresso o uscita                                         |
| `category`   | VARCHAR(60)       | Categoria libera (es.. manutenzione, utenze, altro)         |
| `description`| TEXT              | Descrizione opzionale                                       |
| `amount`     | DECIMAL(8,2)      | Importo in EUR                                              |
| `entry_date` | DATE              | Data dell'operazione                                        |
| `tax_declaration` | BOOLEAN      | Includi nella dichiarazione dei redditi (default: false)    |
| `created_at` | TIMESTAMP         |                                                            |
| `updated_at` | TIMESTAMP         |                                                            |

**Notes:**

- Usata per tracciare ingressi/uscite extra non direttamente legate a una prenotazione.
- `type` determina se la voce contribuisce agli ingressi o alle uscite.
- `tax_declaration = true` include la voce nella pagina Dichiarazione dei redditi.
- Viene inclusa nel calcolo dei totali finanziari nella dashboard.

**Relations:**

- None (standalone ledger entries)

---

### 5. **financial_attachments**

Documents attached to a financial movement (either a `FinancialEntry` or a `Booking`).

| Field             | Type         | Notes                                                        |
| ----------------- | ------------ | ------------------------------------------------------------ |
| `id`              | BIGINT PK    | Auto-increment                                               |
| `attachable_type` | VARCHAR(255) | Polymorphic parent class (e.g. `App\Models\FinancialEntry`)  |
| `attachable_id`   | BIGINT       | Polymorphic parent ID                                        |
| `original_name`   | VARCHAR(255) | Original file name as uploaded by the user                   |
| `stored_path`     | VARCHAR(500) | Relative path inside `storage/app/private/`                  |
| `mime_type`       | VARCHAR(100) | MIME type of the file (nullable)                             |
| `size`            | BIGINT UNSIGNED | File size in bytes (nullable)                              |
| `created_at`      | TIMESTAMP    |                                                              |
| `updated_at`      | TIMESTAMP    |                                                              |

**Notes:**

- Files are stored in `storage/app/private/finance-attachments/{type}s/{id}/` (private, non web-accessible).
- Accessed only via `GET /admin/allegati/{attachment}/download` (requires `view_accounting` permission).
- Accepted formats: PDF, JPG, PNG, DOC, DOCX, XLS, XLSX — max 10 MB.
- Deleting an attachment also physically removes the file from disk.
- Index on `(attachable_type, attachable_id)` for efficient polymorphic lookups.

**Relations:**

- N → 1 `financial_entries` OR `bookings` (polymorphic via `attachable`)

---

### 5. **availability_blocks**

Explicit date ranges when the apartment is unavailable (booked, maintenance, or manual owner block).

| Field        | Type        | Notes                                        |
| ------------ | ----------- | -------------------------------------------- |
| `id`         | BIGINT PK   | Auto-increment                               |
| `start_date` | DATE        | Block start date (inclusive)                 |
| `end_date`   | DATE        | Block end date (exclusive)                   |
| `reason`     | VARCHAR(30) | `booked`, `owner`, `maintenance`, `pending`, `pending_payment` |
| `booking_id` | BIGINT FK   | References `bookings.id` (nullable, CASCADE) |
| `booking_request_id` | BIGINT FK | References `booking_requests.id` (nullable, CASCADE; unique) |
| `notes`      | TEXT        | Reason details (nullable)                    |
| `created_at` | TIMESTAMP   |                                              |
| `updated_at` | TIMESTAMP   |                                              |

**Notes:**

- Blocks created automatically when bookings are made or imported
- Manual blocks (reason: owner) are created by admin directly
- Indexed on `(start_date, end_date)` for range queries
- `booking_id` is nullable: blocks with `booking_id IS NULL` are manual blocks, pending request blocks, or direct-payment holds
- `booking_request_id` links a temporary `pending` block to the public request that created it; it is cleared when the request is confirmed and the block is linked to the resulting booking
- Pending request blocks use check-in inclusive / check-out exclusive semantics, matching bookings. They are deleted when the request is declined or permanently deleted.
- Direct-payment holds use reason `pending_payment`, link back from `payment_offers.availability_block_id`, and use check-in inclusive / checkout exclusive dates. They appear in the public date picker, admin calendar, iCalendar export, and Google push until the block is removed or converted; the deadline alone does not remove it. Only the payment lifecycle releases them after safe cancellation or confirmed unpaid expiry. Manual-block routes cannot edit or delete them.
- When a booking is hard-deleted, its associated block is also deleted (CASCADE)
- When a booking is marked canceled (`canceled_at != null`), the block is NOT deleted, but availability queries exclude the canceled booking's dates

**Relations:**

- N → 1 `bookings` (optional, can be created for manual blocks without booking)
- N → 1 `booking_requests` (optional, for temporary pending blocks)

---

### 5b. **external_calendar_providers**

Fixed iCalendar provider configuration and last synchronization state. The Settings page creates one record for each supported key: `airbnb`, `booking`, `hometogo`, and `google_calendar`.

| Field | Type | Notes |
| --- | --- | --- |
| `id` | BIGINT PK | Auto-increment |
| `key` | VARCHAR, unique | Stable supported-provider key |
| `url` | VARCHAR, nullable | Provider iCalendar URL |
| `enabled` | BOOLEAN | Excludes retained events when false |
| `sync_status` | VARCHAR(30) | `never_synced`, `syncing`, `success`, or `error` |
| `last_sync_attempt_at` | TIMESTAMP, nullable | Latest sync start |
| `last_successful_sync_at` | TIMESTAMP, nullable | Required before events affect availability |
| `imported_event_count` | UNSIGNED INTEGER | Current-event count from the latest valid feed |
| `latest_error` | TEXT, nullable | Latest HTTP/download/parse failure |

Index: `(enabled, last_successful_sync_at)`.

**Relations:** 1 -> N `external_calendar_events`.

### 5c. **external_calendar_events**

Current normalized blocks imported from one provider. No guest, summary, description, source reference, or event-history data is stored.

| Field | Type | Notes |
| --- | --- | --- |
| `id` | BIGINT PK | Auto-increment |
| `external_calendar_provider_id` | BIGINT FK | References `external_calendar_providers.id`, cascade delete |
| `external_uid` | VARCHAR | Provider VEVENT UID, used for diagnostics/idempotency |
| `start_date` | DATE | Included local Europe/Rome day |
| `end_date` | DATE | Excluded local Europe/Rome day |

Unique key: `(external_calendar_provider_id, external_uid)`. Availability index: `(start_date, end_date)`.

Provider events are replaced only after an entire feed validates. Failed feeds preserve the previous rows; a valid empty feed clears them.

---

### Booking payment records

These additive tables preserve the existing booking/accounting records and keep the provider-specific attempt history separate from a booking. Monetary payment values are stored as integer cents; payment records survive physical deletion of a linked booking or request.

#### `payment_offers`

One offer per approved-request or direct-booking flow. Stores the flow/state, hashed public token, booking/request/block links, stay dates, authorized amount/currency, locale, guest snapshot, integer-cent `price_snapshot`, exact localized terms snapshot/hash, policy snapshot, and consent evidence. Approved-request offers reuse the originating request's consent and policy snapshots rather than taking current settings. `indicative_deadline_at` and `hold_expires_at` are separate: the indicative deadline is not an expiry or cancellation time; only a direct checkout hold uses `hold_expires_at`. Direct offers and their `pending_payment` availability blocks are created together under the property availability lock. Owner cancellation audit is stored in `cancellation_confirmed_by`, `cancellation_confirmed_at`, and `cancellation_snapshot`; deleting the linked user nulls the actor reference without deleting the payment history.

#### `payment_attempts`

Each checkout attempt belongs to an offer and records provider identity, provider session/payment IDs, account and test/live mode, idempotency key, amount/currency, payment state, processing/paid/expiry timestamps, and nullable fee/net values. `provider_snapshot.checkout_creation_started` is a durable one-time creation claim; `stripe_charge_id`, `financial_checked_at`, and `financial_sync_attempted_at` track the verified financial refresh without treating missing fee/net values as zero. When there is no active inbox event, `reconciliation_error` and `financial_reconciliation_error` retain the latest actionable provider error until a successful retry. An ambiguous checkout creation is not automatically repeated. Provider IDs are unique per provider; attempt history cannot be deleted while financial records reference it.

#### Payment state and release paths

Scheduled reconciliation processes verified inbox events and provider state and releases only definitively unpaid direct holds. Admin cancellation of an approved booking safely expires a known open Checkout session outside the database lock, then rechecks attempts and verified success events. Processing/uncertain status or provider unavailability requires an explicit owner confirmation before revoking the offer and setting `canceled_at`; the confirmed user/time and attempt/provider-status snapshot remain on the offer. Unresolved attempts continue through reconciliation, and later success is recorded as `conflict`, never as a paid/confirmed booking; the owner is shown a manual-refund warning and receives an operational alert. Deleting the linked request or booking nulls its foreign key while retaining offer, attempt, and audit history. Resending an approved offer revokes its previous token before creating the replacement; active or uncertain attempts and unresolved success events block replacement. A send that fails or has an ambiguous result leaves the replacement unpayable until a retry successfully sends it. Final guest, owner, and host-keeper communications are queued only in the same transaction that records a verified, non-conflicting payment.

| Offer state | Current meaning and release/intervention path |
| --- | --- |
| `open` | Payable subject to flow, availability, and deadline checks. A direct hold can be cancelled by `cancelOffer()` only without an unresolved attempt; a created attempt explicitly marked unclaimed can be cancelled safely. An approved offer's indicative deadline alone changes nothing; owner cancellation safely invalidates any known open session before revoking the offer and cancelling its booking. |
| `processing` | An attempt is processing or uncertain, or an owner cancellation is waiting for provider session invalidation; retain the hold or booking while the outcome is investigated. A confirmed open session can restore an uncertain attempt to open; explicit owner-confirmed cancellation may release an approved booking while retaining the unresolved attempt for reconciliation. |
| `paid` | `finalizeVerifiedPayment()` recorded a verified success and linked the booking; direct hold becomes a booked block. Dates remain blocked by the booking, whose cancellation is separate from payment/refund handling. |
| `cancelled` | `cancelOffer()` revokes a direct offer and removes its hold. Owner cancellation of an approved booking also revokes its offer and sets the booking's `canceled_at`; payment history and any owner-confirmation audit are retained. A subsequent verified success is quarantined as `conflict`, leaves the booking unconfirmed, and requires manual refund. |
| `expired` | `releaseExpiredDirectHold()` revoked the direct offer and removed its hold; late verified success is quarantined as `conflict`. Approved indicative deadlines never cause this transition. |
| `conflict` | A verified success cannot safely finalize, for example after a terminal attempt or an availability conflict. Investigate payment and availability; any surviving hold remains blocked. Offer conflicts and late payments are visible to accounting users and trigger deduplicated owner alerts; any refund is initiated manually in Stripe and synchronized as a separate financial record. External-calendar conflicts are separately recorded in `payment_conflicts` and resolved with an audit note only. |

| Attempt state | Current meaning and release/intervention path |
| --- | --- |
| `created` | Attempt reserved with a stable idempotency key; checkout creation can be claimed once. An explicitly unclaimed creation can be cancelled or safely expired. Reconciliation can recover a claimed session using Stripe metadata or a signed notification; an unidentified claimed or legacy attempt remains blocked. |
| `open` | Provider checkout exists; retrieve it on retry. Owner cancellation first invalidates it through the provider and proceeds only after a definitive non-payment result. An expired approved session can transition to `expired` and be replaced by a new attempt. |
| `processing` | Payment may be in flight, provider success awaits verification, or session invalidation for owner cancellation is pending; normally keep dates blocked and investigate/reconcile. An explicit owner-confirmed approved-booking cancellation may release dates while preserving this attempt for reconciliation. |
| `uncertain` | Provider outcome is unknown; keep dates blocked and reconcile the same attempt. An ambiguous session creation is not retried automatically; Stripe metadata or a signed notification may recover its session/payment ID. An explicit owner-confirmed approved-booking cancellation may release dates while preserving this attempt and audit history. |
| `paid` | Verified success was recorded; normal finalization keeps dates booked, while late or conflicting success sets the offer to `conflict`. Investigate conflicts separately; a paid attempt prevents expiry release. |
| `failed` | Definite failure permits a new attempt while the offer is eligible; otherwise a direct hold still needs safe cancellation or expiry release. A later verified success is quarantined as a conflict. |
| `cancelled` | A created attempt was cancelled with its offer; direct hold is removed, but an approved booking remains blocked until separately cancelled. Late verified success is quarantined as a conflict. |
| `expired` | Checkout is no longer usable or a direct hold was safely released. An approved offer can create a new attempt; direct hold removal requires the separate release transition. Late verified success is quarantined as a conflict. |

`releaseExpiredDirectHold()` refuses paid or terminal offers, paid attempts, and unresolved success notifications. After the direct deadline, created attempts explicitly marked unclaimed can be expired; other created, open, processing, or uncertain attempts prevent release unless the caller has established that no payment can still succeed. The scheduler does not use this override: it first verifies and resolves each attempt against the provider, then calls the method without confirmation. A hold with an unidentified in-flight creation remains blocked.

#### `payment_event_inbox`

Durable provider notification inbox, unique by `(provider, provider_event_id)`. Stores event type, account/mode, normalized status, offer/attempt and provider IDs, amount/currency, allowlisted object details, processing state/attempt count, receive/provider timestamps, and processing error. `provider_created_at` is serialized and read in UTC; the normalized payload also retains its Unix timestamp. It does not store raw webhook bodies or customer details. Signature-verified payment events require the exact gross amount and eligible success states; refund/dispute events allow a positive amount no greater than gross and are revalidated from Stripe's current financial objects. Mismatches, late successes, unsupported events, and events arriving before their provider ID is recorded are `review` with a reason. Duplicate IDs do not overwrite the original record. Each-minute reconciliation retries `received` events and recoverable `review` cases (`session_mismatch`, `payment_mismatch`, and `state_mismatch`), marks resolved events `processed`, and retains other mismatches for investigation; neither inbox receipt nor a browser return confirms payment.

#### `payment_notification_outbox`

Retryable email/Telegram notifications with a unique idempotency key, channel/type, recipient/payload, delivery state (`pending`, `processing`, `sent`, or `failed`), delivery-attempt count, retry time/error, and optional offer/attempt/booking links. Alert keys are deduplicated per source, channel, and recipient; final Stripe communication keys are deduplicated per attempt, message type, and recipient. Final message types cover the localized guest confirmation, owner notice, and per-host-keeper operational summary; the host-keeper message contains no guest payment amount. Failed sends keep a reason and retry time and can be manually retried by accounting users. The guest `payment_received_sent_at` timestamp is set only when its confirmation delivery succeeds. Linked financial and notification history is retained when a booking is removed.

#### `payment_refunds` and `payment_disputes`

Provider refund/dispute history belongs to a payment attempt and is deduplicated by provider object ID. Amount, currency, status, timestamps, and provider snapshot remain separate from the booking's gross receipt. Refunds are initiated manually in Stripe; signed events trigger an authoritative server-side refresh, with daily reconciliation as a recovery path. Only `succeeded` refunds with a provider timestamp create dated negative income movements, and they appear in the tax declaration only when the booking's income tax flag is set. Known Stripe fees are separate expenses dated to the verified payment; unavailable fees/net values stay pending. Neither refunds nor fees rewrite the gross booking amount or mark parking, cleaning, or linen paid. Disputes are displayed and alerted for review but are not automatically classified as refunds or expenses.

#### `payment_conflicts`

An external-calendar overlap is recorded during a successful provider sync or immediately before payment finalization. A SHA-256 `conflict_key` identifies the provider, external UID, booking (or availability hold, falling back to the offer ID), and event date range, so reimporting a feed does not duplicate the conflict. The row preserves provider/event UID and date snapshots plus optional links to the current event, provider, offer, attempt, booking, and resolving user; deleting/replacing a feed row or deleting a linked booking/provider does not erase the conflict snapshot. Known site-export UIDs (`booking|request|payment-hold|block` plus the local ID and configured host) are treated as echoes, not external conflicts.

Open conflicts are queued through `payment_notification_outbox` for the payment owner by email and, when configured, Telegram. Users with `view_accounting` can record a resolution note, actor, and timestamp on the admin payment-alert page. Resolution is audit-only: it does not cancel a booking, change payment state, or initiate a refund. If a verified payment overlaps a known external event, the attempt remains paid for accounting, the offer is marked `conflict`, and no booking conversion or final guest/host-keeper confirmation is sent.

#### `property_availability_locks`

Contains the seeded `primary` property row used to serialize local availability checks and writes inside a database transaction. MySQL row locking is required for concurrent production requests; SQLite tests alone do not prove this behavior.

---

### 6. **pricing_rules**

Recurring annual pricing rules defining price per night for specific date ranges.

Dates are stored as **month/day pairs (no year)** — rules repeat annually, unless a specific `year` override is set.

| Field             | Type              | Notes                                                              |
| ----------------- | ----------------- | ------------------------------------------------------------------ |
| `id`              | BIGINT PK         | Auto-increment                                                     |
| `start_month`     | UNSIGNED TINYINT  | Start month (1-12)                                                 |
| `start_day`       | UNSIGNED TINYINT  | Start day (1-31)                                                   |
| `end_month`       | UNSIGNED TINYINT  | End month (1-12)                                                   |
| `end_day`         | UNSIGNED TINYINT  | End day (1-31)                                                     |
| `year`            | UNSIGNED SMALLINT | Nullable. If set, rule applies ONLY to that year (movable holidays)|
| `price_per_night` | UNSIGNED SMALLINT | Price in EUR cents (e.g., 10000 = €100.00)                         |
| `note`            | STRING/TEXT       | Nullable free-text label shown in admin (e.g. "Picco Estivo")      |
| `created_at`      | TIMESTAMP         |                                                                     |
| `updated_at`      | TIMESTAMP         |                                                                     |

**Notes:**

- Rules are recurring annually by default (e.g., Jun 01 - Aug 31 repeats every year)
- If `year` is set, the rule matches only that calendar year and **takes priority over recurring rules** for that year (used for movable holidays like Easter/Pentecost, whose month/day shifts every year and can't be expressed as a fixed recurring window)
- Multiple rules can coexist; the system selects the most applicable rule for a given date: year-specific match first, then the most specific (narrowest date range) recurring rule
- Prices are stored as cents (integers) to avoid float precision issues
- Rules are set by admin in `/admin/prezzi`
- Bulk adjustment available to apply a fixed EUR increase/decrease to all rules
- Indexed on `(start_month, start_day, end_month, end_day)` and `(year, start_month, start_day, end_month, end_day)` for efficient range lookups
- The `pricing:sync-easter {year?}` Artisan command (scheduled yearly every Nov 1st, see `routes/console.php`) computes real Easter Sunday (Meeus/Jones/Butcher algorithm) and upserts a year-specific "Pasqua {year}" rule automatically. Pentecost/Pfingstferien is **not** auto-computed (depends on published German school holiday calendars, not a fixed offset from Easter) — must be reviewed/updated manually each year as a `year`-specific rule.

**Relations:**

- None (standalone rules)

---

### 7. **stay_discount_rules**

Tiered discounts applied to stay cost (not cleaning fee) based on number of nights.

| Field              | Type             | Notes                                                |
| ------------------ | ---------------- | ---------------------------------------------------- |
| `id`               | BIGINT PK        | Auto-increment                                       |
| `min_nights`       | UNSIGNED TINYINT | Minimum nights to qualify (e.g., 4)                  |
| `max_nights`       | UNSIGNED TINYINT | Maximum nights for rule (nullable; NULL = unlimited) |
| `discount_percent` | UNSIGNED TINYINT | Discount percentage (0-100, e.g., 10 = 10% off)      |
| `is_active`        | BOOLEAN          | Toggle rule on/off (default: true)                   |
| `priority`         | UNSIGNED TINYINT | Application order (lower = higher priority)          |
| `created_at`       | TIMESTAMP        |                                                      |
| `updated_at`       | TIMESTAMP        |                                                      |

**Notes:**

- Example: "4-6 nights: 10%", "7+ nights: 15%"
- Discounts apply only to the base stay cost, NOT to cleaning fee
- Multiple rules can match a given night count; only the highest-priority active rule is applied
- If `max_nights IS NULL`, the rule applies to all stays >= `min_nights`
- Rule scope: selected in admin panel `/admin/sconti-soggiorno`

**Relations:**

- None (standalone rules)

---

### 8. **settings**

Key-value store for dynamic runtime configuration. Persists admin-level preferences.

| Field   | Type            | Notes                                             |
| ------- | --------------- | ------------------------------------------------- |
| `key`   | VARCHAR(255) PK | Setting name (e.g., 'booking_mode')               |
| `value` | TEXT            | Setting value (stored as string; parse as needed) |

**Currently stored keys include:**

- `booking_mode` (values: 'form', 'external', or 'direct') — whether public booking uses owner-approved requests, an external link, or direct Stripe payment; direct requires Stripe to be enabled and configured
- `booking_external_url` (values: URL string) — external booking platform URL when `booking_mode = 'external'`
- `stripe_enabled` — explicit activation flag; defaults to false
- `stripe_approved_payment_period_hours` — indicative approved-offer period, default 48 hours; never auto-cancels a booking
- `stripe_direct_hold_minutes` — direct checkout hold, default 30 minutes
- `stripe_processing_alert_minutes` — stale processing alert threshold, default 60 minutes
- `stripe_free_cancellation_days` — cancellation policy snapshot default, 14 days
- `pricing_*` keys for editable pricing/tax/portal settings, as listed in the backend documentation

**Notes:**

- No timestamps (`created_at`, `updated_at`)
- Queries use `Setting::get(key, default)`
- Payment-policy values are authorized, bounded, and edited through `PUT /admin/impostazioni/pagamenti` under `manage_settings`; defaults live in `config/apartment.php`.
- Stripe credentials and provider mode (`STRIPE_KEY`, `STRIPE_SECRET`, `STRIPE_WEBHOOK_SECRET`, `STRIPE_MODE`) are environment-only and are never stored in `settings`.
- **Not used** for stable apartment settings such as `max_nights` and `hide_price_from` — those remain in `config/apartment.php`.
- Updated from `/admin/impostazioni`

**Relations:**

- None (standalone key-value)

---

### 9. **roles**

Predefined admin roles. Not dynamically creatable via UI — managed via seeders.

| Field         | Type         | Notes          |
| ------------- | ------------ | -------------- |
| `id`          | BIGINT PK    | Auto-increment |
| `name`        | VARCHAR(255) | Unique slug (e.g., `super_admin`, `host_keeper`) |
| `description` | VARCHAR(255) | Human-readable description (nullable) |
| `telegram_notifications_enabled` | BOOLEAN | Default Telegram recipient flag for users in this role |
| `created_at`  | TIMESTAMP    |                |
| `updated_at`  | TIMESTAMP    |                |

**Seeded roles:**
- `super_admin`: full access to all features
- `host_owner`: full access except `manage_users` and `import_pdf`
- `host_keeper`: viewer only (calendar, bookings without `income_amount`, guests)

The seeded roles `super_admin`, `host_owner`, and `host_keeper` default this flag to true;
other roles default to false. Changing a user's role resets the user flag to the new role's
default, after which it can be adjusted manually in the user edit form.

**Relations:**
- 1 → N `users`
- N ↔ N `permissions` via `role_permissions`

---

### 10. **permissions**

Feature-level permission slugs. Defined once in `PermissionSeeder`.

| Field         | Type         | Notes          |
| ------------- | ------------ | -------------- |
| `id`          | BIGINT PK    | Auto-increment |
| `name`        | VARCHAR(255) | Unique slug (e.g., `view_bookings`, `manage_pricing`) |
| `description` | VARCHAR(255) | Human-readable description (nullable) |
| `created_at`  | TIMESTAMP    |                |
| `updated_at`  | TIMESTAMP    |                |

**Defined permissions:** `view_bookings`, `manage_bookings`, `import_pdf`, `view_people`, `manage_people`, `view_calendar`, `manage_calendar`, `view_accounting`, `manage_pricing`, `manage_settings`, `manage_newsletter`, `manage_users`

**Relations:**
- N ↔ N `roles` via `role_permissions`
- N ↔ N `users` via `user_permissions` (per-user overrides)

---

### 11. **review_translations**

Localized review content. The `text` field may be null when only one of the
optional feedback fields is available for that locale.

| Field | Type | Notes |
| --- | --- | --- |
| `id` | BIGINT PK | Auto-increment |
| `review_id` | BIGINT FK | References `reviews.id`, cascade delete |
| `locale` | VARCHAR(5) | `it`, `en`, `fr`, or `de` |
| `text` | TEXT | Main review text, nullable for feedback-only translations |
| `liked_text` | TEXT | What the guest liked, nullable |
| `disliked_text` | TEXT | What the guest did not like, nullable |

Unique key: `(review_id, locale)`.

The `reviews.rating` field is an unsigned tiny integer from 1 to 10.

Each review also stores `original_locale`, the language used by the guest. A guest edit
deletes all existing translations, writes only the newly submitted language, and hides the
review again for manual approval.

The `reviews.private_comment` field is a nullable TEXT containing the guest's optional
private comment for the owner. It is not localized, is never rendered in public review
pages, and remains attached to the review when the guest edits the public review form.

---

### 12. **role_permissions** *(pivot)*

| Field           | Type      | Notes                     |
| --------------- | --------- | ------------------------- |
| `role_id`       | BIGINT FK | References `roles.id`     |
| `permission_id` | BIGINT FK | References `permissions.id` |

Primary key: `(role_id, permission_id)`

---

### 13. **user_permissions** *(pivot)*

Per-user permission overrides, additive to the user's role permissions. `manage_users` is excluded by application logic (non-delegable).

| Field           | Type      | Notes                     |
| --------------- | --------- | ------------------------- |
| `user_id`       | BIGINT FK | References `users.id`     |
| `permission_id` | BIGINT FK | References `permissions.id` |

Primary key: `(user_id, permission_id)`

---

### 14. **interhome_pdf_import_logs**

Log entries for PDF imports from Interhome platform (one entry per import session).

| Field            | Type              | Notes                               |
| ---------------- | ----------------- | ----------------------------------- |
| `id`             | BIGINT PK         | Auto-increment                      |
| `file_name`      | VARCHAR(255)      | Uploaded PDF filename               |
| `bookings_count` | UNSIGNED SMALLINT | Number of bookings parsed           |
| `imported_count` | UNSIGNED SMALLINT | Number of bookings actually created |
| `errors`         | JSON              | Array of error messages (nullable)  |
| `created_at`     | TIMESTAMP         |                                     |

**Notes:**

- Each import (preview + confirm) creates one log entry
- `errors` is a JSON array documenting any validation/creation failures
- Used for audit trail and debugging import issues
- Bookings imported from Interhome get `source = 'interhome'` and `external_ref = '<interhome-reservation-number>'`

---

### 15. **countries** *(lookup — no timestamps)*

Reference table seeded from `resources/data/AlloggiatiWeb/stati.csv` (236 rows). Single source of truth for country selection in all forms (person form, guest-reporting).

| Field             | Type         | Notes                                             |
| ----------------- | ------------ | ------------------------------------------------- |
| `id`              | BIGINT PK    | Auto-increment                                    |
| `iso2`            | CHAR(2)      | ISO 3166-1 alpha-2 code (nullable, unique). NULL for countries not yet mapped. |
| `name_it`         | VARCHAR(150) | Italian name (title-cased)                        |
| `alloggiati_code` | CHAR(9)      | 9-digit Alloggiati Web code (nullable, unique)    |

**Notes:**

- Seeded once from `stati.csv`; re-seed with `CountriesSeeder` if needed.
- Forms filter `whereNotNull('iso2')` — currently 89 countries are selectable.
- `alloggiati_code` is the driver-specific code; no other driver needs to know it.
- `Person.country_code`, `birth_country_code`, `nationality_code`, `document_issue_country_code` all store `iso2` values.

---

### 16. **municipalities** *(lookup — no timestamps)*

Reference table seeded from `resources/data/AlloggiatiWeb/comuni.csv` (11 294 rows). Used for Italian municipality lookup by `ItalianMunicipalities` helper.

| Field        | Type         | Notes                                              |
| ------------ | ------------ | -------------------------------------------------- |
| `id`         | BIGINT PK    | Auto-increment                                     |
| `code`       | CHAR(9)      | 9-digit Alloggiati Web code                        |
| `name`       | VARCHAR(150) | Municipality name (UPPERCASE, as in official CSV)  |
| `province`   | CHAR(2)      | 2-char province abbreviation                       |
| `expires_at` | DATE         | NULL = currently valid; non-NULL = historical entry |

**Notes:**

- `expires_at IS NULL` → comune attivo; `IS NOT NULL` → comune storico (fuso/rinominato).
- Lookup via `ItalianMunicipalities::findCode($name, $province)` — case-insensitive, prefers active entries.
- Indexed on `(name, province)` and `code`.

---

### 17. **guest_types** *(lookup — no timestamps)*

Reference table for AlloggiatiWeb guest type codes (5 rows, seeded from `tipo_alloggiato.csv`).

| Field               | Type       | Notes                                          |
| ------------------- | ---------- | ---------------------------------------------- |
| `id`                | BIGINT PK  | Auto-increment                                 |
| `code`              | CHAR(2)    | AlloggiatiWeb code: 16–20 (unique)             |
| `name_it`           | VARCHAR(80)| Human-readable Italian label                   |
| `requires_document` | BOOLEAN    | False for types 19 (Familiare) and 20 (Membro gruppo) |

**Notes:**

- Used to populate the "Tipo alloggiato" dropdown in the guest-reporting form.
- `requires_document` reflects the AlloggiatiWeb spec: types 19/20 must have blank document fields.


**Relations:**

- None (audit log only)

---

## Relationship Summary

```
users (N) ──→ (1) roles
users (N) ↔↔ (N) permissions  [via user_permissions — per-user overrides]
roles (N) ↔↔ (N) permissions  [via role_permissions]

people (1) ──→ (N) bookings
bookings (N) ──→ (1) people
bookings (1) ──→ (1) availability_blocks (optional)
availability_blocks (N) ──→ (1) bookings (optional)
external_calendar_providers (1) ──→ (N) external_calendar_events

financial_entries (1) ──→ (N) financial_attachments (polymorphic)
bookings (1) ──→ (N) financial_attachments (polymorphic)

pricing_rules: standalone (recurring annual rules)
stay_discount_rules: standalone (tiered discount rules)
settings: standalone (key-value configuration)
payment_offers (1) ──→ (N) payment_attempts
payment_attempts (1) ──→ (N) payment_event_inbox
payment_attempts (1) ──→ (N) payment_refunds / payment_disputes
payment_offers / payment_attempts / bookings (optional) ──→ (N) payment_notification_outbox
payment_offers / payment_attempts / bookings / external_calendar_events (optional) ──→ (N) payment_conflicts
property_availability_locks: seeded singleton serialization row
interhome_pdf_import_logs: standalone (audit log)
countries: standalone lookup (seeded from stati.csv)
municipalities: standalone lookup (seeded from comuni.csv)
guest_types: standalone lookup (seeded from tipo_alloggiato.csv)
```

---

## Key Design Notes

1. **Multi-user admin with RBAC:** multiple admin users with predefined roles (`super_admin`, `host_keeper`). Hybrid model: role permissions + per-user overrides. See `docs/specific-tech-backend-doc.mdc` for authorization patterns.

2. **Cancellation semantics:**
    - `canceled_at != null` means booking is inactive but preserved in history.
    - Its linked `availability_block` remains in DB.
    - Public availability queries ignore canceled bookings.
    - Restore is allowed only without conflicts.

3. **Hard delete semantics:**
    - Physical booking deletion removes the linked `availability_block`.

4. **Recurring pricing only:**
    - `pricing_rules` uses only `start_month`, `start_day`, `end_month`, `end_day`.
    - Legacy `start_date`/`end_date` were removed (do not reintroduce).

5. **Config vs settings precedence:**
    - `config/apartment.php` is the source of truth for booking defaults (`min_nights`, `cleaning_fee`, `hide_price_from`).
    - `settings` persists editable operational preferences, pricing values, and non-secret payment policy; provider credentials remain environment-only.
    - iCalendar token, timezone, timeout, and fixed provider list are stable values in `config/apartment.php`; provider URLs, enabled state, and sync status are operational DB data.
