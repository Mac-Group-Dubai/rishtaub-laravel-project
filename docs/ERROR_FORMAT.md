# API error format

Every error of `/api/*` is JSON (also when the caller forgets the `Accept: application/json` header)
and has the same fields:

```json
{
  "message": "Email or password is incorrect.",
  "code": "invalid_credentials",
  "request_id": "9f0c2b1e-7a43-4b0e-8d6a-1f2e3c4d5e6f"
}
```

| Field | Meaning |
|---|---|
| `message` | Short text a person can read |
| `code` | Stable word for programs (the website can switch on it) |
| `request_id` | Same value as the `X-Request-Id` response header and as `request_id` in `storage/logs`. Quote it to find one failing call. |
| `errors` | Only for 422 validation errors: `{ "field": ["problem", ...] }` |

## Status codes

| Status | `code` | When |
|---|---|---|
| 200, 201, 204 | - | Success (204 has no body) |
| 401 | `unauthenticated` | No token, or the token is wrong or was removed |
| 403 | `forbidden` | Logged in but not allowed (for example a member opening an admin route) |
| 403 | `account_blocked`, `chat_not_allowed`, `not_eligible` | Specific reasons, see the endpoint |
| 404 | `not_found` | Unknown route, or the record is not there / not yours |
| 405 | `method_not_allowed` | Wrong HTTP method (the `Allow` header lists the right ones) |
| 409 | `already_sent`, `already_blocked`, `conflict` | The thing already exists |
| 422 | `validation_failed` | Bad input, with `errors` |
| 422 | `profile_incomplete`, `unprocessable` | A rule was not met (not a field problem) |
| 429 | `too_many_requests` | Rate limit; the `Retry-After` header says how many seconds to wait |
| 500 | `server_error` | Something broke on our side. The text is always the same short message. |

## What is never shown or logged

- A 500 never shows a stack trace, a file path, SQL or any value. (With `APP_DEBUG=true` on a developer
  machine the answer also has a `debug` block with the exception name and a cleaned message. Never use
  `APP_DEBUG=true` on a server.)
- Database errors are logged as: SQLSTATE, driver code, cleaned message, file and line. The SQL and its values
  (emails, password hashes) are cut away, and the value in "Duplicate entry '...'" is hidden.
- A failed login is logged as `auth.login_failed` with the reason, the IP and a 12 character fingerprint of the
  email. Never the email, the password or the token.
- Every log line of a request carries `request_id`, `method`, `path` (no query string) and `ip`.
- PHP is told not to keep function arguments in stack traces (`zend.exception_ignore_args`), so a password
  passed to a function cannot end up in a trace.
