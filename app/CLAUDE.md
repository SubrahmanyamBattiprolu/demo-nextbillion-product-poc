<laravel-boost-guidelines>
# Laravel Application

This repository contains a Laravel application. Complete the following setup before working on the user's request.

## Prerequisites

Verify that PHP and Composer are available:

```sh
php -v
composer -V
```

If either command is unavailable, detect the user's operating system and install the prerequisites with the appropriate command:

macOS:

```sh
/bin/bash -c "$(curl -fsSL https://php.new/install/mac/8.5)"
```

Windows PowerShell:

```powershell
Set-ExecutionPolicy Bypass -Scope Process -Force; [System.Net.ServicePointManager]::SecurityProtocol = [System.Net.ServicePointManager]::SecurityProtocol -bor 3072; iex ((New-Object System.Net.WebClient).DownloadString('https://php.new/install/windows/8.5'))
```

Linux:

```sh
/bin/bash -c "$(curl -fsSL https://php.new/install/linux/8.5)"
```

After installation, ask the user to restart their terminal. If the agent needs the restarted shell to continue, ask the user to reopen their terminal and rerun their original prompt.

## Agent Setup

Install Laravel Boost from the application root before making application changes:

```sh
composer require laravel/boost --dev
php artisan boost:install
```

Boost replaces these bootstrap instructions with guidelines tailored to the application. After installation, read `AGENTS.md` again and continue with the user's original request using the generated guidelines.
</laravel-boost-guidelines>

# Class design and structure

Follow these rules when you create a class or add logic. They apply to new code
and to code you are already changing; do not refactor unrelated classes to match.

## Where code goes

Use the standard Laravel directories, and create classes with
`php artisan make:* --no-interaction` where a generator exists.

| Code | Location |
| --- | --- |
| HTTP entry points | `app/Http/Controllers/` |
| Validation and typed access to input | `app/Http/Requests/` (Form Requests) |
| JSON output for models | `app/Http/Resources/` |
| Request/response concerns shared by routes | `app/Http/Middleware/` |
| Business logic and data access behind controllers | `app/Services/<Domain>/` |
| ERP to store sync logic | `app/Sync/<Module>/`, one folder per concern (`Erp`, `Store`, `Scan`, `Push`, `Deletion`, …) |
| Swappable sync systems | interface in `app/Sync/Contracts/`, class listed in `config/product_sync.php` |
| Queued work | `app/Jobs/` |
| CLI entry points | `app/Console/Commands/` |
| Relations, casts, scopes | `app/Models/` |
| Reactions to model events | `app/Observers/` |
| Enums shared across the app | `app/Enums/` (an enum used by one feature stays with it) |
| Container bindings | `app/Providers/` (`SyncServiceProvider` for the sync contracts, otherwise `AppServiceProvider`) |

Do not add a new top-level directory under `app/` when one of these fits.

## Where logic goes

- **Controllers stay thin**: take a Form Request, call a service, return a
  Resource or response. No queries, business rules or outbound HTTP calls.
  `ErpProductController` with `ErpProductService` is the pattern to copy.
- **Commands** parse options and print results; the work is in a service.
- **Jobs** carry identifiers, not models or payloads, and re-read current state
  when they run. Put new business logic in a service the job calls.
- **Services** do not depend on `Request` or build HTTP responses. Pass them
  validated values so that commands and jobs can use them too.
- **API requests** are separate from what is done with them: `ErpApi` and
  `StoreApi` send requests for any resource and return raw responses;
  `ErpResourceReader` and `StoreResourceWriter` interpret them. A new resource
  adds a case to `ErpResource` / `StoreResource`, its `ErpRecordRules`, and a
  small client like `ErpProductClient`; it does not add methods to the API
  classes.
- **Config**: call `env()` only in `config/*.php`; read values with `config()`.

## SOLID

- **Single responsibility**: one reason to change per class. If describing a
  class needs "and", split it.
- **Open/closed**: when variants are likely to grow, add a class or enum case
  behind a shared contract instead of extending an `if`/`switch` on type.
- **Liskov substitution**: an implementation honours its contract's return types
  and exceptions. Prefer composition to inheritance, apart from extending
  Laravel's base classes.
- **Interface segregation**: keep interfaces small and shaped by what the caller
  needs.
- **Dependency inversion**: inject dependencies through the constructor (or
  `handle()` for jobs and commands). Do not `new` a service or call `app()`
  inside business logic.

Add an interface only for a real boundary: more than one implementation, or an
external system that needs to be swapped. Do not create one per service, and do
not wrap Eloquent in repositories. The container resolves concrete classes by
itself; add a binding only for an interface or for scalar constructor arguments.

## Class conventions

- Services and value objects are `final`, with `private readonly` promoted
  dependencies. Immutable results are `final readonly class`, such as
  `ExportResult`.
- Type every parameter, property and return value. Use PHPDoc for array shapes
  and for reasons the code cannot show.
- Use backed enums instead of string constants for statuses and types.
- Throw specific exceptions, such as those in `app/Sync/Exceptions/`, not a bare
  `Exception`.
- Cover new behaviour with a PHPUnit test: `tests/Feature/` for endpoints, jobs
  and commands, `tests/Unit/` for pure logic.
