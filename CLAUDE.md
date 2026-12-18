# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Язык общения

С пользователем всегда общайся на русском языке (ответы, пояснения, вопросы). Код, идентификаторы, сообщения коммитов и содержимое файлов проекта остаются на английском, как принято в репозитории.

## Project

Akaunting — multi-tenant online accounting software. Laravel 10 (PHP ^8.1) backend, Blade + Vue 2 + Tailwind 3 frontend built with Laravel Mix, Livewire 3 for a few interactive pieces. Extensible through "apps" (modules) powered by `akaunting/laravel-module`.

Contribution rule from the README: follow PSR coding standards and **imitate the existing Akaunting code**.

## Commands

```bash
# Setup
composer install ; npm install ; npm run dev
php artisan install --db-name="akaunting" --db-username="root" --db-password="pass" --admin-email="admin@company.com" --admin-password="123456"
php artisan sample-data:seed        # optional demo data

# Assets (Laravel Mix)
npm run dev          # one-off development build
npm run watch        # rebuild on change
npm run production   # minified + versioned build

# Tests (what CI runs)
cp .env.testing .env                # CI does this; tests use sqlite :memory:
composer test                       # NOT a test runner: installs deps without scripts + dump-autoload
php artisan test --parallel
php artisan test tests/Feature/Sales/CustomersTest.php
php artisan test --filter testItShouldCreateCustomer
```

### Local environment: Laravel Sail

PHP and Composer are not installed on the host — everything runs in the Sail containers defined in `docker-compose.yml` (`laravel.test` on PHP 8.3 with Node, `mysql` 8.4, `mailpit`). Ports and DB credentials come from `.env` (`APP_PORT`, `FORWARD_MAILPIT_DASHBOARD_PORT`; MySQL is not forwarded to the host).

```bash
docker compose up -d                                   # or ./vendor/bin/sail up -d
docker compose exec laravel.test php artisan <cmd>
docker compose exec laravel.test php artisan test tests/Feature/Sales/CustomersTest.php
docker compose exec laravel.test composer <cmd>
docker compose exec laravel.test npm run dev
./vendor/bin/sail root-shell                           # interactive shell
```

Docker here is rootless: the host user maps to **root** inside the container, and `SUPERVISOR_PHP_USER=root` in `.env`. Commands that run as the `sail` user (`sail artisan`, `sail composer`, `sail npm`, `sail shell`) cannot write to the project — use `docker compose exec laravel.test …` or `sail root-shell` instead.

Akaunting's web root is the **project root** (root `index.php`; views link assets as `/public/css/...`, `/public/js/...`), not `public/`. `artisan serve` therefore renders pages without styles; the container instead runs PHP's built-in server with `docker/router.php` (set via `SUPERVISOR_PHP_COMMAND` in `docker-compose.yml`), which serves only static assets directly and routes everything else through `index.php`.

- There is no PHP or JS lint script configured.
- `public/js` is git-ignored and must be built (`npm run dev`) before pages/feature tests render correctly; `public/css` is committed.
- New JS entry points must be registered in `webpack.mix.js` (one entry per page area: `resources/assets/js/views/<group>/<page>.js` → `public/js/<group>/<page>.min.js`).
- `composer install`/`update` run `ide-helper` generators as post scripts; use `composer test` / `composer prod` to skip them.

## Architecture

### Class naming

Classes are not suffixed with their type — the namespace carries it. Controllers are plural nouns (`App\Http\Controllers\Sales\Customers`), providers are `App\Providers\Route`, `Event`, etc., form requests are `App\Http\Requests\Common\Contact`. Files therefore alias on import (`use App\Http\Requests\Common\Contact as Request;`). Code is grouped by domain everywhere: `Auth`, `Banking`, `Common`, `Document`, `Purchases`, `Sales`, `Settings` (plus `Portal`, `Wizard`, `Install`, `Modules`, `Api` for controllers).

### Base classes

Almost everything extends something in `app/Abstracts` (`Model`, `Job`, `Http\Controller`, `Http\FormRequest`, `Report`, `Widget`, `Import`, `Export`, `BulkAction`, `Notification`, `Observer`, `Factory`, …). Shared behaviour lives in `app/Traits`; global helper functions (`company_id()`, `setting()`, `user_model_class()`, `module()`, …) are in `app/Utilities/helpers.php`.

### Multi-tenancy (companies)

- Every tenant row has `company_id`. `App\Abstracts\Model` applies the global `App\Scopes\Company` scope, so queries are automatically restricted to the current company. Use `->allCompanies()` to bypass, or set `$tenantable = false` on a model.
- The current company is resolved by the `company.identify` middleware from the `{company_id}` URL prefix that all admin/portal/etc. routes carry. In code/tests use `$company->makeCurrent()` and `company_id()`.
- Base model also brings soft deletes, model caching, `created_by` ownership, `created_from` source tracking, sortable columns and search-string filtering. List pages call `Model::...->collect()` which applies search string + sort + pagination from the request.

