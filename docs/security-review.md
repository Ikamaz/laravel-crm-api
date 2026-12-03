# Security review

**Review date:** 2026-12-03  
**Scope:** Static review of the current `master` source for authentication, authorization, task assignment, notification access, and deployment-sensitive configuration.

> This is a source-based engineering review, not a penetration test, compliance assessment, or guarantee that the application is production-secure. Runtime behavior must continue to be verified by the automated test suite and deployment checks.

## Controls confirmed in source

| Area | Observed control | Source |
| --- | --- | --- |
| Registration | The server assigns the member role; request input cannot promote an account. | `app/Http/Controllers/Api/AuthController.php` |
| Login | Login and registration routes are limited to five requests per minute per IP. | `routes/api.php` |
| Passwords | Registration requires a confirmed password of at least 12 characters and at most 72 characters. | `app/Http/Controllers/Api/AuthController.php` |
| API tokens | Newly issued Sanctum tokens receive an explicit expiry; the default lifetime is 30 days. Invalid non-positive lifetimes prevent token issuance. | `app/Http/Controllers/Api/AuthController.php`, `config/sanctum.php` |
| Logout | Logout revokes only the current personal access token. | `app/Http/Controllers/Api/AuthController.php` |
| Customer ownership | Member access is restricted to owned customers; unauthorized access is hidden as not found. | `app/Policies/CustomerPolicy.php` |
| Task access | Task visibility and updates are checked against admin, customer-owner, and assignee relationships. Assignment changes are separately restricted to admins and customer owners. | `app/Policies/TaskPolicy.php`, `app/Http/Requests/Api/UpdateTaskRequest.php` |
| Notifications | Listing, marking one notification read, and marking all read are performed through the authenticated user's notification relationship. | `app/Http/Controllers/Api/NotificationController.php` |
| Admin browser session | Admin login is rate-limited; non-admin users are logged out and their session invalidated; successful login regenerates the session. | `routes/web.php`, `app/Http/Controllers/AgencyAdminController.php` on the NextTech branch only |

## Residual risks and decisions

These are follow-up items, not claims that an exploit has been demonstrated.

1. **Broad token abilities:** API tokens are currently issued with the `*` ability. This is consistent with the current single-role API model, but every token can exercise all protected API capabilities until it is revoked or expires. If integrations need different privilege levels, introduce explicit abilities and enforce them on routes before issuing narrower tokens.
2. **No MFA or refresh-token flow:** The inspected authentication flow uses email/password and expiring personal access tokens. Multi-factor authentication and a refresh-token lifecycle are not implemented in the inspected controller.
3. **Rate-limit storage:** The routes define IP-based throttling. Production deployments with multiple application instances should use a shared cache store and confirm that proxy/IP trust configuration cannot be spoofed.
4. **Secrets and repository history:** This source review did not scan every historical commit, GitHub Actions secret, deployment secret, or external hosting environment. Run a dedicated secret scanner and inspect repository history before distributing deployment credentials or granting broader access.
5. **Production operations:** The deployment guide is provider-neutral documentation, not evidence of a live production deployment. HTTPS, least-privilege database credentials, backups, log access controls, queue supervision, scheduler health, alerting, and restoration drills must be configured and tested in the target environment.
6. **Personal data lifecycle:** Customer and notification data retention, account deletion, export, and privacy-notice requirements need a product/legal review before handling real customer information at scale.

## Next verification work

- Keep regression tests for cross-user customer, task, note, and notification access.
- Add tests proving assignees cannot change assignment and cannot delete tasks solely because they are assigned.
- Add tests for token revocation and expiry through real authenticated requests.
- Review trusted-proxy and shared-cache settings for the actual hosting platform.
- Run a repository-wide secret scan, including history, before any release.
- Perform a deployment rehearsal with backup restoration and queue/scheduler recovery.

## Reproducible checks

Run these commands in a configured local environment:

```bash
composer validate --strict
composer check-platform-reqs
php artisan test
vendor/bin/pint --test
```

For the MySQL and container integration checks, use the repository's GitHub Actions workflow and Docker Compose instructions. Record the exact workflow run and commit when reporting results; do not treat this document as evidence that those checks were run for a later change.
