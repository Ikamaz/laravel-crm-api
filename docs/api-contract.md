# API contract

> Runtime baseline: Laravel 13 and PHP 8.3+. Health checks, Sanctum token authentication, customer management, customer notes, follow-up task workflows, scheduled queued reminders, and authenticated notification management are implemented and covered by feature tests.

## Conventions

- Base path: `/api/v1`
- Transport: HTTPS in deployed environments; JSON request and response bodies.
- Authentication: Laravel Sanctum personal access tokens sent as `Authorization: Bearer <token>`.
- Dates: ISO 8601 timestamps in UTC.
- Resource identifiers: numeric IDs initially; do not expose internal database fields that are not part of a resource.
- Collections: paginated with Laravel's length-aware pagination metadata.
- Filtering and sorting use explicit allow-lists.
- Paginated collections use the resource ID as a secondary sort key in the requested direction, so records with equal primary sort values have a stable order across pages.

Authenticated endpoints require a valid token unless marked public. Authentication endpoints are rate-limited. A user's role must never be accepted from public registration or ordinary profile updates.

## Health checks

| Method | Endpoint | Access | Purpose |
| --- | --- | --- | --- |
| GET | `/health` | Public | Confirm that the API application is responding (liveness) |
| GET | `/health/ready` | Public | Confirm that the configured database connection is available (readiness) |

With the configured `/api/v1` prefix, the endpoints are available at `GET /api/v1/health` and `GET /api/v1/health/ready`. The liveness endpoint returns a `data` object containing `status: ok` and the configured service name; it does not check dependencies.

The readiness endpoint executes a lightweight `select 1` query through Laravel's configured default database connection. It returns HTTP 200 with `data.status: ok` and `data.checks.database: ok` when the query succeeds. If the database is unavailable, it returns HTTP 503 with `data.status: unavailable` and `data.checks.database: failed`. Internal exception details are never included in the response. This endpoint does not verify queue-worker or scheduler health.

## Roles and access rules

The first version has two roles:

| Action | Admin | Member |
| --- | --- | --- |
| List customers | All customers | Own customers |
| View a customer | Any customer | Own customers |
| Create a customer | Yes | Yes; becomes owner |
| Update a customer | Any customer | Own customers |
| Delete a customer | Any customer | Own customers |
| List tasks | All tasks | Tasks for owned customers or assigned to the member |
| Create tasks | Any customer's records | Own customers' records |
| View/update tasks | Any task | Tasks for owned customers or assigned to the member |
| Delete tasks | Any task | Tasks created by the member or attached to their customers |
| Manage notes | Any customer's records | Own customers' records |
| Read notifications | Own notifications only | Own notifications only |

Ownership and task access are enforced on the server through policies and query scoping, not by trusting IDs supplied by the client. Ownership-protected resources outside the caller's visible scope return 404.

## Authentication (implemented)

| Method | Endpoint | Access | Purpose |
| --- | --- | --- | --- |
| POST | `/auth/register` | Public, rate-limited | Create a member account |
| POST | `/auth/login` | Public, rate-limited | Issue an API token |
| POST | `/auth/logout` | Authenticated | Revoke the current token |
| GET | `/auth/me` | Authenticated | Return the current user |

Registration accepts a name, email, password, and password confirmation. Passwords must be 12–72 characters. It always creates a member; clients cannot submit a role. Administrator access is granted separately through the CLI-only provisioning command described below.

Login accepts email and password. Successful registration and login return a Sanctum Bearer token and a user data object. Invalid credentials return a validation error. Public registration and login are limited to five requests per minute per IP. Logout revokes only the current token; `GET /auth/me` returns the authenticated user. Personal access tokens expire 30 days after issuance by default. Set `SANCTUM_TOKEN_EXPIRATION` to a positive number of minutes to adjust the lifetime. Tokens issued before a shorter lifetime is deployed are also subject to that age limit, so plan the change with clients that may need to authenticate again.

## Administrative provisioning (implemented)

The API intentionally has no role-management endpoint. To grant administrator access, an operator must first ensure that the target account exists, then run the command inside a trusted application environment:

```bash
php artisan users:promote-admin admin@example.com
```

