# Seeder CI3 Usage Guide

This document explains the available commands and development workflows provided by Seeder CI3.

---

# Command List

Show all available commands:

```bash
php ci3 help
```

---

# Check Current Version

Display the currently installed Seeder CI3 version.

```bash
php ci3 version
```

Useful for:

* Dependency auditing
* Upgrade verification
* CI/CD validation

---

# Initialize Seeder CI3

Initialize Seeder CI3 inside your CodeIgniter 3 project.

```bash
php ci3 init
```

This command automatically:

* Creates `App_ci3.php`
* Creates CLI bootstrap file `ci3`
* Publishes Seeder configuration
* Publishes migration hooks
* Publishes templating engine (layout wrapper, example view, helper file)
* Migrates legacy migration hooks

---

# Organize Migration Files

Move executed migration files into the `migrated` directory.

```bash
php ci3 tidy
```

Useful for:

* Cleaning migration directories
* Organizing large projects
* Separating executed migrations

---

# Run Migrations

Execute all pending migrations.

```bash
php ci3 migrate
```

Seeder CI3 supports:

* Sequential migrations
* Timestamp migrations
* Multiple database connections

---

# Rollback Migration

Rollback the latest migration batch.

```bash
php ci3 rollback
```

---

## Rollback to Specific Version

```bash
php ci3 rollback --to=5
```

---

## Rollback Using Specific Database Connection

```bash
php ci3 rollback --db=pgsql
```

---

# Route List Generator

Print registered application routes directly in terminal.

```bash
php ci3 router:list
```

Useful for:

* API debugging
* Endpoint discovery
* Route auditing
* Internal documentation
* Legacy project maintenance

---

## Export Routes to Postman

```bash
php ci3 router:list --postman
```

Generates a Postman-compatible route collection and environment.

Currently optimized for:

```bash
application/controllers/api/*
```

---

## Swagger / OpenAPI

Every `router:list` run (with or without options) also writes `swagger-api.json` (OpenAPI 3.0.3).
By default it goes to `application/storage`, next to the Postman files. Like the table and the Postman
export, it covers routes that target `application/controllers/api/*`.

```bash
php ci3 router:list                 # table + swagger-api.json
php ci3 router:list --swagger       # + swagger.php (Swagger UI page, written to the views folder)
php ci3 router:list --out=docs      # write swagger-api.json to <project root>/docs/ instead
php ci3 router:list --postman       # + Postman files
php ci3 router:list --title="My API" --api-version=1.2.0 --auth=bearer --server=https://api.example.com
```

| Option | Description |
| --- | --- |
| `--swagger` | Also write the Swagger UI page, `swagger.php`, to the views folder. It is rewritten on every run that uses this option |
| `--out=dir` | Where to write `swagger-api.json`: relative to the project root, or absolute. Default `application/storage`. It does not move `swagger.php` or the Postman files |
| `--server=URL` | Put this URL in the spec's `servers` |
| `--title="My API"` | `info.title` and the page title |
| `--api-version=1.2.0` | `info.version` (default `1.0.0`) |
| `--auth=bearer\|basic\|apikey` | Declare a global security scheme |

### Swagger UI page

`--swagger` writes `swagger.php` to the folder CodeIgniter loads views from (`VIEWPATH`, normally
`application/views/`), whatever the application folder is called and wherever Composer's `vendor` folder
lives. Because the file is rewritten each time, keep local changes in a copy under another name.

The page:

* loads Swagger UI from the jsDelivr CDN, pinned to the version in `SwaggerUiExporter::UI_VERSION`
  (the browser needs internet access)
* calls `base_url()`, so the `url` helper must be loaded (it is autoloaded in most apps)
* is a plain CodeIgniter view; `$swaggerFile` is an optional variable holding the spec URL and
  defaults to `base_url('swagger-api.json')`
* shows `Could not load <url>: HTTP 404` when the spec cannot be fetched

It fetches the spec over HTTP, so `swagger-api.json` must be reachable by URL. `application/storage` is not
public, so pick one of these.

**A. Serve it with a route.** The file stays in `application/storage` and can sit behind your auth.

```php
// application/config/routes.php
$route['swagger']['GET']          = 'api/Docs/ui';
$route['swagger-api.json']['GET'] = 'api/Docs/spec';
```

```php
// application/controllers/api/Docs.php
class Docs extends CI_Controller
{
    /** @hidden */
    public function ui()
    {
        $this->load->view('swagger');
    }

    /** @hidden */
    public function spec()
    {
        $file = APPPATH . 'storage' . DIRECTORY_SEPARATOR . 'swagger-api.json';

        if (!is_file($file)) {
            return $this->output->set_status_header(404)->set_content_type('application/json', 'utf-8')
                ->set_output(json_encode(['message' => 'Run: php ci3 router:list']));
        }

        return $this->output->set_content_type('application/json', 'utf-8')
            ->set_header('Cache-Control: no-store')->set_output(file_get_contents($file));
    }
}
```

