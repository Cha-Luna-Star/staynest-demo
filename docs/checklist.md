# Requirements checklist

## Implemented in source

- [x] Local Compose, PHP 8.3 and Laravel, MySQL 8.4 service databases and seed records.
- [x] Kong routes, Keycloak demo users and roles, OIDC with PKCE, and API role checks.
- [x] Booking validation, booking UUIDs, idempotency and four lifecycle statuses.
- [x] Atomic dated holds with a 15-minute default, overlap prevention, expiry and Redis catalog caching.
- [x] Simulated signed payments, terminal updates and webhook replay handling.
- [x] Kafka with php-rdkafka, outbox, inbox, versioned envelopes and correlation IDs.
- [x] Simulated notification and OTA consumers with durable activity logs.
- [x] Legacy CSV fixtures, canonical transformation, validation, import and JSON report.
- [x] Responsive availability, booking, payment, status and Admin interface.
- [x] OpenAPI, AsyncAPI, ADRs, Draw.io diagram, setup and Deliverable 6 summary.
- [x] Acceptance runner for TC1–TC10 and observed host results.

## Verified or pending

- [x] PHP syntax, demo JavaScript syntax, metadata JSON and Draw.io XML.
- [x] Offline CSV validation.
- [x] Compose config, image build, container startup and HTTP smoke checks.
- [ ] Interactive browser verification.
- [x] Run all ten acceptance cases, including MySQL CSV writes.
- [ ] Push the standalone project to GitHub when a target repository is available.

## Initial environment check

- `docker compose version` could not run because Docker was unavailable. After Docker Desktop was installed, startup and the acceptance suite passed.