The command normalizes the supplied email address, fails if no matching user exists, and asks for confirmation before promoting a member. It is idempotent for an account that is already an administrator. The `--force` option skips the interactive confirmation for controlled non-interactive operations; it does not create users or bypass the existing-account lookup. Public registration continues to assign the `member` role regardless of client-supplied fields.

## Customers (implemented)

Customer fields:

| Field | Type | Rules |
| --- | --- | --- |
| `first_name` | string | Required, 1–100 characters |
| `last_name` | string | Required, 1–100 characters |
| `email` | string or null | Valid email, max 254 characters |
| `phone` | string or null | Max 30 characters |
| `company` | string or null | Max 150 characters |
| `position` | string or null | Max 120 characters |
| `source` | string or null | Max 80 characters |
| `status` | enum | `lead`, `contact`, `customer`, or `inactive` |

| Method | Endpoint | Access | Purpose |
| --- | --- | --- | --- |
| GET | `/customers` | Authenticated | List accessible customers |
| POST | `/customers` | Authenticated | Create a customer |
| GET | `/customers/{customer}` | Owner or admin | View a customer |
| PATCH | `/customers/{customer}` | Owner or admin | Update editable fields |
| DELETE | `/customers/{customer}` | Owner or admin | Soft-delete a customer |

Customer list query parameters:

- `search`: search first name, last name, email, and company.
- `status`: one of the supported status values.
- `per_page`: integer from 1 to 100; default 15.
- `page`: positive page number.
- `sort`: allow-listed values such as `created_at`, `first_name`, and `updated_at`.
- `direction`: `asc` or `desc`.

The API derives the owner from the authenticated user when a member creates a customer. The implemented create/update requests ignore `owner_id`; no owner reassignment endpoint exists. Members see only their own customers, while admins can see all customers. DELETE uses soft deletion.

## Customer notes (implemented)

Notes are append-oriented records attached to a customer. The API supports creating, listing, and deleting notes; editing note text is intentionally excluded to preserve a simple activity history. Customer owners and admins can list and create notes. A note author, the customer owner, or an admin can delete a note. Nested deletion verifies that the note belongs to the customer in the URL.

| Method | Endpoint | Access | Purpose |
| --- | --- | --- | --- |
| GET | `/customers/{customer}/notes` | Customer owner or admin | List notes |
| POST | `/customers/{customer}/notes` | Customer owner or admin | Add a note |
| DELETE | `/customers/{customer}/notes/{note}` | Note author, customer owner, or admin | Delete a note |

A note contains `id`, `customer_id`, `body`, an `author` object with `id` and `name`, `created_at`, and `updated_at`. The author is taken from the authenticated user; client-supplied `user_id` is ignored. The body is required and limited to 5,000 characters. Notes are returned newest first in pages of 15; equal creation timestamps are ordered by descending note ID.

## Follow-up tasks (implemented)

A task belongs to a customer and has a creator. Assignment is optional.

| Method | Endpoint | Access | Purpose |
| --- | --- | --- | --- |
| GET | `/tasks` | Authenticated | List tasks visible to the user |
| POST | `/customers/{customer}/tasks` | Customer owner or admin | Create a follow-up |
| GET | `/tasks/{task}` | Assigned user, customer owner, or admin | View a task |
| PATCH | `/tasks/{task}` | Assigned user, customer owner, or admin | Update task details or completion |
| DELETE | `/tasks/{task}` | Creator, customer owner, or admin | Delete a task |

Task fields:

| Field | Type | Rules |
| --- | --- | --- |
| `title` | string | Required on create, 1–160 characters |
| `description` | string or null | Optional, max 2,000 characters |
| `due_at` | timestamp or null | Optional date/time |
| `assignee_id` | integer or null | Optional existing user; only owner/admin may change assignment |
| `completed_at` | timestamp or null | Set to complete or clear to reopen; not accepted on create |

The server assigns `created_by`; clients cannot choose the task creator. A member can only create tasks for customers they own. The customer owner or an admin may assign a task to an existing user. An assigned user may view and update task details, including completion, but cannot change the assignee or delete the task solely because they are assigned.

Task list visibility is scoped to tasks attached to customers owned by the member or tasks assigned to them. Admins can view all tasks. Supported filters are:

