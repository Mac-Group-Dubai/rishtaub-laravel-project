# API reference

Base URL: `http://127.0.0.1:8000/api/v1` (every path below starts with it).
Send `Accept: application/json`. Private routes also need `Authorization: Bearer <token>`.
Lists are paginated: `?page=1&per_page=20` (max 100) and answer `data`, `links`, `meta`.
Errors always look like `{ message, code, request_id }` (see ERROR_FORMAT.md). A 204 answer has no body.

## Auth

| Method | Path | Who | Notes |
|---|---|---|---|
| POST | `/auth/register` | public | Create an account. Body: `onbehalf`, `first_name`, `last_name`, `gender` (male|female), `country_code`, `phone`, `dob`, `email`, `password`, `password_confirmation`. Sends a verification email (or returns a token when `REQUIRE_EMAIL_VERIFICATION=false`). |
| POST | `/auth/login` | public | Body: `email`, `password`. Returns `token` and `user`. |
| POST | `/auth/email/resend` | public | Body: `email`. Always answers 200. |
| GET | `/auth/email/verify/{id}/{hash}` | signed link | Opened from the email. Verifies and redirects to `FRONTEND_URL/dashboard`. |
| GET | `/auth/me` | member | The logged in account with its profile. |
| POST | `/auth/logout` | member | Deletes the current token. 204. |

## Public content

| Method | Path | Who | Notes |
|---|---|---|---|
| GET | `/plans` | public | Active plans with features. `?page&per_page&q`. |
| GET | `/plans/{id}` | public | One active plan. |
| GET | `/blogs` | public | Published blogs, newest first (no `content`). `?category&q&page&per_page`. |
| GET | `/blogs/{slug-or-id}` | public | One published blog with `content`. |
| GET | `/success-stories` | public | Published and visible stories. `?q`. |
| GET | `/success-stories/{id}` | public | One story. |
| GET | `/faqs` | public | Active FAQs. `?category&q`. |
| GET | `/faqs/{id}` | public | One active FAQ. |
| POST | `/contact-submissions` | public | Contact form. Body: `email`, `message` (required), `first_name`, `last_name`, `phone`, `subject`. 201. |

## Profiles

| Method | Path | Who | Notes |
|---|---|---|---|
| GET | `/profiles` | member | Search active members. `?gender&marital_status&religion&country&city&caste&profession&mother_tongue&age_from&age_to&q&page&per_page` (default 20). No `email` or `phone`. |
| GET | `/profiles/me` | member | My full profile. |
| PUT/PATCH | `/profiles/me` | member | Edit: `first_name`, `last_name`, `dob`, `gender`, `height`, `city`, `country`, `profession`, `education`, `salary`, `mother_tongue`, `onbehalf`, `religion`, `caste`, `marital_status`, `children`, `phone`, `about`. Other fields are ignored. |
| PATCH | `/profiles/me/plan` | member | Body: `plan` (free|premium). |
| GET | `/profiles/{id}` | member | Another active member (no `email`, `phone`). Own id returns the full profile. |
| GET | `/user-quota` | member | My quota (read only). |

## Shortlist, ignored, profile views

| Method | Path | Who | Notes |
|---|---|---|---|
| GET | `/shortlists` | member | Profiles I shortlisted. |
| POST | `/shortlists` | member | Body: `target_id`. 201, or 409 if already there. |
| DELETE | `/shortlists/{profile_id}` | member | 204, or 404. |
| GET | `/ignored-profiles` | member | Profiles I ignored. |
| POST | `/ignored-profiles` | member | Body: `target_id`. |
| DELETE | `/ignored-profiles/{profile_id}` | member | 204, or 404. |
| POST | `/profile-views` | member | Body: `viewed_id`. Own profile is not logged (204). |
| GET | `/profile-views` | member | Who viewed me, newest first (default 50). |

## Interests

| Method | Path | Who | Notes |
|---|---|---|---|
| POST | `/interests` | member | Body: `receiver_id`. My profile must have `first_name`, `last_name`, `dob`, `gender`, `city`, `country`, `religion`, `education`, `profession`, `about`, otherwise 422 `profile_incomplete`. 409 `already_sent`. |
| GET | `/interests/sent` | member | Interests I sent, with `receiver`. `?status&page&per_page`. |
| GET | `/interests/received` | member | Interests sent to me, with `sender`. `?status=pending&per_page=5` feeds the notification bell. |
| GET | `/interests/with/{profile_id}` | member | The interest between me and one member, or `data: null`. |
| PUT/PATCH | `/interests/{id}` | member | Receiver answers while pending. Body: `status` (accepted|rejected). |
| DELETE | `/interests/{id}` | member | Sender withdraws while pending. 204. |

## Chat

