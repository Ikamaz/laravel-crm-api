# Security review

**Review date:** 2026-12-04  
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

## Existing regression coverage

The current test suite already contains authenticated-request regression tests for several of the risks listed in earlier review notes:

- `tests/Feature/Api/TaskManagementTest.php` verifies that an assignee cannot change the assignee or delete a task solely because they are assigned; it also covers customer-owner reassignment and unrelated-user access.
- `tests/Feature/Api/NotificationManagementTest.php` verifies per-user notification listing, rejection of attempts to mark another user's notification as read, and isolation of the mark-all operation.
- `tests/Feature/Api/AuthenticationTest.php` verifies that logout revokes only the current token, newly issued tokens expire, legacy tokens are rejected by global Sanctum expiration, and invalid expiration configuration prevents token issuance.

These tests are regression coverage, not a substitute for an independent security assessment. Run them in the configured environment and rely on the exact CI run for the commit being reviewed.

## Residual risks and decisions

These are follow-up items, not claims that an exploit has been demonstrated.

1. **Broad token abilities:** API tokens are currently issued with the `*` ability. This is consistent with the current single-role API model, but every token can exercise all protected API capabilities until it is revoked or expires. If integrations need different privilege levels, introduce explicit abilities and enforce them on routes before issuing narrower tokens.
2. **No MFA or refresh-token flow:** The inspected authentication flow uses email/password and expiring personal access tokens. Multi-factor authentication and a refresh-token lifecycle are not implemented in the inspected controller.
3. **Rate-limit storage:** The routes define IP-based throttling. Production deployments with multiple application instances should use a shared cache store and confirm that proxy/IP trust configuration cannot be spoofed.
4. **Secrets and repository history:** The GitHub Actions workflow now runs Gitleaks against the full Git history on pushes to `master` and pull requests (`fetch-depth: 0`); the workflow for the current `master` commit `e8d0229` completed successfully on 2026-12-13. This means that configured scan reported no findings for that run. It does not inspect GitHub Actions secret values, deployment secret stores, external hosting environments, or every possible credential type, and it is not a guarantee that no secret has ever been exposed. If a real credential is discovered, revoke or rotate it; removing it from Git history alone does not make it safe.
5. **Production operations:** The deployment guide is provider-neutral documentation, not evidence of a live production deployment. HTTPS, least-privilege database credentials, backups, log access controls, queue supervision, scheduler health, alerting, and restoration drills must be configured and tested in the target environment.
6. **Personal data lifecycle:** Customer and notification data retention, account deletion, export, and privacy-notice requirements need a product/legal review before handling real customer information at scale.

## Next verification work

- Run the existing cross-user customer, task, note, and notification authorization tests as part of the full CI matrix.
- Review trusted-proxy and shared-cache settings for the actual hosting platform.
- Keep the full-history Gitleaks workflow enabled on pushes and pull requests; investigate findings and rotate any exposed credentials rather than relying on history rewriting alone.
- Review GitHub Actions and hosting secret stores separately; the repository scanner cannot inspect their stored values.
- Perform a deployment rehearsal with backup restoration and queue/scheduler recovery.
- Decide whether future integrations require restricted Sanctum token abilities; do not introduce token scopes without corresponding route enforcement and tests.

## Reproducible checks

Run these commands in a configured local environment:

```bash
composer validate --strict
composer check-platform-reqs
php artisan test
vendor/bin/pint --test
```

For the MySQL and container integration checks, use the repository's GitHub Actions workflow and Docker Compose instructions. Record the exact workflow run and commit when reporting results; do not treat this document as evidence that those checks were run for a later change.