- `status=open`: tasks with no completion timestamp.
- `status=completed`: tasks with a completion timestamp.
- `status=overdue`: incomplete tasks with a due date earlier than the current time.
- `per_page`: integer from 1 to 100; default 15.
- `page`: positive page number.
- `sort`: `created_at`, `updated_at`, or `due_at`.
- `direction`: `asc` or `desc`.

Task resources include task fields, a customer summary, creator and assignee summaries, and ISO 8601 timestamps. The list is paginated; equal values in the selected sort field are ordered by task ID in the requested direction.

### Task reminders (implemented)

The scheduler runs `tasks:send-due-reminders` every minute. The command selects incomplete tasks with a due date from now through the next 24 hours and queues a `TaskDueReminder` notification for the assignee. If the task has no assignee, the creator is notified. Completed, overdue, and undated tasks are skipped. The internal `reminder_dispatched_at` timestamp prevents repeat dispatch for the same task.

Reminders use Laravel's database notification channel and the database queue. The notification payload contains `type`, `task_id`, `customer_id`, `title`, and `due_at`. A queue worker must be running for queued notifications to be processed. Failed jobs are stored in `failed_jobs`. Users can list only their own notifications, mark an individual notification as read, or mark all of their unread notifications as read through the authenticated notification endpoints below.

## Notifications (implemented)

| Method | Endpoint | Access | Purpose |
| --- | --- | --- | --- |
| GET | `/notifications` | Authenticated | List the current user's notifications |
| PATCH | `/notifications/{notification}/read` | Notification owner | Mark one notification as read |
| PATCH | `/notifications/read-all` | Authenticated | Mark all of the current user's unread notifications as read |

Notification collections are paginated newest first. The `per_page` query parameter accepts integers from 1 to 100 and defaults to 15. Each resource returns `id`, semantic `type`, the notification `payload` object, `read_at`, `created_at`, and `updated_at`. A notification ID is resolved through the authenticated user's notification relationship; another user's ID returns 404. Marking a notification that is already read is idempotent. The read-all endpoint returns `data.updated`, the number of unread records changed for the current user.

## Response format

A successful single-resource response uses a `data` object:

```json
{
  "data": {
    "id": 42,
    "first_name": "Ada",
    "last_name": "Lovelace",
    "status": "lead"
  }
}
```

A collection response uses a `data` array and pagination metadata:

```json
{
  "data": [],
  "meta": {
    "current_page": 1,
    "last_page": 1,
    "per_page": 15,
    "total": 0
  },
  "links": {
    "first": "https://example.test/api/v1/tasks?page=1",
    "last": "https://example.test/api/v1/tasks?page=1",
    "prev": null,
    "next": null
  }
}
```

Validation errors return HTTP 422 with a message and field-keyed errors. Standard status codes are used consistently: 200 for successful reads/updates, 201 for creation, 204 for deletion, 401 for missing/invalid authentication, 403 for authenticated but disallowed operations, 404 for missing or inaccessible resources, 422 for validation failures, and 429 for rate limits.

## Worked API examples

The examples below follow the current controllers, form requests, and JSON resources. IDs and timestamps are illustrative; use the IDs returned by your own requests. Pagination responses are abbreviated to the fields most clients commonly consume.

Set the API base URL:

```bash
export API_URL="http://localhost:8000/api/v1"
```

### 1. Register and authenticate

Registration creates a member account and returns a Sanctum token. The plain-text token is shown only in the token-creation response; store it securely.

```bash
curl --request POST "$API_URL/auth/register" \
  --header "Accept: application/json" \
  --header "Content-Type: application/json" \
  --data '{
    "name": "Ada Lovelace",
    "email": "ada@example.com",
    "password": "correct-horse-battery-staple",
    "password_confirmation": "correct-horse-battery-staple"
  }'
```

Response excerpt (HTTP 201):

```json
{
  "data": {
    "id": 7,
    "name": "Ada Lovelace",
    "email": "ada@example.com",
    "role": "member",
    "created_at": "2026-11-26T09:00:00.000000Z"
  },
  "token": "<plain-text-token-returned-once>",
  "token_type": "Bearer"
}
```