`@hidden` keeps these two endpoints out of the generated spec.

**B. Write it to a public folder.** Run `php ci3 router:list --out=docs`, then point the view at the file.
Anyone who can open the page can also download the file.

```php
$this->load->view('swagger', ['swaggerFile' => base_url('docs/swagger-api.json')]);
```

Notes:

* If your web server serves some folders straight from disk (the bundled `Caddyfile` and `nginx.conf` do this for
  `/docs/*`, `/assets/*` and `/upload/*`), a route under those paths never reaches PHP. Use another path for
  option A.
* The spec and the page list every route, parameter and validation rule. Protect them like any internal tool,
  or leave the routes out in production.
* `swagger.php` starts with CodeIgniter's `BASEPATH` guard, so opening the file directly only prints
  `No direct script access allowed`.

### Server URL

In the CLI the app cannot know the port you published or the sub folder you deploy to, so the spec only
gets a `servers` entry when you state one, in this order:

1. `--server=https://api.example.com`
2. `APP_URL` or `BASE_URL` environment variable (e.g. `environment:` in compose.yml)
3. `base_url` from `config.php`, unless it is the bare `http://localhost` placeholder

Otherwise `servers` is left out of the JSON and the page decides in the browser. It uses `base_url()` of the
request that renders it, which already reflects the host, the published port and a sub folder as long as your
`base_url` is built from the request (the `HTTP_HOST` + script directory logic in `config.php`):

| Page opened at | API calls go to |
| --- | --- |
| `http://localhost:8074/swagger` | `http://localhost:8074` |
| `https://host/myapp/swagger` | `https://host/myapp` |

A `servers` entry already in the JSON is kept. Add `?server=https://host/app` to the page URL to override it
for one session. Behind a reverse proxy that changes the host or scheme, set `--server` / `APP_URL`, or use
`?server=`.

### What is detected automatically

* Path parameters: `users/(:num)` becomes `/users/{id}`. The name comes from the controller
  method argument that the route target maps with `$1`, `$2`, ...
* Query / body fields from `$this->input->get/post/input_stream/get_post()`, `$_GET`, `$_POST`
* Uploads from `$_FILES['x']` or `$this->upload->do_upload('x')` (`multipart/form-data`)
* JSON bodies from `php://input` / `raw_input_stream`
* Validation from `form_validation->set_rules()`: `required`, `integer`, `numeric`,
  `valid_email`, `valid_url`, `min_length`, `max_length`, `exact_length`, `greater_than`,
  `less_than`, `in_list`, `alpha*`, `is_natural*`. Fields that only appear in `set_rules()` are included.
* Status codes from `set_status_header()`, `http_response_code()`, `show_error()`, `show_404()`
* Routes without an HTTP verb that read request bodies are documented as `POST`

Commented-out code is ignored.

### Annotations

Add a docblock above the controller method:

```php
/**
 * Create a user.
 *
 * Longer description (optional).
 *
 * @tag Users
 * @query int page Page number
 * @body string email required Email address
 * @body file[] photos Profile photos
 * @param int $id The user id
 * @response 201 Created
 * @response 422 Validation failed
 * @auth bearer
 * @deprecated
 */
public function create() { ... }
```

| Tag | Meaning |
| --- | --- |
| first line | Summary |
| `@tag Name[, Name2]` | Group (default: controller name) |
| `@query type name [required] description` | Query parameter |
| `@body type name [required] description` | Request body field (`type`: `int`, `float`, `bool`, `string`, `file`, `type[]`) |
| `@param type $arg description` | Describe a path parameter (by method argument name) |
| `@response code description` | Response status |
| `@auth bearer\|basic\|apikey\|none` | Security for this endpoint (`none` removes the global one) |
| `@summary text` | Override summary |
| `@deprecated` | Mark deprecated |
| `@hidden` | Leave the endpoint out |

Annotations override anything inferred from the code.

Generated files:

| File | Location |
| --- | --- |
| `swagger-api.json` | `application/storage/`, or the folder given with `--out` |
| `postman_collection.json`, `postman_environment.json` | `application/storage/` |
| `swagger.php` (with `--swagger`) | the views folder (`VIEWPATH`, normally `application/views/`) |

---

# Generate Model

Create a new model file.

```bash
php ci3 make:model Admin/Users
```

---

## Generate Resource Model

```bash
php ci3 make:model Admin/Users --r
```

Adds resource helper methods such as:

* insert
* update
* delete
* insertIfNotExists and storeOrUpdate (see below)
* pagination helpers
* filtering helpers

---

## Generate Model + Controller

```bash
php ci3 make:model Admin/Users --c
```

Automatically generates its controller.