### Request flow: Controller → Job → Events

- Controllers stay thin. Writes go through job classes in `app/Jobs/<Domain>` (`CreateX`, `UpdateX`, `DeleteX`) dispatched with `$this->dispatch(new CreateX($request))`, or `$this->ajaxDispatch(...)` which catches exceptions and returns the `['success', 'error', 'data', 'message']` array the Vue forms expect.
- Jobs extend `App\Abstracts\Job` and declare behaviour through marker interfaces in `App\Interfaces\Job`: `ShouldCreate` (ctor: `$request`), `ShouldUpdate`/`ShouldDelete` (ctor: `$model, $request`), `HasOwner`, `HasSource`. The base constructor populates `$this->request` / `$this->model` accordingly. Jobs wrap work in `\DB::transaction`, fire `XCreating`/`XCreated`-style events from `app/Events`, and throw exceptions with translated messages for business-rule failures.
- Event → listener wiring is explicit in `app/Providers/Event.php`.
- Controller permissions are assigned automatically in the base controller constructor (`assignPermissionsToController`) from the controller's namespace/name, yielding Laratrust permissions like `create-sales-customers`, `read-…`, `update-…`, `delete-…`. New controllers need matching permissions created (see `database/seeds/Permissions.php` and `App\Traits\Permissions`).
- `$this->response($view, $data)` in controllers resolves an optional matching class under `App\Http\Responses` and serves HTML or JSON depending on the request.

### Routes

`app/Providers/Route.php` maps one file per audience, each bound to a middleware group defined in `app/Http/Kernel.php`: `admin.php`, `portal.php` (client portal), `api.php`, `guest.php`, `wizard.php`, `install.php`, `common.php`, `preview.php`, `signed.php`. It also defines route macros for modules — `Route::admin($alias, fn)`, `Route::portal`, `Route::api`, `Route::signed`, `Route::preview` — which apply the right middleware, `{company_id}/<alias>` prefix, name prefix and module controller namespace.

### Documents

Invoices and bills (and module-defined types) share one `App\Models\Document\Document` model/table discriminated by `type`; per-type behaviour (routes, translations, permissions, labels) comes from `config/type.php`. Contacts (customer/vendor), categories and transactions use the same type-config pattern.

### Modules (apps)

Modules live in `modules/<StudlyName>` under the `Modules\` namespace, mirroring the `app/` layout (own routes, jobs, listeners, views, `Tests/`). `modules/OfflinePayments` and `modules/PaypalStandard` are installed there by Composer and are not in git. PHPUnit picks up `modules/**/Tests/{Unit,Feature}`. Core exposes extension points through events (menus, reports, widgets, search strings, document lifecycle) rather than direct edits.

### Vendor overrides

`overrides/` contains patched copies of specific vendor classes (Livewire request handling, Maatwebsite Excel, Illuminate translation/view stacks, Symfony Process, laravel-module commands). `composer.json` maps them via PSR-4 and excludes the originals with `exclude-from-classmap`. When touching behaviour in those areas, edit the override, and re-check it when bumping the package.

### Updates between versions

Data/schema fix-ups for a release are listeners in `app/Listeners/Update/V<major><minor>/Version<xyz>.php`, registered under `App\Events\Install\UpdateFinished` in `app/Providers/Event.php`. The app version lives in `config/version.php`.

### Frontend

- Blade views in `resources/views/<domain>`, built from a large library of Blade components (`<x-form.group.text>`, `<x-layouts.admin>`, `<x-documents.…>`, `<x-table.…>`) whose classes are in `app/View/Components` and templates in `resources/views/components`. Prefer existing components over raw HTML.
- Each page area mounts one Vue 2 app from `resources/assets/js/views/<group>/<page>.js`, sharing logic via `resources/assets/js/mixins/global.js` and the `Form` plugin (`plugins/form.js`), with components in `resources/assets/js/components`. Forms submit via AJAX and follow the JSON `redirect` returned by the controller.
- Tailwind classes that are generated dynamically must be listed in `safelist.txt`.
- User-facing strings always go through translations; only `resources/lang/en-GB` is edited by hand — other locales are synced from Crowdin.

### Tests

- `Tests\TestCase` uses `RefreshDatabase` and seeds `Database\Seeds\TestCompany` before every test (creates a company, admin user, and installs the bundled modules).
- Feature tests extend `Tests\Feature\FeatureTestCase`: `$this->loginAs()` authenticates the seeded user and sets the `company_id` URL default so `route()` works; `$this->assertFlashLevel('success')` checks flash messages; `$this->dispatch(new CreateX($request))` creates fixtures through the real jobs. Request payloads come from factories in `database/factories` (e.g. `Contact::factory()->customer()->enabled()->raw()`).
- Test methods are named `testItShould…`.
