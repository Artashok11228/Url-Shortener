# URL Shortener

[![CI](https://github.com/Artashok11228/Url-Shortener/actions/workflows/ci.yml/badge.svg)](https://github.com/Artashok11228/Url-Shortener/actions/workflows/ci.yml)

A Laravel URL shortener built as a portfolio and learning project. It covers the full request lifecycle of a real backend feature: validate input, authorize access, resolve a short code, cache hot reads, and record clicks asynchronously.

You can create short links (auto-generated code or custom alias), open them publicly via redirect, manage them through a Sanctum API or a Blade dashboard, attach tags, and inspect click counts—without an N+1 query problem on the list page.

> Phased plan and acceptance criteria: [`DEVELOPMENT.md`](DEVELOPMENT.md)  
> Decision notes and lessons learned: [`LEARNING.md`](LEARNING.md)  
> API contract: [`docs/openapi.yaml`](docs/openapi.yaml)

---

## Why this project exists

This is not a clone of Bitly for production traffic. It is a deliberately scoped backend exercise that forces you to practice patterns interviewers and senior reviewers actually ask about:

| Topic | What this repo demonstrates |
|---|---|
| Request lifecycle | Form Request → Action → Model → Resource / redirect |
| Auth vs authorization | Sanctum tokens for API, session for dashboard, `LinkPolicy` for ownership |
| Caching | Redis lookup by short code, re-check expiry on hit, invalidate on update/delete |
| Async work | `LinkClicked` event → queued `RecordClickJob` so redirects stay fast |
| Query performance | Dashboard uses `with('tags')` + `withCount('clicks')`; measured vs lazy loading |
| Honest measurement | k6 redirect benchmarks recorded even when Redis did not win on a single-threaded local server |

If you are reading the code to learn Laravel, start with [Reading the codebase](#reading-the-codebase).

---

## Features

- Create short links from HTTP/HTTPS destinations only (`SafeUrl` validation)
- Auto-generated short codes or custom aliases (unique at the database layer)
- Optional expiry; expired links return `410 Gone`
- Public redirect: `GET /{code}` → `302` (no auth required)
- Soft boundaries for missing / inactive / deleted links → `404`
- Sanctum API for login, CRUD on links, and current-user profile
- Web dashboard: paginated link list, tags, click counts
- Redis cache for redirect resolution + Redis queue for click inserts
- Seeded demo accounts and a fixed demo link (`/laravel`)

---

## Tech stack

| Layer | Choice |
|---|---|
| Language / framework | PHP 8.3+ (developed on 8.4), Laravel 13 |
| Auth | Laravel Sanctum (API tokens) + session auth (dashboard) |
| Database | MySQL via Sail (SQLite OK for local/tests) |
| Cache & queue | Redis (`CACHE_STORE=redis`, `QUEUE_CONNECTION=redis`) |
| Tests / style | Pest, Laravel Pint |
| Local env | Laravel Sail (Docker Compose) |
| Optional load script | [k6](https://k6.io/) (`scripts/redirect-bench.js`) |

---

## Architecture at a glance

```
Create link (API)
  StoreLinkRequest → CreateLink → ShortCodeGenerator / alias → Link (+ owner)

Public redirect
  GET /{code} → ResolveLink → LinkCache (Redis) or DB
            → 302 Location
            → LinkClicked → RecordClickJob (Redis queue) → clicks table

Dashboard
  auth session → DashboardController
              → Link::with('tags')->withCount('clicks')->paginate()
```

**Redirect status codes**

| Condition | Status |
|---|---|
| Active, not expired | `302` |
| Missing, soft-deleted, or inactive | `404` |
| Past `expires_at` | `410` |

**Cache & queue behavior (important)**

- Cache key: `links:code:{code}`. A cache hit still re-checks expiry so stale “valid” entries cannot redirect forever.
- Update/delete of a link forgets that key (cache invalidation).
- After a successful redirect, click recording is deferred. The visitor does not wait for the `INSERT`.
- Jobs retry up to 3 times (1s, 5s, 15s). Final failure lands in `failed_jobs` and is logged; the redirect already happened.
- The queue is at-least-once. In rare cases a click may be stored twice. Approximate counts are accepted for this educational scope.

Adding the queue changes latency conditions vs the Phase 4 cache-only run—do not compare those numbers directly. See [`docs/benchmarks/phase-05-queue-note.md`](docs/benchmarks/phase-05-queue-note.md).

---

## Prerequisites

- **Recommended:** Docker Desktop (Windows: WSL2) for Sail
- **Without Docker:** PHP 8.3+, Composer, and a reachable Redis instance
- Optional: [k6](https://k6.io/) to reproduce redirect benchmarks

---

## Getting started

### Option A — Sail (recommended)

Sail brings up the app, MySQL, and Redis together. Default `.env.example` values target that stack (`DB_HOST=mysql`, `REDIS_HOST=redis`, `CACHE_STORE=redis`, `QUEUE_CONNECTION=redis`).

```bash
cp .env.example .env
composer install
# Only if compose.yaml is missing:
php artisan sail:install
./vendor/bin/sail up -d
./vendor/bin/sail artisan key:generate
./vendor/bin/sail artisan migrate
./vendor/bin/sail artisan db:seed
```

On Windows Git Bash, if `sail` misbehaves, run the same commands inside WSL.

App URL is typically `http://localhost`.

Sanity checks:

```bash
./vendor/bin/sail artisan db:show
./vendor/bin/sail redis redis-cli ping
```

Redis should reply `PONG`. Click recording needs a worker:

```bash
./vendor/bin/sail artisan queue:work redis
```

### Option B — Local PHP (no Docker)

You can use SQLite for the database. Redis is still required for realistic cache + queue behavior.

```bash
cp .env.example .env
# Example .env adjustments:
# DB_CONNECTION=sqlite
# CACHE_STORE=redis
# QUEUE_CONNECTION=redis
# REDIS_HOST=127.0.0.1
composer install
php artisan key:generate
touch database/database.sqlite   # if needed
php artisan migrate
php artisan db:seed
php artisan serve
```

Second terminal:

```bash
php artisan queue:work redis
```

> **Warning:** `migrate:fresh` drops all tables. Do not run it against data you care about—only on a fresh or disposable database.

---

## Demo walkthrough (~5 minutes)

After `db:seed`:

| Role | Email | Password |
|---|---|---|
| Admin | `admin@example.com` | `password` |
| Demo user | `demo@example.com` | `password` |

Fixed demo link: `GET /laravel` → `https://laravel.com/docs` (tags `docs`, `promo`, plus pre-seeded clicks).

1. Start the app and Redis; run `queue:work redis`.
2. Open `http://localhost/login` as `demo@example.com` / `password`.
3. Visit `/dashboard` — confirm the `laravel` link, tags, and click count.
4. Use **Edit tags**, add a tag, save.
5. In another terminal: `curl -I http://localhost/laravel` — expect `302`.
6. Hit the URL again with the worker running; watch the dashboard (or `clicks` table) increase.
7. Optional API path:

```bash
curl -X POST http://localhost/api/login \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{"email":"demo@example.com","password":"password"}'

curl -X POST http://localhost/api/links \
  -H "Authorization: Bearer TOKEN" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{"original_url":"https://example.com","alias":"my-launch"}'

curl -I http://localhost/my-launch
```

---

## API overview

Full request/response schemas live in [`docs/openapi.yaml`](docs/openapi.yaml) (import into Swagger UI or Postman).

| Method | Path | Auth | Purpose |
|---|---|---|---|
| `POST` | `/api/login` | — | Issue Sanctum token (throttled) |
| `GET` | `/api/me` | Bearer | Current user |
| `POST` | `/api/logout` | Bearer | Revoke current token |
| `GET` | `/api/links` | Bearer | List links (owner: own; admin: all) |
| `POST` | `/api/links` | Bearer | Create link |
| `GET` | `/api/links/{id}` | Bearer | Show one link |
| `PATCH` | `/api/links/{id}` | Bearer | Update link |
| `DELETE` | `/api/links/{id}` | Bearer | Delete link |
| `GET` | `/{code}` | — | Public redirect (`302` / `404` / `410`) |

Owners manage only their links. Admins can manage every link. Changing an `id` in the URL cannot bypass `LinkPolicy`.

---

## Reading the codebase

Suggested order for learning (not alphabetical):

| Step | Flow | Key files |
|---|---|---|
| 1 | Create a link | `app/Actions/CreateLink.php`, `StoreLinkRequest`, `SafeUrl`, `ShortCodeGenerator`, `LinkPolicy` |
| 2 | Resolve + cache | `RedirectController`, `ResolveLink`, `LinkCache` |
| 3 | Record a click | `LinkClicked`, `DispatchRecordClickJob`, `RecordClickJob`, `RecordClick` |
| 4 | Auth surfaces | `AuthController` (API), `WebAuthController` (session), `LinkPolicy` |
| 5 | Dashboard / N+1 | `DashboardController` (`with('tags')`, `withCount('clicks')`) |

**Mental model**

1. **Actions** hold use-case logic so controllers stay thin.
2. **Policies** answer “may this user touch this link?” after authentication.
3. **Cache** speeds repeated redirects; invalidation keeps correctness when data changes.
4. **Queue** moves side effects (click insert) off the hot path.

---

## Measurement evidence

Claims about performance are tied to recorded runs—not vibes.

### Redirect + Redis cache (Phase 4)

- Tool: k6, `redirects: 0` (do not follow the destination `Location`)
- Environment: Windows, `php artisan serve` on `127.0.0.1:8000`, local SQLite, local Redis
- Meaningful latency used `VUS=1`; 20 VUs mostly queued on a single-threaded server
- **Result:** No clear Redis win in this setup. Laravel bootstrap + single-threaded PHP outweighed one `SELECT`. Cache correctness and invalidation are covered by tests.

Details: [`docs/benchmarks/phase-04-results.md`](docs/benchmarks/phase-04-results.md)

```bash
k6 run -e BASE_URL=http://127.0.0.1:8000 -e CODE=bench -e VUS=1 -e DURATION=20s scripts/redirect-bench.js
```

### Dashboard N+1 (Phase 6)

| Mode | 5 links | 20 links |
|---|---|---|
| Lazy (broken) | 11 queries | 41 queries |
| Eager (`with` + `withCount`) | 2 queries | 2 queries |

Details: [`docs/benchmarks/phase-06-n1.md`](docs/benchmarks/phase-06-n1.md)

---

## Tests and formatting

```bash
# Sail
./vendor/bin/sail artisan test
./vendor/bin/sail pint

# Local
php artisan test
vendor/bin/pint
```

Pest runs against in-memory SQLite (`:memory:`) and does not touch your local demo data. Pint only normalizes PHP style; it is not a substitute for tests.

---

## Out of scope

Intentionally not built (keeps the educational surface honest):

- Advanced analytics / charts
- Aggressive rate limits, captcha, or abuse detection beyond basic login throttle
- Idempotency keys to prevent duplicate click rows
- Separate SPA frontend
- Custom domains / multi-tenancy
- Full tag CRUD via API (tags are managed from the dashboard)

Sensible next steps if you extend the project: click idempotency, then harder abuse controls on link creation.

---

## Learning phases (summary)

1. Foundation — Sail, MySQL, Redis, Pest, Pint  
2. Link core — create, alias, expiry, redirect  
3. Users & access — Sanctum, policies, ownership  
4. Cache & measurement — Redis + k6  
5. Events & queue — async click recording  
6. Dashboard & N+1 — Blade UI, tags, eager loading  
7. Delivery — README, demo path, evidence, presentation polish  

Phased checklist and status: [`DEVELOPMENT.md`](DEVELOPMENT.md).
