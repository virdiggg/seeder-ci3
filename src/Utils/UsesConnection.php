<?php

namespace Virdiggg\SeederCi3\Utils;

/**
 * Lets a migration run on another connection than the default one.
 * $this->db and $this->dbforge then belong to $this->conn.
 */
trait UsesConnection
{
  /**
   * Connection name in database.php. NULL is the default connection of CodeIgniter.
   *
   * @param string|null $conn
   */
  protected $conn = null;

  private $connDb;
  private $connForge;

  public function __get($var)
  {
    if ($this->conn !== null && in_array($var, ['db', 'dbforge'], true)) {
      if ($this->connDb === null) {
        $CI = &get_instance();
        $this->connDb = $CI->load->database($this->conn, true);
        $this->connForge = $CI->load->dbforge($this->connDb, true);
      }

      return $var === 'db' ? $this->connDb : $this->connForge;
    }

    return parent::__get($var);
  }
}
