# Followly phone app API (v1)

The API the Android and iOS apps use, under `/api/v1`. See `mobile-app-plan.md` for what each phase added.

| File | What it is |
|---|---|
| `v1.json` | The OpenAPI 3 document: every endpoint, its parameters and response shapes |
| `postman/*.postman_environment.json` | Postman environments for local, staging and production |

The same document is served to admins at `/docs/api/v1` (signed in to `/admin`).

## Using it in Postman

1. Import `v1.json` (File → Import). Postman makes a collection with one folder per section (Sign-in, My Feed, Collections and so on).
2. Import the three environment files and pick one. Fill the staging and production hosts (`STAGING-HOST`, `PRODUCTION-HOST`) once the servers exist.
3. Call **Sign-in → POST /auth/login** with `email`, `password` and `device_name`, copy `data.token` into the environment's `bearerToken`, and every other request is signed in.

Bruno and Insomnia import `v1.json` the same way.

## Keeping it up to date

After changing a v1 route, a request rule or a resource, export the document again and commit it:

```
php artisan scramble:export --api=v1 --path=docs/api/v1.json
```

Run it against a migrated database so the column types are right. `tests/Feature/Api/V1/ContractTest.php` fails when a route is missing from `v1.json`, and checks that every GET endpoint returns the keys the document lists.

## Rules every endpoint follows

The document's introduction (`resources/docs/api-v1.md`) explains sign-in, headers, the error shape, cursor pages and dates.
