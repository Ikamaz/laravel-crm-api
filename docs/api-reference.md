# API Reference

This document describes the HTTP API implemented by the Laravel CRM application. It is based on the current route definitions, controllers, Form Requests, and JSON resources.

## Base URL and conventions

The examples use `http://localhost:8000`. Replace it with your deployed application URL.

All API routes are prefixed with `/api`. Send and receive JSON using:

```http
Accept: application/json
Content-Type: application/json
```

Protected endpoints require a Laravel Sanctum personal access token:

```http
Authorization: Bearer YOUR_TOKEN
```

Registration and login are throttled to five attempts per minute. Tokens are issued with the configured Sanctum expiration; configure `SANCTUM_TOKEN_EXPIRATION` as a positive number of minutes.

## Health checks

| Method | Endpoint | Authentication | Purpose |
|---|---|---|---|
| GET | `/api/health` | Public | Liveness |
| GET | `/api/health/ready` | Public | Database readiness |

A successful liveness response:

```json
{
  "data": {
    "status": "ok",
    "service": "Laravel"
  }
}
```

Readiness also checks the database. A failed database check returns HTTP `503` and `data.checks.database = "failed"`.

## Authentication

| Method | Endpoint | Authentication |
|---|---|---|
| POST | `/api/auth/register` | Public, throttled |
| POST | `/api/auth/login` | Public, throttled |
| GET | `/api/auth/me` | Bearer token |
| POST | `/api/auth/logout` | Bearer token |

### Register

```http
POST /api/auth/register
```

```json
{
  "name": "Alex Morgan",
  "email": "alex@example.com",
  "password": "correct-horse-battery",
  "password_confirmation": "correct-horse-battery"
}
```

Validation: name is required (2–120 characters); email must be valid, at most 254 characters, and unique; password must be 12–72 characters and confirmed.

Success returns HTTP `201` with `data` (user id, name, email, role, created_at), `token`, and `token_type: "Bearer"`.

### Login

```http
POST /api/auth/login
```

```json
{
  "email": "alex@example.com",
  "password": "correct-horse-battery"
}
```

Success returns the same token response shape as registration. Invalid credentials produce a validation error.

### Current user and logout

```http
GET /api/auth/me
Authorization: Bearer YOUR_TOKEN
```

Returns the authenticated user under `data`.

```http
POST /api/auth/logout
Authorization: Bearer YOUR_TOKEN
```

Revokes the current personal access token.

## Customers

All customer endpoints require authentication.

| Method | Endpoint | Description |
|---|---|---|
| GET | `/api/customers` | List and filter customers |
| POST | `/api/customers` | Create a customer |
| GET | `/api/customers/{customer}` | Show a customer |
| PUT/PATCH | `/api/customers/{customer}` | Update a customer |
| DELETE | `/api/customers/{customer}` | Delete a customer |

Non-admin users see only customers they own. Authorization policies protect individual customer operations.

### List and filter

Supported query parameters:

| Parameter | Rules |
|---|---|
| `search` | Optional string, max 100; searches first name, last name, email, and company |
| `status` | Optional value from the application's customer status list |
| `per_page` | Integer, 1–100; default 15 |
| `page` | Integer, minimum 1 |
| `sort` | `created_at`, `updated_at`, `first_name`, or `last_name` |
| `direction` | `asc` or `desc` |

Example:

```http
GET /api/customers?search=alex&per_page=10&sort=created_at&direction=desc
Authorization: Bearer YOUR_TOKEN
```

### Create a customer

```http
POST /api/customers
Authorization: Bearer YOUR_TOKEN
```

```json
{
  "first_name": "Alex",
  "last_name": "Morgan",
  "email": "alex@example.com",
  "phone": "+1-555-0100",
  "company": "Example Inc.",
  "position": "Operations Manager",
  "source": "Website"
}
```

Required fields: `first_name` and `last_name` (1–100 characters). Optional fields: email, phone (max 30), company (max 150), position (max 120), source (max 80), and status (must be an application-defined customer status).

### Update a customer

