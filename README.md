# ERP → eCommerce product sync (POC)

A Laravel 13 proof of concept that keeps an eCommerce store's products in step
with an ERP. It ships with a mock ERP API and a mock store API, so it runs end
to end with no outside systems.

What it does:

- **Three ways to detect changes**, all recorded through one write path:
  - an hourly **full scan** of the ERP catalog;
  - an **incremental sync** every 5 minutes, which reads the ERP change feed
    from a saved cursor;
  - **signed webhooks** from the ERP, processed by a queued job.
- **Change detection by hash** over configured fields, with **filters** that
  decide what is created, updated or held back.
- **A queued job per product** with leases, versioned protection against stale
  updates, bounded retries with backoff, and a cap on automatic retry rounds.
- **Safe deletion**: products missing from a complete scan, or reported deleted
  by the feed or a webhook, are archived in the store (soft delete). A
  count/percent threshold holds large deletions for review and approval.
- **Artisan commands and a schedule** for scans, retries, webhook replay,
  deletion approval and reports.

Full design notes with flow diagrams:
[Product sync POC: ERP to eCommerce](https://claude.ai/artifact/1VjQo718jR8q8xVVAAXYHU).

## Stack

| Part | Version |
| --- | --- |
| Laravel | 13 |
| PHP | 8.3 (php-fpm) |
| Web server | nginx 1.27, on port 8000 |
| Database | MySQL 8.4 (host port 3307); the dev `.env` can use SQLite |
| Queue, cache, locks | Laravel `database` drivers |
| Tests | PHPUnit 12 |

## Repository layout

```
docker-compose.yml     app (php-fpm), nginx, mysql
docker/                Dockerfile for PHP, nginx config
app/                   the Laravel application
  app/Sync/            the sync, one folder per concern:
    Contracts/           interfaces for the ERP, store and queue
    Http/                sending API requests (timeouts, retries)
    Erp/, Store/         API endpoints, and the clients that interpret them
    Scan/                full scan and incremental sync
    Observation/         recording what was read from the ERP
    Filtering/, Hashing/, Decisions/   what changed and whether to push it
    Push/                pushing one product: claim, push, record the result
    Deletion/, Retry/    archiving missing products, retrying failed ones
    Webhooks/            receiving, processing and replaying ERP webhooks
    Queue/, Reporting/   queuing sync work, reading runs for reports
  app/Services/        services behind the controllers: mock API data access, dummyjson export
  app/Jobs/            SyncProductJob, ProcessErpWebhookJob, mock webhook sender
  app/Http/Controllers/Mock/      mock ERP and store APIs
  app/Http/Controllers/Webhooks/  inbound ERP webhook endpoint
  app/Console/Commands/           product-sync:* commands
  config/product_sync.php         sync settings
  config/mock_apis.php            mock API settings
  tests/Feature/Sync/             sync tests
```

## Getting started

Requires Docker with Docker Compose.

```bash
# 1. Start the containers
docker compose up -d --build

# 2. Install dependencies and create the environment file
docker compose exec app composer install
docker compose exec app cp -n .env.example .env
docker compose exec app php artisan key:generate

# 3. Create the schema and seed the mock ERP (products + one integration)
docker compose exec app php artisan migrate --seed
```

The seeder creates 20 mock ERP products (ERP-0001 to ERP-0020), an empty mock store and the integration
`mock-erp-to-mock-store`. It is safe to run again.

To use MySQL instead of SQLite, set these in `app/.env`:

```dotenv
DB_CONNECTION=mysql
DB_HOST=mysql
DB_PORT=3306
DB_DATABASE=demo_next_app
DB_USERNAME=demo
DB_PASSWORD=demo
```

## Running a sync

```bash
# Full scan: queue creates/updates, then evaluate deletions
docker compose exec app php artisan product-sync:reconcile

# Process the queued product jobs
docker compose exec app php artisan queue:work --stop-when-empty

# See what happened
docker compose exec app php artisan product-sync:report
```

To run continuously, keep a worker and the scheduler running:

```bash
docker compose exec app php artisan queue:work
docker compose exec app php artisan schedule:work
```

The mock APIs are served under `http://localhost:8000/api/mock/erp/products`
and `http://localhost:8000/api/mock/ecommerce/products`. They are enabled
whenever `APP_ENV` is not `production`.

### Webhooks

The endpoint is `POST /api/webhooks/erp/{integration-slug}`. Each request must
carry:

- `X-Webhook-Timestamp`: Unix time, within 300 seconds of the server clock;
- `X-Webhook-Signature`: `sha256=` + HMAC-SHA256 of `"{timestamp}.{body}"`
  with the integration's `webhook_secret`.

Body: `{"id": "<unique event id>", "type": "product.updated", "data": {"sku": "ERP-0001"}}`.
Types are `product.created`, `product.updated` and `product.deleted`.

The endpoint answers `202` at once and stores each event id only once. The job
treats the event only as a hint: it re-reads the product from the ERP and
syncs its current state.

To have the mock ERP send webhooks when its products change, set
`MOCK_ERP_WEBHOOKS_ENABLED=true` in `app/.env`.

## Commands

| Command | What it does |
| --- | --- |
| `product-sync:reconcile [integration]` | Full ERP scan (alias `product-sync:scan`). |
| `product-sync:incremental [integration]` | Read the ERP change feed since the saved cursor. |
| `product-sync:retry-failed [integration] [--sku=] [--force] [--dry-run]` | Re-queue failed products. `--force` ignores the cooldown and the retry-round cap. |
| `product-sync:replay-webhooks [integration] [--event=] [--stuck=30] [--dry-run]` | Re-process failed or stuck webhook events. |
| `product-sync:approve-deletions {run} [--force]` | Approve deletions held for review. |
| `product-sync:report [run] [--integration=] [--json]` | Show a run, workflow totals, the deletion report and products needing a manual retry. |

Default schedule (`routes/console.php`, all with overlap and one-server locks):

| Command | Cron |
| --- | --- |
| `product-sync:reconcile` | `0 * * * *` (hourly) |
| `product-sync:incremental` | `*/5 * * * *` |
| `product-sync:retry-failed` | `5 * * * *` |
| `product-sync:replay-webhooks` | `5 * * * *` |

## Configuration

Main settings, all in `app/.env`:

| Variable | Default | Purpose |
| --- | --- | --- |
| `PRODUCT_SYNC_ERP_DRIVER` | `mock` | ERP to read from, see [Swapping systems](#swapping-systems) |
| `PRODUCT_SYNC_STORE_DRIVER` | `mock` | Store to write to |
| `PRODUCT_SYNC_QUEUE_DRIVER` | `laravel` | How sync work is queued |
| `PRODUCT_SYNC_QUEUE_CONNECTION` | `QUEUE_CONNECTION` | Laravel queue connection for sync jobs |
| `PRODUCT_SYNC_QUEUE` | `default` | Queue for sync jobs |
| `PRODUCT_SYNC_SCHEDULE_ENABLED` | `true` | Register the schedule |
| `PRODUCT_SYNC_RECONCILE_CRON` | `0 * * * *` | Full scan schedule |
| `PRODUCT_SYNC_INCREMENTAL_CRON` | `*/5 * * * *` | Incremental schedule |
| `PRODUCT_SYNC_RETRY_CRON` | `5 * * * *` | Retry and webhook replay schedule |
| `PRODUCT_SYNC_DELETION_ENABLED` | `true` | Allow deletions at all |
| `PRODUCT_SYNC_MAX_RETRY_ROUNDS` | `3` | Automatic retry rounds before a failed product needs a manual retry |
| `MOCK_APIS_ENABLED` | on unless production | Serve the mock APIs |
| `MOCK_ERP_WEBHOOKS_ENABLED` | `false` | Mock ERP sends webhooks on changes |
| `MOCK_ERP_WEBHOOK_SECRET` | `mock-erp-webhook-secret` | Secret the mock ERP signs with |
| `MOCK_ECOMMERCE_FAIL_SKUS` | empty | Comma-separated SKUs the mock store rejects (for testing failures) |
| `MOCK_ECOMMERCE_FAIL_STATUS` | `503` | HTTP status used for those rejections |

Per-integration settings (`integration_configs.settings`) override several of
these: page size, HTTP timeout, `max_attempts`, `max_retry_rounds`, the hash
fields and the deletion threshold. Filters live in `integration_configs.filters`.
See `MockApiSeeder` for a full example.

## Swapping systems

The sync depends on three interfaces in `app/Sync/Contracts/`:

| Interface | Used for | Default implementation |
| --- | --- | --- |
| `ErpProductSource` | Reading products from the ERP | `ErpProductClient` (`mock`) |
| `StoreProductDestination` | Writing products to the store | `EcommerceProductClient` (`mock`) |
| `SyncQueue` | Queuing sync work | `LaravelSyncQueue` (`laravel`) |

To use another ERP or store:

1. Write a class that implements the interface. Its comments state the product
   format and which exceptions to throw. For an HTTP API, put the endpoints in
   their own class that sends through `ApiRequestSender`, as `ErpApi` does.
2. Add it to `available` in `config/product_sync.php`, e.g.
   `'erp' => ['mock' => ..., 'acme' => AcmeErpClient::class]`.
3. Set `PRODUCT_SYNC_ERP_DRIVER=acme` (or `PRODUCT_SYNC_STORE_DRIVER`) and
   restart the queue workers.

To use another Laravel queue backend (Redis, SQS, RabbitMQ), no class is needed:
set `PRODUCT_SYNC_QUEUE_CONNECTION` to a connection in `config/queue.php`.

### Adding a resource

The API requests work for any resource, such as orders or stock:

1. Add a case with its URL path to `ErpResource` and/or `StoreResource`.
2. To read it from the ERP, write its `ErpRecordRules` (which fields a valid
   record has) and read it with `ErpResourceReader`, as `ErpProductClient` does.
3. To write it to the store, use `StoreResourceWriter`, as
   `EcommerceProductClient` does.

Only the requests are shared. Recording, change detection and the push job
(`product_sync_states`, `SyncProductJob`) are for products.

### Limits

A driver applies to every integration. Product ids from the ERP and the store
must be integers.

## Tests

```bash
# SQLite in memory (default)
docker compose exec app php artisan test

# MySQL: create the test database once ...
docker compose exec mysql mysql -uroot -proot -e \
  "CREATE DATABASE IF NOT EXISTS demo_next_testing; GRANT ALL ON demo_next_testing.* TO 'demo'@'%';"

# ... then run against it
docker compose exec -e DB_CONNECTION=mysql -e DB_HOST=mysql -e DB_PORT=3306 \
  -e DB_DATABASE=demo_next_testing -e DB_USERNAME=demo -e DB_PASSWORD=demo \
  app php artisan test
```

Current result: 425 tests pass on MySQL; on SQLite 424 pass and 1 is skipped
(it checks a MySQL JSON column type).

## Known limitations

This is a POC. Open issues found in review:

- A product created and then deleted in the ERP before its first push can be
  pushed to the store as active; the next full scan archives it.
- A future-dated `updated_at` in the ERP moves the incremental cursor into the
  future, so the feed misses later changes (full scans and webhooks still work).
- SKUs that differ only in letter case break the full scan on MySQL.
- Jobs already queued for an integration still run after it is deactivated.
- A SKU renamed in the ERP becomes a new store product; the old one is archived
  by the next full scan.
- Nothing reads changes made directly in the store back into the sync.

The Docker credentials (`demo`/`demo`, `root`/`root`) are for local
development only.
