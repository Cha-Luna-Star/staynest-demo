# Deliverable 6 — StayNest POC

## 15.1 Objective and scope

Demonstrate the replacement architecture with a synthetic room catalog, dated reservations, signed simulated payments, asynchronous booking confirmation and legacy CSV migration.

## 15.2 Architecture

[Kong](https://developer.konghq.com/gateway/db-less-mode/) routes external application traffic. [Keycloak](https://www.keycloak.org/server/hostname) handles identity on its local issuer. PHP 8.3 services use [Laravel](https://laravel.com/framework/docs/12.x/installation), and Kafka workers use php-rdkafka with the [Apache Kafka image](https://kafka.apache.org/39/getting-started/docker/). The architecture diagram shows service boundaries and data flow.

## 15.3 Demonstration

A Guest selects a room and date range. Booking requests an inventory hold through REST, then records the booking. Payment starts with the booking's server-calculated total. A signed simulated webhook updates Payment and queues an event. Booking consumes verified success, asks Inventory to confirm the hold, and emits a confirmation through its outbox. Notification and Channel Sync log simulated downstream actions. Expiry excludes stale holds from availability immediately, and the inventory worker propagates the expired status to Booking.

## 15.4 Verification

See [test results](test-results.md) for the current execution evidence. Local static checks and CSV validation passed. All ten Docker-backed acceptance cases passed.

## 15.5 Limitations

- One physical room per catalog listing and one payment attempt per booking. A failed attempt requires a new booking to retry payment.
- Local HTTP, synthetic credentials, one Kafka broker, one relay per service, one MySQL instance and development-mode Keycloak. Compose pins major or minor releases where exact image tags are absent. Composer dependencies are recorded in the included lockfile.
- Payment, notifications and OTA sync are simulated. Late payment requires manual reconciliation. Refunds, email delivery and real OTA credentials are outside scope.
- Cross-service actions are eventual. A failed booking write can leave a hold until expiry. The same booking request UUID can recover the existing hold. Event recovery uses worker restarts and no dead-letter queue.
- Both legacy files are synthetic exports. Imports accept historical stays and write per-row results. Imported guests are synthetic identifiers, separate from Keycloak accounts.
- Dashboard views are bounded at 100 records per service and 50 recent logs. Interactive browser rendering still needs verification.