Existing users can obtain a new token with the login endpoint:

```bash
curl --request POST "$API_URL/auth/login" \
  --header "Accept: application/json" \
  --header "Content-Type: application/json" \
  --data '{
    "email": "ada@example.com",
    "password": "correct-horse-battery-staple"
  }'
```

A successful login returns HTTP 200 with the same `data`, `token`, and `token_type` envelope as registration.

For subsequent requests, set the token returned by registration or login:

```bash
export TOKEN="<plain-text-token-returned-by-authentication>"
```

Verify the token by retrieving the authenticated profile:

```bash
curl "$API_URL/auth/me" \
  --header "Accept: application/json" \
  --header "Authorization: Bearer $TOKEN"
```


### 2. Create and search customers

Create a customer. The API assigns ownership from the authenticated user; do not send an `owner_id`.

```bash
curl --request POST "$API_URL/customers" \
  --header "Accept: application/json" \
  --header "Authorization: Bearer $TOKEN" \
  --header "Content-Type: application/json" \
  --data '{
    "first_name": "Grace",
    "last_name": "Hopper",
    "email": "grace@example.com",
    "company": "Compiler Labs",
    "position": "Engineering Director",
    "source": "Referral",
    "status": "lead"
  }'
```

Response excerpt (HTTP 201):

```json
{
  "data": {
    "id": 42,
    "first_name": "Grace",
    "last_name": "Hopper",
    "email": "grace@example.com",
    "phone": null,
    "company": "Compiler Labs",
    "position": "Engineering Director",
    "source": "Referral",
    "status": "lead",
    "created_at": "2026-11-26T09:05:00.000000Z",
    "updated_at": "2026-11-26T09:05:00.000000Z"
  }
}
```

Search and filter the records visible to the authenticated user:

```bash
curl --get "$API_URL/customers" \
  --header "Accept: application/json" \
  --header "Authorization: Bearer $TOKEN" \
  --data-urlencode "search=Grace" \
  --data-urlencode "status=lead" \
  --data-urlencode "per_page=15"
```

The response contains a `data` array and Laravel pagination `links` and `meta`. The metadata includes `current_page`, `last_page`, `per_page`, and `total`; the full paginator response also includes navigation and range fields.

### 3. Add a customer note

```bash
curl --request POST "$API_URL/customers/42/notes" \
  --header "Accept: application/json" \
  --header "Authorization: Bearer $TOKEN" \
  --header "Content-Type: application/json" \
  --data '{"body":"Discussed the initial project requirements."}'
```

Response excerpt (HTTP 201):

```json
{
  "data": {
    "id": 93,
    "customer_id": 42,
    "body": "Discussed the initial project requirements.",
    "author": {
      "id": 7,
      "name": "Ada Lovelace"
    },
    "created_at": "2026-11-26T09:10:00.000000Z",
    "updated_at": "2026-11-26T09:10:00.000000Z"
  }
}
```

Notes are append-oriented: the API supports listing and deleting notes, not editing their body.

### 4. Create and complete a follow-up task

The customer owner or an admin can create a task and optionally assign it to an existing user.

```bash
curl --request POST "$API_URL/customers/42/tasks" \
  --header "Accept: application/json" \
  --header "Authorization: Bearer $TOKEN" \
  --header "Content-Type: application/json" \
  --data '{
    "title": "Send project proposal",
    "description": "Include the revised delivery milestones.",
    "due_at": "2026-11-27T10:00:00Z",
    "assignee_id": 8
  }'
```

Response excerpt (HTTP 201):

```json
{
  "data": {
    "id": 81,
    "title": "Send project proposal",
    "description": "Include the revised delivery milestones.",
    "due_at": "2026-11-27T10:00:00.000000Z",
    "completed_at": null,
    "customer": {
      "id": 42,
      "first_name": "Grace",
      "last_name": "Hopper",
      "company": "Compiler Labs"
    },
    "creator": {
      "id": 7,
      "name": "Ada Lovelace"
    },
    "assignee": {
      "id": 8,
      "name": "Assigned Member"
    },
    "created_at": "2026-11-26T09:15:00.000000Z",
    "updated_at": "2026-11-26T09:15:00.000000Z"
  }
}
```

