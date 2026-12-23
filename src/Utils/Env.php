<?php

namespace Virdiggg\SeederCi3\Utils;

class Env
{
  /**
   * Check if PHP version is below 7.
   * 
   * @return bool
   */
  public function belowPHP7()
  {
    $version = explode('.', PHP_VERSION);
    return $version[0] < 7;
  }

  /**
   * Load config file.
   * 
   * @param string $name
   * 
   * @return array
   */
  public function loadConfig($name = 'migration')
  {
    $defaultConfigFile = CI3_CONFIG_PATH . $name . '.php';
    $envConfigFile = CI3_CONFIG_PATH . ENVIRONMENT . DIRECTORY_SEPARATOR . $name . '.php';
    $file = null;

    if (file_exists($envConfigFile)) {
      $file = $envConfigFile;
    } elseif (file_exists($defaultConfigFile)) {
      $file = $defaultConfigFile;
    }

    if (!$file) {
      return [];
    }

    $config = [];

    include $file;

    return array_merge($config, ['file_path' => $file]);
  }

  /**
   * Get configuration from config.php, database.php, seeder.php, and migration.php
   * 
   * @return object
   */
  public function getConfig()
  {
    $migrationConfig = $this->loadConfig('migration');
    $seederConfig = $this->loadConfig('seeder');
    $configConfig = $this->loadConfig('config');
    $db = $this->loadDatabaseConfig();

    $config = array_merge(
      $migrationConfig,
      $seederConfig,
      $configConfig
    );

    return (object) [
      'migrationType' => $config['migration_type'] ?? 'timestamp',
      'migrationPath' => rtrim($config['migration_path'] ?? APPPATH . 'migrations', '\\/') . DIRECTORY_SEPARATOR,
      'migrationTable' => $config['migration_table'] ?? 'migrations',
      'migrationVersion' => $config['migration_version'] ?? '001',
      'dateTime' => $config['date_time'] ?? [],
      'dbConn' => $config['db_conn'] ?? 'default',
      'constructors' => $config['constructors'] ?? [],
      'limitSeed' => $config['limit_seed'] ?? 10,
      'allowRollback' => $config['allow_rollback'] ?? false,
      'baseUrl' => !empty($config['base_url']) ? rtrim($config['base_url'], '/') : 'http://localhost',
      'databases' => $db,
    ];
  }

  /**
   * Load database configuration from database.php file.
   * 
   * @return array
   */
  public function loadDatabaseConfig()
  {
    $defaultConfigFile = CI3_CONFIG_PATH . 'database.php';

    $envConfigFile = CI3_CONFIG_PATH . ENVIRONMENT . DIRECTORY_SEPARATOR . 'database.php';

    $file = file_exists($envConfigFile) ? $envConfigFile : $defaultConfigFile;

    if (!file_exists($file)) {
      return [];
    }

    $db = [];

    include $file;

    return $db;
  }

  /**
   * Get the installed version from Composer, or from composer.json when it has one.
   * 
   * @return string
   */
  public function getVersion()
  {
    $package = 'virdiggg/seeder-ci3';
    if (class_exists('\\Composer\\InstalledVersions') && \Composer\InstalledVersions::isInstalled($package)) {
      return (string) \Composer\InstalledVersions::getPrettyVersion($package);
    }

    $versionFile = SEEDER_ROOT_PATH . 'composer.json';
    if (!file_exists($versionFile)) {
      return 'unknown';
    }

    $json = file_get_contents($versionFile);

    $data = json_decode($json, true);

    if (
      !is_array($data) ||
      !isset($data['version'])
    ) {
      return 'unknown';
    }

    return $data['version'];
  }

  /**
   * Verify if database.php file exists.
   * 
   * @param string $conn
   * 
   * @return string
   * 
   * @deprecated
   */
  public function verifyDBDir($conn)
  {
    // 'databse.php' should be inside config directory, or inside subdir ENVIRONMENT
    // ENVIRONMENT should have initialized when we installed CodeIgniter 3 otherwise the apps won't run,
    // so I don't think I have to verify whether ENVIRONMENT is set or not
    $defaultConfigFile = CI3_CONFIG_PATH . 'database.php';
    $envConfigFile = CI3_CONFIG_PATH . ENVIRONMENT . DIRECTORY_SEPARATOR . 'database.php';
    if (file_exists($envConfigFile)) {
      include $envConfigFile;
    } elseif (file_exists($defaultConfigFile)) {
      include $defaultConfigFile;
    } else {
      // We're not able to find database.php file
      // So we return 'mysql' as it's default database driver when installing CodeIgniter 3
      return 'mysql';
    }

    // Access the dbdriver value dynamically
    if (isset($db[$conn]['dbdriver']) === false) {
      return 'mysql';
    }

    return $db[$conn]['dbdriver'];
  }
}
