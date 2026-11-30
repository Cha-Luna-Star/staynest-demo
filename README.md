# StayNest proof of concept

StayNest demonstrates room holds, verified simulated payments, Kafka integration and migration from sample Access and Excel exports for Systems Integration and Architecture 1 at the Polytechnic University of the Philippines.

## Run locally

Install Docker Engine with Compose v2, or Docker Desktop with Linux containers. On Windows, use an enabled and supported WSL 2 backend. Git is needed for version control. Node.js 22+ is needed for local setup and the acceptance runner. Docker builds PHP 8.3, Laravel, Composer dependencies and php-rdkafka inside the application image.

From this directory in PowerShell:

```powershell
node scripts/setup-local.mjs
docker compose up --build -d
docker compose ps
```

Wait for MySQL and Kafka to become healthy and for Keycloak to import the realm. Open <http://localhost:8000/>. Keycloak runs at <http://localhost:8080/>. Use the hostname `localhost` for the UI because it is registered as the OIDC callback. The three synthetic accounts are `guest`, `host` and `admin`, all using the generated `DEMO_PASSWORD` in your local `.env` file.

1. Sign in as Guest, choose check-in and check-out dates, and reserve a room.
2. Create a simulated payment. Choose success or failure.
3. Refresh booking status. A successful callback is processed asynchronously. A failed payment leaves the booking pending until cancellation or hold expiry.
4. Sign in as Admin and refresh the dashboard. Look for the booking status, inventory hold, payment record and simulated notification and channel sync logs.
5. Sign in as Host to demonstrate read-only room availability.

```powershell
docker compose logs --tail 30 booking-worker inventory-worker payment-worker notification-worker channel-worker
docker compose exec -T booking php migrate.php
node tests/acceptance.mjs
docker compose down
```

To save the migration report in PowerShell, pipe the migration command to `Set-Content -Encoding utf8 migration-report.json`. To run CSV validation independently, use `php migrate.php --validate-only` with PHP and BCMath installed. The MySQL schema and seed data are loaded from `.local/schema.sql` on first volume initialization. To repeat a clean-room demo, `docker compose down -v` deletes this project's MySQL and Kafka volumes and all local demo records.

The default hold lasts 900 seconds. TC10 waits for actual expiry. Set `HOLD_SECONDS=60` in `.env` before starting the stack for a faster acceptance run. The runner assumes a mostly clean sample database and chooses fresh dates. Set `TEST_DAY_OFFSET` to select dates explicitly. The test runner reads the generated credentials from `.env`.

## Repository setup

Open this directory in VS Code as its own project. If the source is nested in another project, copy this directory to a standalone location before initializing Git. Create an empty GitHub repository under your account. In the standalone folder:

```sh
git init -b main
git add .
git status --short
git commit -m "Add StayNest architecture proof of concept"
git remote add origin https://github.com/YOUR-ACCOUNT/staynest-poc.git
git push -u origin main
```

The repo tracks the environment example and synthetic demo records. Local configuration and generated reports are ignored.

## Deliverable 6

- [POC summary and limitations](docs/poc-report.md)
- [Architecture decisions](docs/adrs.md)
- [Draw.io architecture](docs/architecture.drawio)
- [OpenAPI](docs/openapi.yaml) and [AsyncAPI](docs/asyncapi.yaml)
- [Acceptance cases and actual evidence](docs/test-results.md)
- [Requirements checklist](docs/checklist.md)
- [Development plan](docs/plan.md)
