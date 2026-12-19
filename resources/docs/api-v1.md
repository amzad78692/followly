The API of the Followly phone app (Android and iOS, `com.followly.app`).

## Signing in

Sign in with `POST /auth/login`, `/auth/register`, `/auth/google` or `/auth/apple`. The answer holds a `token`. Send it on every other request:

```
Authorization: Bearer <token>
```

Tokens carry the `mobile` ability. Watch and companion tokens are refused here (403). A token lasts until the user signs out (`POST /auth/logout`) or ends the session in Settings.

## Headers the app sends

| Header | Example | Why |
|---|---|---|
| `Accept` | `application/json` | Always JSON (the server sets it anyway) |
| `Accept-Language` | `en` | Language of messages: `en` or `ar` |
| `X-App-Version` | `1.0.0` | Logged with errors |
| `X-App-Platform` | `android` or `ios` | Logged with errors |

## Errors

Every error has the same shape:

```json
{ "message": "The name field is required.", "code": "validation_failed", "errors": { "name": ["The name field is required."] } }
```

`errors` only comes with `validation_failed` (422). Codes: `unauthenticated` (401), `forbidden` (403), `not_found` (404), `gone` (410), `validation_failed` (422), `too_many_requests` (429, see `Retry-After`), `server_error` (500), `service_unavailable` (503).

## Lists

Lists are cursor pages:

```json
{ "data": [], "meta": { "next_cursor": "eyJpZCI6...", "has_more": true, "per_page": 20 } }
```

Pass `cursor` (the `next_cursor` you got) and `per_page` (1–50, default 20) to get the next page. A list is finished when `next_cursor` is null. Pages never repeat or skip items while new ones arrive.

## Other rules

- Dates are ISO 8601 in UTC, for example `2026-12-19T09:30:00Z`.
- Creators are addressed by their slug, everything else by id.
- Images are full URLs, already resized for the phone.
- Limits: 180 requests a minute per user; sign-in 10 a minute per email and IP.
- Before signing in, the app reads `GET /app/config`; when `update.required` is true it asks the user to update.
