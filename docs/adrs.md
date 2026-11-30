# Architecture decision records

## ADR-001 — Local Compose and database ownership

**Status** Accepted for the POC.

Run local Linux containers. Booking, inventory, payment, notification and channel sync reuse one Laravel build. Each service connects with a separate MySQL user to its own database on a shared MySQL 8.4 instance. This exercises database ownership with modest machine requirements. The CSV importer is an offline operator tool with write access to the booking and inventory schemas.

## ADR-002 — Kong routing and Keycloak authorization

**Status** Accepted for the POC.

Kong routes public application endpoints in DB-less mode. Keycloak provides login, browser Authorization Code with PKCE, realm roles and signed access tokens. Laravel verifies token signature, issuer, expiry and audience and checks role and ownership. Guest can book and simulate their own payments, Host can list rooms, and Admin can inspect all bounded service views. Internal REST calls use an isolated Compose network and a demo shared secret. The separate password-grant client exists for repeatable tests.

## ADR-003 — SQL reservations and Kafka delivery

**Status** Accepted for the POC.

Inventory serializes hold creation with a row lock on the physical room. Dates use half-open intervals. Confirmed holds and unexpired pending holds block overlaps. Redis caches room metadata for 30 seconds. MySQL answers every availability and reservation decision. Local database mutations and outbox inserts share a transaction. Workers publish with broker acknowledgement, and consumers record inbox IDs in the same transaction as their local effects before committing offsets. A replay of an inventory confirmation REST call returns the existing state.

## ADR-004 — Simulated provider and legacy import

**Status** Accepted for the POC.

Use HMAC over the exact webhook body and one payment per booking. Record a terminal outcome and publish it asynchronously. Late payment succeeds at the simulator but generates a manual-review log when inventory cannot confirm. Notifications and OTA sync write application logs and durable admin records. The legacy importer maps named CSV columns into canonical UUID, date and DECIMAL fields and imports past bookings as historical records.