---

## Generate Model + Migration

```bash
php ci3 make:model Admin/Users --m
```

Automatically generates migration file.

---

## Generate Soft Delete Model

```bash
php ci3 make:model Admin/Users --soft-delete
```

Adds soft delete support automatically.

---

## Generate Faker-Enabled Model

```bash
php ci3 make:model Admin/Users --faker
```

Adds faker generation seeder for development datasets.

---

## Full Resource Example

```bash
php ci3 make:model Admin/Users --r --c --m --soft-delete --faker
```

---

# Generate Controller

Create a controller file.

```bash
php ci3 make:controller Admin/Dashboard
```

---

## Generate Resource Controller

```bash
php ci3 make:controller Admin/Dashboard --r
```

Adds common CRUD resource methods.

Useful for:

* REST APIs
* CRUD panels
* Admin dashboards

---

# Generate Migration

Create migration file.

```bash
php ci3 make:migration users
```

---

## Generate Migration With Soft Delete

```bash
php ci3 make:migration users --soft-delete
```

Automatically adds:

* `deleted_at`
* `deleted_by`

fields.

---

# Generate Seeder

Generate seeder from existing database table.

```bash
php ci3 make:seeder users
```

---

## Seeder With Row Limit

```bash
php ci3 make:seeder users --limit=10
```

Useful for:

* QA datasets
* Demo systems
* Development environments
* Lightweight seed snapshots

---

# Generate Faker Data

Generate faker-based development datasets.

```bash
php ci3 make:faker users
```

Seeder CI3 automatically analyzes table structure and attempts to generate contextual fake data.

---

## Faker With Row Limit

```bash
php ci3 make:faker users --limit=100
```

---

## Fallback Faker Fields

If table metadata cannot be resolved, Seeder CI3 falls back to default fields such as:

* `username`
* `full_name`

to ensure faker generation still works in minimal environments.

---

# Wrapper Controller

Seeder CI3 includes:

```php
Virdiggg\SeederCi3\MY_Controller
```

A lightweight wrapper controller for simplifying response workflows.

---

## JSON Response Example

```php
class Api extends MY_Controller
{
    public function users()
    {
        return $this
            ->pretty(true)
            ->asJson([
                'status' => true,
                'message' => 'Success'
            ]);
    }
}
```

## Laravel-like Template Example

```php
class Orders extends MY_Controller
{
    public function index()
    {
        return $this
            ->asTemplate('orders/edit', [
                'user' => 'asd123',
                'message' => 'Success'
            ]);
    }
}
```

---

## Available Helper Methods

### pretty()

Enable pretty JSON output.

```php
$this->pretty(true);
```

---

### asJson()

Return JSON response.

```php
$this->asJson([
    'status' => true
]);
```

---

### withData()

Share view data globally.

```php
$this->withData([
    'title' => 'Dashboard'
]);
```

---

### asView()

Render normal CI3 view.

```php
$this->asView('dashboard/index');
```

---

### asTemplate()

Render normal CI3 view with blade-like templating.

```php
$this->asTemplate('dashboard/index');
```

---

### asHtml()

Render CI3 view as HTML string.

```php
$html = $this->asHtml('emails/template');
```

Useful for:

* Email templates
* PDF rendering
* Background jobs
* Queue workers

---

# PostgreSQL Helper

Seeder CI3 includes:

```php
storeOrUpdate()
```

for PostgreSQL-friendly UPSERT-like workflows.

---

## Example With Explicit Conditions

```php
$param = [
    'name' => 'myname',
    'username' => 'myusername',
    'password' => password_hash('password1', PASSWORD_BCRYPT),
];

$conditions = [
    'name' => 'myname',
    'username' => 'myusername',
];

$res = $this->mymodel->storeOrUpdate($param, $conditions);
```

This will:

- Insert a row if no matching record exists
- Update the existing row otherwise

---

## Example Using Automatic Conditions

```php
$param = [
    'name' => 'myname',
    'username' => 'myusername',
    'password' => password_hash('password1', PASSWORD_BCRYPT),
];

$res = $this->mymodel->storeOrUpdate($param);
```

If no explicit conditions are provided:

- The library automatically derives conditions from `$param`
- Exception fields are excluded automatically

---

# Migration Hooks

Seeder CI3 supports:

* Pre-migration hooks
* Post-migration hooks
* Legacy hook migration

Useful for:

* Grant privilege automation
* Deployment pipelines
* Logging
* Database synchronization
* Environment preparation

---

# Recommended Workflow

Typical workflow:

```bash
php ci3 init

php ci3 make:model Admin/Users --r --c --m --faker

php ci3 migrate

php ci3 make:faker users --limit=100
```

This workflow quickly bootstraps:

* Migration
* Model
* Controller
* Faker dataset
* CRUD structure

for rapid development.