| Method | Path | Who | Notes |
|---|---|---|---|
| GET | `/chatable-members` | member | Members I can chat with (accepted interest, active, not blocked). |
| GET | `/conversations` | member | My chats: `peer`, `last_message`, `last_message_at`, `unread_count`, `is_blocked`, `blocked_by_me`. |
| POST | `/conversations` | member | Body: `user_id`. 201 new, 200 existing, 403 `not_eligible`. |
| GET | `/conversations/{id}/messages` | member | Oldest first. `?limit=30&before=<message id or time>&after=<message id>`. `meta.has_more`. |
| POST | `/conversations/{id}/messages` | member | Body: `body` (max 5000). 201. 403 `chat_not_allowed` after a block. |
| POST | `/conversations/{id}/read` | member | Body: `last_message_id`. 204. |
| GET | `/messages/unread` | member | Latest 20 unread messages and `meta.total_unread`. |
| GET | `/blocks` | member | Members I blocked. |
| POST | `/blocks` | member | Body: `blocked_id`, optional `conversation_id`, `reason`. 409 `already_blocked`. |
| DELETE | `/blocks/{blocked_member_id}` | member | Unblock. 204. |
| GET | `/chat-reports` | member | Reports I made. |
| POST | `/chat-reports` | member | Body: `reported_user_id`, `conversation_id`, `reason`, optional `message_id`. |

## Support and announcements

| Method | Path | Who | Notes |
|---|---|---|---|
| GET | `/support-tickets` | member | My tickets. `?status`. |
| POST | `/support-tickets` | member | Body: `subject`, `message`. Starts `open`, priority `medium`. |
| GET | `/support-tickets/{id}` | member | One of my tickets. |
| PUT/PATCH | `/support-tickets/{id}` | member | Edit `subject`/`message` while the ticket is `open`. |
| GET | `/notifications` | member | Announcements for everyone, my plan or my gender. |

## Admin: content (all under /admin)

| Method | Path | Who | Notes |
|---|---|---|---|
| GET, POST | `/admin/plans` | admin | List all / create. Body: `id`, `name`, `price`, `duration`, `tagline`, `highlight`, `sort_order`, `active`, `features[{label, included}]`. |
| GET, PUT/PATCH, DELETE | `/admin/plans/{id}` | admin | Show, edit (features are replaced when sent), delete. |
| GET, POST | `/admin/blogs` | admin | List all (`?published`) / create: `slug`, `title`, `author_id`, `excerpt`, `content`, `cover`, `category`, `read_time`, `published`, `published_at`. |
| GET, PUT/PATCH, DELETE | `/admin/blogs/{id}` | admin | Show (id or slug), edit, delete. |
| GET, POST | `/admin/blog-authors` | admin | List / create: `name`, `title`, `avatar`. |
| GET, PUT/PATCH, DELETE | `/admin/blog-authors/{id}` | admin | Delete answers 409 while the author has blogs. |
| GET, POST | `/admin/success-stories` | admin | List all / create: `couple`, `location`, `date`, `story_date`, `quote`, `image`, `published`, `visible`, `sort_order`. |
| GET, PUT/PATCH, DELETE | `/admin/success-stories/{id}` | admin |  |
| GET, POST | `/admin/faqs` | admin | List all (`?active`) / create: `question`, `answer`, `category`, `sort_order`, `active`. |
| GET, PUT/PATCH, DELETE | `/admin/faqs/{id}` | admin |  |
| GET | `/admin/contact-submissions` | admin | Inbox. `?status=unread|read|replied&q`. |
| GET, PATCH, DELETE | `/admin/contact-submissions/{id}` | admin | PATCH body: `status`. |
| GET, POST | `/admin/notifications` | admin | Announcements: `title`, `body`, `target` (all|free|premium|male|female). |
| GET, PUT/PATCH, DELETE | `/admin/notifications/{id}` | admin |  |

## Admin: members, interests, chat, support

| Method | Path | Who | Notes |
|---|---|---|---|
| GET | `/admin/profiles` | admin | All members incl. blocked. Same filters as search plus `is_active`, `plan`. |
| GET, PUT/PATCH | `/admin/profiles/{id}` | admin | Edit anything, `is_active=false` blocks the member and signs them out, `plan`. |
| GET | `/admin/user-quota` | admin | `?user_id`. |
| GET, PUT/PATCH | `/admin/user-quota/{user_id}` | admin | Change `interests_remaining`, `contact_views_remaining`, `gallery_uploads_remaining`, `profile_views_this_week`, `quota_reset_at`. |
| GET | `/admin/interests` | admin | `?status&sender_id&receiver_id`. |
| GET, PUT/PATCH, DELETE | `/admin/interests/{id}` | admin | PATCH body: `status` (pending|accepted|rejected|withdrawn). |
| GET | `/admin/profile-views, /admin/shortlists, /admin/ignored-profiles` | admin | Read only lists with id filters. |
| GET | `/admin/conversations` | admin | `?user_id`, with both participants. |
| GET | `/admin/conversations/{id}/messages` | admin | Newest first, deleted messages included. |
| DELETE | `/admin/messages/{id}` | admin | Soft delete. |
| GET, DELETE | `/admin/chat-reports, /admin/chat-reports/{id}` | admin | `?reporter_id&reported_user_id&conversation_id`. |
| GET, DELETE | `/admin/user-blocks, /admin/user-blocks/{id}` | admin | `?blocker_id&blocked_id`. |
| GET | `/admin/support-tickets` | admin | `?status&priority&user_id&q`. |
| GET, PUT/PATCH, DELETE | `/admin/support-tickets/{id}` | admin | PATCH: `status` (open|in_progress|resolved|closed), `priority` (low|medium|high). |

