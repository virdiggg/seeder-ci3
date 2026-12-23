<?php

namespace Virdiggg\SeederCi3\Commands;

use Virdiggg\SeederCi3\Console\Command;
use Virdiggg\SeederCi3\Utils\{File, Str};

class TidyCommand extends Command
{
  protected $input;
  protected $fl;
  protected $str;
  protected $env;
  protected $config;

  public function __construct($input, $env,$e)
  {
    $this->input = $input;
    $this->env = $env;

    $this->fl = new File();
    $this->str = new Str();
    $this->config = $env->getConfig();
  }

  public function handle()
  {
    try {
      $result = $this->fl->tidyingFiles($this->config->migrationPath, $this->executedVersion());

      if ($result['moved'] > 0) {
        echo $this->str->greenText($result['moved'] . ' executed migration file(s) have been tidied into "migrated" folder');
      } else {
        echo $this->str->yellowText('No executed migration file to tidy');
      }

      if ($result['pending'] > 0) {
        echo $this->str->yellowText($result['pending'] . ' file(s) not executed yet were left in place');
      }
    } catch (\Throwable $th) {
      echo $this->str->redText('Tidying migration files failed: ' . $th->getMessage());
      return;
    }
  }

  /**
   * Latest executed migration on the default connection, 0 when there is none.
   *
   * @return int
   */
  private function executedVersion()
  {
    $CI = &get_instance();
    $CI->load->database();

    $table = $this->config->migrationTable;
    if (!$CI->db->table_exists($table)) {
      return 0;
    }

    $row = $CI->db->select('version')->from($table)->get()->row();

    return $row ? (int) $row->version : 0;
  }
}