Complete the task by setting `completed_at` to an ISO 8601 timestamp. Set it to `null` to reopen the task.

```bash
curl --request PATCH "$API_URL/tasks/81" \
  --header "Accept: application/json" \
  --header "Authorization: Bearer $TOKEN" \
  --header "Content-Type: application/json" \
  --data '{"completed_at":"2026-11-26T11:30:00Z"}'
```

A successful update returns HTTP 200 with the updated task resource. An assignee may update task details and completion, but only the customer owner or an admin may change the assignee.

### 5. Read and acknowledge notifications

```bash
curl "$API_URL/notifications?per_page=15" \
  --header "Accept: application/json" \
  --header "Authorization: Bearer $TOKEN"
```

A task reminder notification has this resource shape:

```json
{
  "data": [
    {
      "id": "d2e8b1e0-2f37-4e30-8a2f-4b0f0f7a1c10",
      "type": "task_due_reminder",
      "payload": {
        "type": "task_due_reminder",
        "task_id": 81,
        "customer_id": 42,
        "title": "Send project proposal",
        "due_at": "2026-11-27T10:00:00.000000Z"
      },
      "read_at": null,
      "created_at": "2026-11-26T09:20:00.000000Z",
      "updated_at": "2026-11-26T09:20:00.000000Z"
    }
  ],
  "meta": {
    "current_page": 1,
    "last_page": 1,
    "per_page": 15,
    "total": 1
  }
}
```

Mark one of your own notifications as read:

```bash
curl --request PATCH "$API_URL/notifications/d2e8b1e0-2f37-4e30-8a2f-4b0f0f7a1c10/read" \
  --header "Accept: application/json" \
  --header "Authorization: Bearer $TOKEN"
```

The response is HTTP 200 with the notification resource and a non-null `read_at`. Use `PATCH /notifications/read-all` to mark all of the authenticated user's unread notifications as read; the response contains `data.updated`.

### Error handling

A validation failure returns HTTP 422 with a field-keyed `errors` object. For example, omitting the required customer first name returns a response shaped like:

```json
{
  "message": "The first name field is required.",
  "errors": {
    "first_name": [
      "The first name field is required."
    ]
  }
}
```

Unauthenticated protected requests return 401. Authenticated requests that fail a policy check return 404 for ownership-protected resources or 403 where the request validation authorization explicitly denies an operation. Successful DELETE requests return HTTP 204 with no response body.

## Initial relational model

- `users`: identity, password hash, role, timestamps.
- `customers`: owner user, contact fields, status, timestamps, nullable `deleted_at` for soft deletion.
- `customer_notes`: customer, author user, body, timestamps.
- `tasks`: customer, creator, optional assignee, title, description, due/completion timestamps, and internal reminder dispatch timestamp.
- `notifications`: Laravel database notifications addressed to users.
- `jobs` and `failed_jobs`: pending and failed database-queue jobs.

Foreign keys define deletion behavior: deleting a customer removes its notes and tasks; deleting an assignee clears the assignment; deleting a task creator is restricted while their tasks remain. Indexes support customer ownership/status, notes by customer and creation time, and task lookup by customer, assignee, completion, and due date.

## Implementation sequence

1. [x] Scaffold Laravel and configure the test database and CI.
2. [x] Add users, roles, Sanctum authentication, and authentication tests.
3. [x] Add customers, validation, ownership policies, filtering, pagination, soft deletion, and CRUD feature tests.
4. [x] Add customer notes with owner/admin access, author attribution, and nested-route authorization tests.
5. [x] Add follow-up task workflows with assignment and authorization tests.
6. [x] Add scheduled task reminders, queued database notifications, and database queue migrations.
7. [x] Add authenticated notification listing and read-state endpoints with authorization and tests.
8. [x] Publish representative request/response examples from the implemented controllers and JSON resources.

## Remaining operational work

- Configure production queue monitoring/alerting and a shared cache strategy before running multiple scheduler instances; current operational procedures are documented in [docs/operations.md](operations.md).
- Write a production deployment guide covering secrets, HTTPS, database backups, scheduler/worker supervision, and health checks.
- Review privacy, data-retention, and production anti-abuse requirements before using the API with real customer data.