## Admin: accounts, audit, dashboard

| Method | Path | Who | Notes |
|---|---|---|---|
| GET, POST | `/admin/users` | admin | Login accounts (`?role&verified&q`). POST creates another admin: `email`, `password`. |
| GET, PUT/PATCH | `/admin/users/{id}` | admin | PATCH: `role` (user|admin), `email_verified`. A role change signs the person out. You can not change your own role. |
| GET | `/admin/audit-logs` | admin | `?admin_id&action&table_name&record_id&from&to`. |
| GET | `/admin/audit-logs/{id}` | admin | With `old_data` and `new_data`. |
| GET | `/admin/stats/overview` | admin | Numbers for the dashboard. |
| GET | `/admin/stats/signups?days=30` | admin | New members per day. |
| GET | `/admin/ping` | admin | Quick admin check. |

## Examples

### Register (`REQUIRE_EMAIL_VERIFICATION=true`, like the live site)

```http
POST /api/v1/auth/register
Content-Type: application/json

{
  "onbehalf": "self", "first_name": "Ali", "last_name": "Khan", "gender": "male",
  "country_code": "+92", "phone": "3001234567", "dob": "1995-05-20",
  "email": "ali@example.com", "password": "password123", "password_confirmation": "password123"
}
```

```json
HTTP 201
{ "message": "We sent you a verification link.", "data": { "email": "ali@example.com" } }
```

With `REQUIRE_EMAIL_VERIFICATION=false` the answer is `201 { "data": { "token": "5|...", "user": { ... } } }`.

### Login

```json
POST /api/v1/auth/login   { "email": "ali@example.com", "password": "password123" }

HTTP 200
{
  "data": {
    "token": "4|5smf5JfjDfATYqV1232ytf4vGV504bmn2kXUnf0F3dd68e9c",
    "user": { "id": "01a220ca-...", "email": "ali@example.com", "role": "user",
              "profile": { "first_name": "Ali", "phone": "+923001234567", "plan": "free", "is_active": true },
              "created_at": "2026-11-28T06:14:21.000000Z" }
  }
}
```

Wrong password: `401 { "message": "Email or password is incorrect.", "code": "invalid_credentials", "request_id": "..." }`

### Search members

```
GET /api/v1/profiles?gender=female&age_from=22&age_to=35&city=Lahore&per_page=5
```

```json
{
  "data": [
    { "id": "85c6cd20-...", "first_name": "Maham", "last_name": "Nayyab", "gender": "female", "dob": "1993-11-05",
      "city": "Lahore", "country": "Pakistan", "religion": null, "profession": null, "photo": null, "plan": "free" }
  ],
  "links": { "first": "...", "last": "...", "prev": null, "next": null },
  "meta": { "current_page": 1, "per_page": 5, "total": 1 }
}
```

### Send an interest

```json
POST /api/v1/interests   { "receiver_id": "85c6cd20-..." }

HTTP 201
{ "data": { "id": "...", "sender_id": "...", "receiver_id": "85c6cd20-...", "status": "pending", "acted_at": null,
            "from_me": true, "receiver": { "first_name": "Maham", "...": "..." } },
  "message": "Interest sent!" }
```

Incomplete profile:

```json
HTTP 422
{ "message": "Complete your profile first. Missing: city, country, religion...",
  "code": "profile_incomplete", "missing": ["city", "country", "religion", "education", "profession", "about"],
  "request_id": "..." }
```

### Chat

```json
POST /api/v1/conversations   { "user_id": "85c6cd20-..." }          -> 201 { "data": { "conversation_id": "01a2..." } }

POST /api/v1/conversations/01a2.../messages   { "body": "Salam, kaise ho?" }
HTTP 201
{ "data": { "id": "...", "conversation_id": "01a2...", "sender_id": "...", "body": "Salam, kaise ho?",
            "created_at": "2026-11-28T06:20:00.000000Z", "from_me": true, "sender": { "first_name": "Ali" } } }

GET /api/v1/conversations/01a2.../messages?limit=30        -> { "data": [ ...oldest first... ], "meta": { "limit": 30, "has_more": false } }
GET /api/v1/conversations/01a2.../messages?after=<last id> -> only newer messages (polling every few seconds)
```

### Validation error

```json
HTTP 422
{ "message": "First name required (and 7 more errors)", "code": "validation_failed",
  "errors": { "first_name": ["First name required"], "email": ["The email field is required."] },
  "request_id": "9f0c2b1e-7a43-4b0e-8d6a-1f2e3c4d5e6f" }
```

