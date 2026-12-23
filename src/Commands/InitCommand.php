<?php

namespace Virdiggg\SeederCi3\Commands;

use Virdiggg\SeederCi3\Console\Command;
use Virdiggg\SeederCi3\Utils\{File, LegacyHook, Str};

class InitCommand extends Command
{
  protected $input;
  protected $fl;
  protected $str;
  protected $env;

  public function __construct($input, $env)
  {
    $this->input = $input;
    $this->env = $env;

    $this->fl = new File();
    $this->str = new Str();
  }

  public function handle()
  {
    try {
      $this->publishAppController();
      $this->publishCli();
      $this->publishConfig();
      $this->publishMigrationHooks();
      $this->publishTemplates();

      echo $this->str->greenText("Seeder CI3 initialized");
    } catch (\Throwable $th) {
      echo $this->str->redText('Seeder CI3 initialization failed: ' . $th->getMessage());
      return;
    }
  }

  private function publishTemplates()
  {
    $viewPath = APPPATH . 'views';
    $this->fl->ensureDirectoryExists($viewPath . DIRECTORY_SEPARATOR . 'layouts');

    $templateWrapperPath = $viewPath . DIRECTORY_SEPARATOR . 'layouts' . DIRECTORY_SEPARATOR . 'wrapper.php';
    $templateExamplePath = $viewPath . DIRECTORY_SEPARATOR . 'example.php';
    $templateHelperPath = APPPATH . 'helpers' . DIRECTORY_SEPARATOR . 'template_helper.php';

    $sourceWrapper = SEEDER_ROOT_PATH . 'bootstrap' . DIRECTORY_SEPARATOR . 'wrapper.php';
    $sourceExample = SEEDER_ROOT_PATH . 'bootstrap' . DIRECTORY_SEPARATOR . 'example.php';
    $sourceHelper = SEEDER_ROOT_PATH . 'bootstrap' . DIRECTORY_SEPARATOR . 'template_helper.php';

    if (!file_exists($templateWrapperPath)) {
      copy($sourceWrapper, $templateWrapperPath);
      echo $this->str->greenText("Successfully created: " . $templateWrapperPath);
    } else {
      echo $this->str->yellowText("Template file already exists");
    }

    if (!file_exists($templateExamplePath)) {
      copy($sourceExample, $templateExamplePath);
      echo $this->str->greenText("Successfully created: " . $templateExamplePath);
    } else {
      echo $this->str->yellowText("Example file already exists");
    }

    if (!file_exists($templateHelperPath)) {
      copy($sourceHelper, $templateHelperPath);
      echo $this->str->greenText("Successfully created: " . $templateHelperPath);
    } else {
      echo $this->str->yellowText("Template helper file already exists");
    }
  }

  private function publishAppController()
  {
    $appPath = APPPATH . 'controllers' . DIRECTORY_SEPARATOR . 'App_ci3.php';

    $templatePath = SEEDER_ROOT_PATH . 'bootstrap' . DIRECTORY_SEPARATOR . 'App_ci3.php';

    if (!file_exists($appPath)) {
      copy($templatePath, $appPath);
      echo $this->str->greenText("Successfully created: " . $appPath);
      return;
    }

    $content = file_get_contents($appPath);

    if (strpos($content, 'Virdiggg\\SeederCi3\\MY_AppController') !== false) {
      return;
    }

    $content = preg_replace(
      '/class\s+App_ci3\s+extends\s+CI_AppController/',
      "use Virdiggg\\SeederCi3\\MY_AppController;\n\nclass App_ci3 extends MY_AppController",
      $content
    );

    file_put_contents($appPath, $content);

    echo $this->str->greenText("Successfully updated: " . $appPath);
  }

  private function publishCli()
  {
    $target = FCPATH . 'ci3';

    $source = SEEDER_ROOT_PATH . 'bootstrap' . DIRECTORY_SEPARATOR . 'ci3';

    $shouldCopy = true;

    if (file_exists($target)) {
      $old = md5_file($target);
      $new = md5_file($source);

      if ($old === $new) {
        $shouldCopy = false;
      }
    }

    if ($shouldCopy) {
      copy($source, $target);
      @chmod($target, 0755);
      echo $this->str->greenText("Successfully created: " . $target);
    }
  }

  private function publishConfig()
  {
    $defaultConfigFile = APPPATH . 'config' . DIRECTORY_SEPARATOR . 'seeder.php';
    $envConfigFile = APPPATH . 'config' . DIRECTORY_SEPARATOR . ENVIRONMENT . DIRECTORY_SEPARATOR . 'seeder.php';

    if (file_exists($envConfigFile)) {
      $target = $envConfigFile;
    } elseif (file_exists($defaultConfigFile)) {
      $target = $defaultConfigFile;
    } else {
      $target = $defaultConfigFile;
    }

    $defaultConfig = SEEDER_ROOT_PATH . 'bootstrap' . DIRECTORY_SEPARATOR . 'seeder.php';

    if (!file_exists($target)) {
      copy($defaultConfig, $target);
      echo $this->str->greenText("Successfully created: " . $target);
      return;
    }

    include $target;

    $updated = false;

    $required = [
      'allow_rollback' => "ENVIRONMENT !== 'production'",
      'migration_type' => "'timestamp'",
      'migration_path' => "APPPATH . 'migrations' . DIRECTORY_SEPARATOR",
      'date_time' => '[]',
      'db_conn' => "'default'",
      'limit_seed' => '10',
      'constructors' => '[]',
    ];

    $content = file_get_contents($target);

    foreach ($required as $key => $default) {
      if (strpos($content, "\$config['{$key}']") === false) {
        $content .= PHP_EOL . "\$config['{$key}'] = {$default};" . PHP_EOL;
        $updated = true;
      }
    }

    if ($updated) {
      file_put_contents($target, $content);
      echo $this->str->greenText("Successfully adjusted: " . $target);
    }
  }

  private function publishMigrationHooks()
  {
    $hooksPath = APPPATH . 'hooks' . DIRECTORY_SEPARATOR;

    $this->fl->ensureDirectoryExists($hooksPath);

    $postMigrationPath = $hooksPath . 'PostMigration.php';
    $postMigration = SEEDER_ROOT_PATH . 'bootstrap' . DIRECTORY_SEPARATOR . 'PostMigration.php';

    if (!file_exists($postMigrationPath)) {
      copy($postMigration, $postMigrationPath);
      echo $this->str->greenText("Successfully created: " . $postMigrationPath);
    } else {
      echo $this->str->yellowText("Post Migration hooks already exists");
    }

    $preMigrationPath = $hooksPath . 'PreMigration.php';
    $preMigration = SEEDER_ROOT_PATH . 'bootstrap' . DIRECTORY_SEPARATOR . 'PreMigration.php';

    if (!file_exists($preMigrationPath)) {
      copy($preMigration, $preMigrationPath);
      echo $this->str->greenText("Successfully created: " . $preMigrationPath);
    } else {
      echo $this->str->yellowText("Pre Migration hooks already exists");
    }

    $this->migrateLegacyHooks($postMigrationPath);
  }

  private function migrateLegacyHooks($postMigrationPath)
  {
    $legacyApp = APPPATH . 'controllers' . DIRECTORY_SEPARATOR . 'App.php';

    $result = (new LegacyHook())->migrate($legacyApp, $postMigrationPath);

    if ($result['status'] === LegacyHook::MIGRATED) {
      echo $this->str->greenText($result['message']);
    } elseif ($result['status'] !== LegacyHook::NOTHING) {
      echo $this->str->redText('WARNING: ' . $result['message']);
    }
  }
}
