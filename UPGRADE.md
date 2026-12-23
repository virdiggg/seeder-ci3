# Seeder CI3 Upgrade Guide

This document explains how to upgrade older Seeder CI3 installations to version 3.x and lists deprecated commands.

---

# Overview

Seeder CI3 v3 introduces:

* Dedicated CLI bootstrap (`php ci3`)
* Automatic initialization workflow
* Migration hook separation
* Improved command structure
* Wrapper controller utilities
* Cleaner migration lifecycle handling

Version 3.x is designed to modernize older Seeder CI3 projects while remaining compatible with existing CodeIgniter 3 applications.

---

# Upgrade Path

Supported upgrade paths:

* 1.x → 3.x
* 2.x → 3.x

---

# Upgrade: 2.x → 3.x

Upgrading from version 2.x is straightforward.

Run:

```bash
php index.php app init
```

This command will automatically:

* Create CLI bootstrap file
* Publish Seeder CI3 configuration
* Publish migration hooks
* Publish new entry point controller
* Copy the migration callback from `App::__destruct()` to `application/hooks/PostMigration.php`

`App.php` itself is not changed. It is safe to run the command again, the callback is only copied once.

---

## Migration Callback From `App::__destruct()`

In 2.x the callback runs after `php index.php app migrate`:

```php
public function __destruct()
{
    if ($this->migrateCalled) {
        $this->db->query("GRANT SELECT ON ALL TABLES IN SCHEMA public TO myrole");
    }
}
```

In 3.x the same callback is in the hook, and runs after `php ci3 migrate`:

```php
public function handle()
{
    $CI = &get_instance();

    // Migrated from legacy App::__destruct()
    $CI->db->query("GRANT SELECT ON ALL TABLES IN SCHEMA public TO myrole");
}
```

Everything inside `if ($this->migrateCalled) { ... }` is copied and `$this` becomes `$CI`. Some callbacks need your help, the command prints a warning for them:

| In `App::__destruct()` | Result |
| --- | --- |
| Uses a property or method of `App` itself, `self::` or an imported class | Copied as a comment, adjust it by hand |
| No `if ($this->migrateCalled) { ... }`, for example `if (!$this->migrateCalled) return;` | Not copied, move it by hand |
| Code outside the `if` | Only the code inside the `if` is copied |

`php index.php app migrate` still runs the destructor and not the hook, so the callback never runs twice.
Once you only use `php ci3 migrate`, you can delete `App.php`.

If an older 3.x version left a syntax error in `PostMigration.php`, delete that file and run `php ci3 init` again.

---

In case you want to update the config, entry point, or bootstrapping to latest version available:

```bash
php ci3 init
```

---

## Important Change

Migration lifecycle hooks should now be moved into:

```bash
application/hooks/PostMigration.php
```

or:

```bash
application/hooks/PreMigration.php
```

instead of placing them inside controller destructors.

`php ci3 migrate` does not load `App.php`, so its destructor is not called.

---

## Recommended Migration Hook Structure

Example:

```php
class PostMigration
{
    public function handle()
    {
        $CI = &get_instance();

        // Custom migration hooks here
    }
}
```

Useful for:

* Grant privileges
* Deployment automation
* Logging
* Post-migration synchronization

---

# Upgrade: 1.x → 3.x

Version 1.x projects require a small manual setup before initialization.

---

## Step 1 — Create App_ci3.php

Create:

```bash
application/controllers/App_ci3.php
```

with the following content:

```php
<?php defined('BASEPATH') or exit('No direct script access allowed');

use Virdiggg\SeederCi3\MY_AppController;

class App_ci3 extends MY_AppController
{
    public function __construct()
    {
        parent::__construct();
    }
}
```

---

## Step 2 — Run Initialization

Run:

```bash
php index.php app_ci3 init
```

or:

```bash
php ci3 init
```

Seeder CI3 will then:

* Publish configuration
* Create CLI bootstrap
* Publish migration hooks
* Upgrade compatible structures automatically

---

# Deprecated Commands

Starting from Seeder CI3 v3:

```bash
php index.php app <command>
```

is considered deprecated for most commands.

---

## Deprecated Command Mapping

| Deprecated Command             | Replacement               | Status                    |
| ------------------------------ | ------------------------- | ------------------------- |
| `php index.php app help`       | `php ci3 help`            | Not Working               |
| `php index.php app version`    | `php ci3 version`         | Still Working (Deprecated)|
| `php index.php app publish`    | `php ci3 init`            | Still Working (Deprecated)|
| `php index.php app migrate`    | `php ci3 migrate`         | Still Working (Deprecated)|
| `php index.php app rollback`   | `php ci3 rollback`        | Still Working (Deprecated)|
| `php index.php app seed`       | `php ci3 make:seeder`     | Not Working               |
| `php index.php app migration`  | `php ci3 make:migration`  | Still Working (Deprecated)|
| `php index.php app faker`      | `php ci3 make:faker`      | Not Working               |
| `php index.php app controller` | `php ci3 make:controller` | Still Working (Deprecated)|
| `php index.php app model`      | `php ci3 make:model`      | Still Working (Deprecated)|
| `php index.php app router`     | `php ci3 router:list`     | Not Working               |
| `php index.php app tidy`       | `php ci3 tidy`            | Not Working               |

---

# Recommended Command Style

Use:

```bash
php ci3 <command>
```

instead.

Example:

```bash
php ci3 migrate
php ci3 rollback
php ci3 make:model Users
```

---

# Exception

The following command remains valid and supported:

```bash
php index.php app init
```

This command is still supported to simplify legacy project upgrades.

---

# Deprecated: publish

The old:

```bash
php index.php app publish
```

command is deprecated.

Use:

```bash
php ci3 init
```

instead.

---

# Why The Changes?

Seeder CI3 v3 separates:

* Application runtime
* Migration lifecycle hooks
* CLI tooling
* Scaffolding commands

to provide:

* Cleaner project structure
* Easier maintenance
* Better upgrade paths
* More framework-native workflows

while preserving compatibility with legacy CodeIgniter 3 systems.

---

# Recommended Upgrade Workflow

For most projects:

```bash
composer require virdiggg/seeder-ci3:^3.0

php index.php app init

php ci3 version
```

Then check `PostMigration.php`. Move anything that was not copied into:

```bash
application/hooks/PostMigration.php
```

or:

```bash
application/hooks/PreMigration.php
```

depending on your use case.

---

# Notes

Seeder CI3 v3 focuses heavily on backward compatibility.

Most existing projects can upgrade with minimal changes, especially if migration-related logic is already centralized.

Projects with heavily customized migration destructors may require manual migration hook adjustments.
