# Acceptance cases and observed test results

Host verification on 2026-11-27 (Asia/Manila) used PHP 8.5.12 and Node.js 24.14.1. The Compose application targets PHP 8.3. Docker Desktop was installed for the follow-up run. On 2026-11-28 (Asia/Manila), the Docker Compose stack started successfully and the acceptance runner exited with code 0. TC10 used a temporary 90-second hold. HTTP checks covered the demo page and the Keycloak PKCE sign-in form. Browser interaction was outside this verification.

| Case | Acceptance check | Observed status |
| --- | --- | --- |
| TC1 | Create booking and get HTTP 201 | Passed on Docker |
| TC2 | Concurrent overlapping reservations return one 201 and one 409 | Passed on Docker |
| TC3 | Kafka reaches notification and channel consumers | Passed on Docker |
| TC4 | Missing bearer token returns HTTP 401 | Passed on Docker |
| TC5 | Host denied Admin endpoint with HTTP 403 | Passed on Docker |
| TC6 | Transform and import records and reject invalid and duplicate rows | Passed CSV validation and MySQL import on Docker. |
| TC7 | Signed success eventually confirms booking | Passed on Docker |
| TC8 | Invalid signature and signed failure do not confirm booking | Passed on Docker |
| TC9 | Replayed callback leaves one payment and one confirmation | Passed on Docker |
| TC10 | Expired booking releases room and a new request reserves it | Passed on Docker |

| Executed check | Result |
| --- | --- |
| `php -l` on all eight PHP files | Passed |
| `node tests/static-check.mjs` | Passed JSON parsing, role/PKCE checks and browser script syntax and element references |
| `node --check tests/acceptance.mjs` | Passed script syntax |
| `php migrate.php --validate-only` | Passed with 2 valid, 2 duplicate and 2 invalid rows. See the [generated report](migration-validation.json). |
| YAML parse with PyYAML | Passed Compose, Kong, OpenAPI and AsyncAPI syntax checks |
| Local HTTP smoke checks | Demo and Keycloak PKCE form returned HTTP 200. Internal inspection path through Kong returned HTTP 404. |
| Draw.io XML parse | Passed XML well-formedness check |

Run `node tests/acceptance.mjs` from the project root with the Compose stack running. It reports a result for each case and exits nonzero on any assertion failure.
