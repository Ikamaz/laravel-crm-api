# Laravel CRM API

A versioned REST API for a multi-user customer relationship management system, built with **Laravel 13** and **PHP 8.3+**.

> **Project status:** Authentication, customer CRUD, customer notes, follow-up task workflows, authorization policies, queued task reminders, an authenticated notification inbox, CLI-only admin provisioning, feature tests, and GitHub Actions CI are implemented. A Docker Compose development environment and committed Composer lockfile support reproducible local setup.

## Current capabilities

- Laravel 13 application bootstrap and environment configuration
- Versioned API routing under `/api/v1`
- Public liveness and database-readiness endpoints
- MySQL, SQLite test matrix, and Docker Compose development stack
- Sanctum authentication with rate limiting and configurable token expiry
- Server-controlled member role and CLI-only admin provisioning
- Customer CRUD with ownership policies, notes, follow-up tasks and assignment
- Queued reminders and per-user notification inbox
- Database-backed queue with operations runbook
- PHPUnit feature tests and GitHub Actions CI across PHP 8.3–8.5, plus MySQL integration
- Worked API contract and provider-neutral deployment reference

## Tech stack

| Area | Technology |
| --- | --- |
| Backend | PHP 8.3+, Laravel 13 |
| Database | MySQL 8+, SQLite for fast tests |
| API | Versioned REST, JSON, Sanctum |
| Testing | PHPUnit 12, Laravel Pint |
| CI | GitHub Actions |
| Queue | Laravel database queue |
| Local development | Docker Compose |

## Local setup

```bash
git clone https://github.com/Ikamaz/laravel-crm-api.git
cd laravel-crm-api
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan test
vendor/bin/pint --test
php artisan serve
```

Configure a MySQL database in `.env` before running migrations. See the detailed Docker Compose instructions in this README for the containerized setup.

## Project documentation

- [API contract](docs/api-contract.md) — endpoint behavior, access rules, validation and worked request/response examples.
- [Queue and scheduler operations](docs/operations.md) — worker settings, retries, failed-job recovery and scheduler operation.
- [Production deployment guide](docs/deployment.md) — PHP-FPM, MySQL, HTTPS, secrets, backups and deployment verification.
- [Source-based security review](docs/security-review.md) — inspected controls, residual risks and next verification steps. This is not a penetration test or production security certification.

## Engineering principles

- Enforce authorization on the server; never trust client-supplied ownership, creator, or role fields.
- Validate all incoming data and return predictable JSON errors.
- Cover important behavior with feature tests.
- Mark functionality complete only after implementation and verification.

## License

MIT. See [LICENSE](LICENSE).