Send one or more editable fields using `PATCH /api/customers/{customer}`. The accepted fields and validation rules are the same as customer creation. Empty updates are rejected.

### Customer response

Customer resources expose: `id`, `first_name`, `last_name`, `email`, `phone`, `company`, `position`, `source`, `status`, `created_at`, and `updated_at`.

## Customer notes

| Method | Endpoint | Description |
|---|---|---|
| GET | `/api/customers/{customer}/notes` | List notes |
| POST | `/api/customers/{customer}/notes` | Add a note |
| DELETE | `/api/customers/{customer}/notes/{note}` | Delete a note |

All endpoints require authentication and note policies.

Create a note:

```http
POST /api/customers/1/notes
Authorization: Bearer YOUR_TOKEN
```

```json
{
  "body": "Discussed the proposal and agreed to follow up next week."
}
```

The body is required and limited to 5,000 characters. The response includes the note id, customer_id, body, author (id and name), and timestamps. Notes are listed newest first, 15 per page.

## Tasks

| Method | Endpoint | Description |
|---|---|---|
| GET | `/api/tasks` | List tasks |
| POST | `/api/customers/{customer}/tasks` | Create a task for a customer |
| GET | `/api/tasks/{task}` | Show a task |
| PATCH | `/api/tasks/{task}` | Update a task |
| DELETE | `/api/tasks/{task}` | Delete a task |

All task endpoints require authentication. Visibility is scoped to tasks associated with customers owned by the user or tasks assigned to the user; administrators can access all tasks. Policies authorize individual operations.

### List tasks

Supported query parameters:

- `status`: `open`, `completed`, or `overdue`
- `per_page`: integer from 1 to 100 (default 15)
- `page`: integer, minimum 1
- `sort`: `created_at`, `updated_at`, or `due_at`
- `direction`: `asc` or `desc`

### Create a task

```http
POST /api/customers/1/tasks
Authorization: Bearer YOUR_TOKEN
```

```json
{
  "title": "Follow up on proposal",
  "description": "Send the revised proposal and confirm receipt.",
  "due_at": "2026-12-30T10:00:00Z",
  "assignee_id": 2
}
```

The title is required (1–160 characters). Description is optional (max 2,000 characters); due_at is an optional date; assignee_id is optional and must reference an existing user.

### Update a task

Use `PATCH /api/tasks/{task}`. Accepted fields are title, description, due_at, assignee_id, and completed_at. Each field is optional; supplied values are validated. Non-admin users may change the assignee only when they own the associated customer.

Task resources expose id, title, description, due_at, completed_at, timestamps, and loaded customer, creator, and assignee summaries.

## Notifications

| Method | Endpoint | Description |
|---|---|---|
| GET | `/api/notifications` | List the authenticated user's notifications |
| PATCH | `/api/notifications/{notification}/read` | Mark one notification as read |
| PATCH | `/api/notifications/read-all` | Mark all unread notifications as read |

All notification endpoints require authentication. A notification can only be marked read by its owner. The list accepts `per_page` from 1 to 100 (default 15), newest first. The read-all response contains `data.updated`, the number of rows updated.

## Validation and authorization errors

Requests that fail Laravel validation return HTTP `422` with field-level error details. Requests without a valid bearer token are unauthenticated; policy denials are forbidden. Missing resources return not found. The registration and login throttle may return HTTP `429` when its limit is exceeded.

## cURL workflow

After registering or logging in, copy the returned token:

```bash
export API_URL="http://localhost:8000/api"
export TOKEN="YOUR_TOKEN"

curl -sS "$API_URL/auth/me" \
  -H "Accept: application/json" \
  -H "Authorization: Bearer $TOKEN"

curl -sS "$API_URL/customers" \
  -H "Accept: application/json" \
  -H "Authorization: Bearer $TOKEN"
```

## Keeping this reference accurate

The route table and payloads in this document were checked against `routes/api.php`, the API controllers, Form Requests, and JSON resources. If an endpoint or validation rule changes, update this reference alongside the implementation and its feature tests.
