<?php

namespace Virdiggg\SeederCi3\Templates;

use Virdiggg\SeederCi3\Utils\Env;

class ModelTemplate
{
    private $env;

    /**
     * CodeIgniter "dbdriver" of the connection.
     *
     * @var string
     */
    private $driver;

    /**
     * SQL dialect used by the hand written queries:
     * postgre, mysql, sqlite, sqlsrv, oracle or generic.
     *
     * @var string
     */
    private $dialect;

    public function __construct($driver = 'mysqli')
    {
        $this->env = new Env();
        $this->driver = $driver;
        $this->dialect = self::dialectOf($driver);
    }

    /**
     * Map a CodeIgniter dbdriver (or a dialect name) to the dialect of its hand written queries.
     * "pdo" is Oracle in this project, the same as for the datatables query.
     * Anything else gets the portable version that only uses the query builder.
     *
     * @param string $driver
     *
     * @return string
     */
    public static function dialectOf($driver)
    {
        switch (strtolower(trim($driver))) {
            case 'postgre':
            case 'pgasync':
            case 'postgres':
            case 'postgresql':
                return 'postgre';
            case 'mysqli':
            case 'mysql':
            case 'mariadb':
                return 'mysql';
            case 'sqlite3':
            case 'sqlite':
                return 'sqlite';
            case 'sqlsrv':
            case 'mssql':
            case 'sqlserver':
                return 'sqlsrv';
            case 'pdo':
            case 'oci8':
            case 'oracle':
                return 'oracle';
            default:
                return 'generic';
        }
    }

    /**
     * Parse input as printable string for model file.
     *
     * @param string $name
     * @param array  $param
     * @param array  $constructors List of additional function to be called in constructor.
     *
     * @return string
     */
    public function template($name, $param = [], $constructors = [])
    {
        $conn = 'default';
        $withResources = $withSoftDelete = FALSE;
        if (count($param) > 0) {
            if (isset($param['r']) && $param['r']) {
                $withResources = TRUE;
            }
            if (isset($param['soft-delete']) && $param['soft-delete']) {
                $withSoftDelete = TRUE;
            }
            if (isset($param['db'])) {
                $conn = $param['db'];
            }
        }

        // $this->dialect may have been set by hand, so normalise it again.
        $dialect = self::dialectOf($this->dialect);

        // Existing behaviour, kept as it was: these follow the driver name.
        $isPostgre = $dialect === 'postgre';
        $isPdo = $this->driver === 'pdo';
        $isSqlsrv = $this->driver === 'sqlsrv';

        // Properties after the primary key.
        $properties = [];
        if ($withResources) {
            $properties[] = self::PROP_EXCEPTIONS;
            if (in_array($dialect, ['postgre', 'mysql', 'sqlite'])) {
                $properties[] = self::PROP_UNIQUE_KEYS;
            }
        }
        if ($withSoftDelete) {
            $properties[] = self::PROP_SOFT_DELETE;
        }

        // Methods, in the order they appear in the file.
        $methods = [self::GET, self::FIND];
        $methods[] = $isPostgre ? self::CREATE_POSTGRE : self::CREATE;
        $methods[] = $isPostgre ? self::UPDATE_POSTGRE : self::UPDATE;
        $methods[] = self::DESTROY;

        if ($withResources) {
            $methods[] = $this->dialectConstant('INSERT_IF_NOT_EXISTS', $dialect);
            $methods[] = $this->dialectConstant('STORE_OR_UPDATE', $dialect);
            $methods[] = self::BUILD_MATCH;
            $methods[] = self::QUOTE;
            $methods[] = $this->dialectConstant('MATCH_ROW', $dialect);
            if (!$isPostgre) {
                $methods[] = self::PIN_ROW;
            }
            $methods[] = self::INSERT_BATCH;
            if ($isPdo) {
                $methods[] = self::PDO_PROCEDURES;
            }
        }

        $methods[] = self::DATATABLES;
        $methods[] = self::PARSE;
        $methods[] = ($isPdo || $isSqlsrv)
            ? ($isPdo ? self::QUERY_DATATABLES_PDO : self::QUERY_DATATABLES_SQLSRV)
            : self::QUERY_DATATABLES;
        $methods[] = self::TOTAL_RECORDS;

        if ($withSoftDelete) {
            $methods[] = self::TOGGLE_SOFT_DELETE;
            $methods[] = self::SOFT_DELETE;
            $methods[] = self::SOFT_DELETE_SQL;
        }

        $constructorsCode = [];
        foreach ($constructors as $constructor) {
            $constructorsCode[] = '        ' . $constructor;
        }

        $parseNumber = '            $start++;' . PHP_EOL . '            $r->no = $start;';
        if ($isPdo) {
            $parseNumber = '            $r->no = $r->RNUM;';
        } elseif ($isSqlsrv) {
            $parseNumber = '            $r->no = $r->rownum;';
        }

        $upsertSyntax = [
            'postgre' => 'INSERT ... ON CONFLICT DO UPDATE',
            'mysql' => 'INSERT ... ON DUPLICATE KEY UPDATE',
            'sqlite' => 'INSERT ... ON CONFLICT DO UPDATE',
        ];

        $template = str_replace('@@METHODS@@', implode(PHP_EOL . PHP_EOL, $methods), self::TEMPLATE);

        return $this->render($template, [
            'CLASS_NAME' => $name,
            'TABLE' => strtolower($name),
            'CONN' => $conn,
            'PDO_PROPERTY' => $isPdo ? PHP_EOL . self::PROP_PDO : '',
            'PROPERTIES' => count($properties) > 0 ? PHP_EOL . implode(PHP_EOL . PHP_EOL, $properties) : '',
            'CONSTRUCTORS' => implode(PHP_EOL, $constructorsCode),
            'RAW_SOFT_DELETE' => $withSoftDelete
                ? self::RAW_SOFT_DELETE
                : '        // If you are using soft delete, pass the condition here.' . PHP_EOL
                    . '        // $where[] = "(is_deleted = 0 AND deleted_by IS NULL)"',
            'SOFT_DELETE_CLEAN' => $withSoftDelete ? '        $this->softDelete("clean");' : '',
            'SOFT_DELETE_NOTE' => $withSoftDelete
                ? '     * Soft deleted rows do not count: they are ignored the same way get() ignores them.' . PHP_EOL . '     *'
                : '',
            'SOFT_DELETE_MATCH' => $withSoftDelete ? self::SOFT_DELETE_MATCH : '',
            'ON_CONFLICT' => $withSoftDelete ? self::ON_CONFLICT_SOFT_DELETE : self::ON_CONFLICT,
            'RESTORE' => $withSoftDelete ? self::RESTORE : '',
            'FROM_DUAL' => in_array($dialect, ['mysql', 'oracle']) ? ' FROM DUAL' : '',
            // Oracle stores an empty string as NULL, "= ''" never matches there.
            'IS_NULL_P' => $dialect === 'oracle' ? '(is_null($p) || $p === "")' : 'is_null($p)',
            'IS_NULL_NEW' => $dialect === 'oracle' ? '(is_null($new) || $new === "")' : 'is_null($new)',
            'EMPTY_STRING_NOTE' => $dialect === 'oracle' ? ' (and an empty string, Oracle stores it as NULL)' : '',
            'UPSERT_SYNTAX' => isset($upsertSyntax[$dialect]) ? $upsertSyntax[$dialect] : '',
            'UPSERT_RESTORE_NOTE' => $withSoftDelete
                ? '     * A soft deleted row with the same key is restored.' . PHP_EOL . '     *'
                : '',
            'PARSE_NUMBER' => $parseNumber,
            'FIRST_KEY' => $this->env->belowPHP7()
                ? '    //         $var = array_keys($p)[0];'
                : '    //         $var = array_key_first($p);',
        ]);
    }

    /**
     * Pick the snippet of a dialect, e.g. STORE_OR_UPDATE_POSTGRE.
     * Dialects that share one snippet use the "_DEFAULT" one, and the portable
     * "_GENERIC" one is the last resort, so there is always a snippet.
     *
     * @param string $base
     * @param string $dialect
     *
     * @return string
     */
    private function dialectConstant($base, $dialect)
    {
        foreach ([strtoupper($dialect), 'DEFAULT', 'GENERIC'] as $suffix) {
            $name = __CLASS__ . '::' . $base . '_' . $suffix;
            if (defined($name)) {
                return constant($name);
            }
        }

        throw new \LogicException('No snippet for ' . $base);
    }

    /**
     * Replace @@PLACEHOLDER@@ in the template.
     * A placeholder alone on its line takes the whole line with it when the value is empty.
     *
     * @param string $template
     * @param array  $values
     *
     * @return string
     */
    private function render($template, array $values)
    {
        foreach ($values as $key => $value) {
            if ($value === '') {
                $template = preg_replace('/^@@' . $key . '@@\R/m', '', $template);
                $template = preg_replace('/^@@' . $key . '@@$/m', '', $template);
            }

            $template = str_replace('@@' . $key . '@@', $value, $template);
        }

        return $template;
    }

    const TEMPLATE = <<<'PHP'
<?php defined('BASEPATH') OR exit('No direct script access allowed');

class M_@@CLASS_NAME@@ extends CI_Model {
    /**
     * Default table name.
     *
     * @param string $table
     */
    protected $_table = "@@TABLE@@";

    /**
     * DB Connection name.
     *
     * @param string $conn
     */
    protected $conn = "@@CONN@@";

    /**
     * DB Connection.
     *
     * @param object $_database
     */
    protected $_database;
@@PDO_PROPERTY@@

    /**
     * Primary key.
     *
     * @param string $primary
     */
    protected $primary = "id";
@@PROPERTIES@@

    public function __construct() {
        parent::__construct();
        // DB Connection, you can use your own db setting name
        $this->_database = $this->load->database($this->conn, TRUE);
@@CONSTRUCTORS@@
    }

@@METHODS@@

}
PHP;

    const PROP_PDO = <<<'PHP'
    /**
     * Another DB Connection.
     *
     * @param object $ob
     */
    // protected $ob;
PHP;

    const PROP_EXCEPTIONS = <<<'PHP'
    /**
     * Column exceptions when running insert where not exists query.
     *
     * @param array $exceptions
     */
    protected $exceptions = ["created_by", "created_at", "updated_by", "updated_at", "password"];
PHP;

    const PROP_UNIQUE_KEYS = <<<'PHP'
    /**
     * Columns of a unique index, used by storeOrUpdate().
     * When it is not empty, storeOrUpdate() does an atomic upsert on that index
     * (@@UPSERT_SYNTAX@@) and ignores $conditions.
     * Leave it empty to find the row with $conditions instead, which needs no index.
     *
     * @param array $uniqueKeys
     */
    protected $uniqueKeys = [];
PHP;

    const PROP_SOFT_DELETE = <<<'PHP'
    /**
     * State if Soft Delete is used or not. Parameter should be TRUE or FALSE.
     *
     * @param bool $softDelete
     */
    protected $softDelete = FALSE;

    /**
     * Soft Delete field names.
     *
     * @param array $softDeleteParams
     */
    protected $softDeleteParams = ["deleted_by", "deleted_at"];
PHP;

    const GET = <<<'PHP'
    /**
     * Get all data from database.
     *
     * @return array
     */
    public function get() {
        $this->_database->select();
        $this->_database->from($this->_table);
@@SOFT_DELETE_CLEAN@@
        $query = $this->_database->get();
        $result = $query->result();

        if (!$result) {
            return [];
        }
        // Free up memory
        $query->free_result();

        return $result;
    }
PHP;

    const FIND = <<<'PHP'
    /**
     * Find data based on $id.
     *
     * @param string $id
     *
     * @return object|null
     */
    public function find($id) {
        $this->_database->select();
        $this->_database->from($this->_table);
        $this->_database->where($this->primary, $id);
        return $this->_database->get()->row();
    }
PHP;

    const CREATE = <<<'PHP'
    /**
     * Insert data to database.
     *
     * @param array $param
     *
     * @return object
     */
    public function create($param) {
        $this->_database->insert($this->_table, $param);
        return $this->find($this->_database->insert_id());
    }
PHP;

    const CREATE_POSTGRE = <<<'PHP'
    /**
     * Insert data to database.
     *
     * @param array $param
     *
     * @return object
     */
    public function create($param) {
        $var = $val = [];
        foreach ($param as $key => $p) {
            $var[] = '"' . $key . '"';
            $val[] = !is_null($p) ? $this->_database->escape($p) : "NULL";
        }

        $query = "INSERT INTO \"{$this->_table}\" (" . join(', ', $var) . ") VALUES (" . join(', ', $val) . ") RETURNING *;";
        unset($var, $val);
        return $this->_database->query($query)->row();
    }
PHP;

    const UPDATE = <<<'PHP'
    /**
     * Update data to database based on $id.
     *
     * @param string|int $id
     * @param array      $param
     *
     * @return object|null
     */
    public function update($id, $param) {
        $this->_database->where($this->primary, $id);
        $this->_database->update($this->_table, $param);
        $result = (bool) $this->_database->affected_rows();
        if (!$result) {
            return $result;
        }
        return $this->find($id);
    }
PHP;

    const UPDATE_POSTGRE = <<<'PHP'
    /**
     * Update data to database based on $id.
     *
     * @param string|int $id
     * @param array      $param
     *
     * @return object|null
     */
    public function update($id, $param) {
        if (count($param) === 0) {
            return null;
        }

        $values = [];
        foreach ($param as $key => $p) {
            $val = !is_null($p) ? $this->_database->escape($p) : "NULL";
            $values[] = '"' . $key . '" = ' . $val;
        }

        $set = join(", ", $values);

        $tmpWhere = [];
        $tmpWhere[] = "\"{$this->primary}\" = " . $this->_database->escape($id);
        // More conditions here

        $where = "WHERE " . join(" AND ", $tmpWhere);
        $query = "UPDATE \"{$this->_table}\" SET $set $where RETURNING *;";
        unset($tmpWhere, $values, $where);
        return $this->_database->query($query)->row();
    }
PHP;

    const DESTROY = <<<'PHP'
    /**
     * Delete data from database based on $id.
     *
     * @param string|int $id
     *
     * @return bool
     */
    public function destroy($id) {
        $this->_database->where($this->primary, $id)->delete($this->_table);
        return (bool) $this->_database->affected_rows();
    }
PHP;

    /**
     * insertIfNotExists() for MySQL, SQLite, SQL Server and Oracle:
     * one INSERT ... SELECT ... WHERE NOT EXISTS, then the row is read back.
     * FROM DUAL is only there for MySQL and Oracle.
     */
    const INSERT_IF_NOT_EXISTS_DEFAULT = <<<'PHP'
    /**
     * Insert data to database only if no row matches, in one query.
     * The row is returned either way.
     *
     * The row is looked for like storeOrUpdate() does: with $conditions,
     * or with every field in $param except the ones in $this->exceptions.
     * Put datetime format, encrypted, hashed and json fields in $this->exceptions,
     * they can not be compared (PostgreSQL json has no equality operator).
     *
@@SOFT_DELETE_NOTE@@
     * @param array $param
     * @param array $conditions
     * @param bool  $inserted   Set to TRUE if the row was inserted now, FALSE if it was already there.
     *
     * @return object|null
     */
    public function insertIfNotExists($param, $conditions = [], &$inserted = null) {
        list($columns, $values, , $where, $after) = $this->buildMatch($param, $conditions);
        $table = $this->_database->escape_identifiers($this->_table);

        // The row is only inserted when nothing matches.
        $result = $this->_database->query(
            "INSERT INTO $table (" . join(", ", $columns) . ") "
            . "SELECT " . join(", ", $values) . "@@FROM_DUAL@@ "
            . "WHERE NOT EXISTS (SELECT 1 FROM $table WHERE " . join(" AND ", $where) . ")"
        );
        if ($result === FALSE) {
            // db_debug is off and the query failed, CodeIgniter has already reported it.
            $inserted = FALSE;
            return null;
        }
        $inserted = $this->_database->affected_rows() > 0;

        return $this->matchRow($inserted ? $after : $where);
    }
PHP;

    /**
     * insertIfNotExists() for PostgreSQL: one query that inserts and reads the row.
     */
    const INSERT_IF_NOT_EXISTS_POSTGRE = <<<'PHP'
    /**
     * Insert data to database only if no row matches, in one query.
     * The row is returned either way.
     *
     * The row is looked for like storeOrUpdate() does: with $conditions,
     * or with every field in $param except the ones in $this->exceptions.
     * Put datetime format, encrypted, hashed and json fields in $this->exceptions,
     * they can not be compared (PostgreSQL json has no equality operator).
     *
@@SOFT_DELETE_NOTE@@
     * @param array $param
     * @param array $conditions
     * @param bool  $inserted   Set to TRUE if the row was inserted now, FALSE if it was already there.
     *
     * @return object|null
     */
    public function insertIfNotExists($param, $conditions = [], &$inserted = null) {
        list($columns, $values, , $where) = $this->buildMatch($param, $conditions);
        $table = $this->_database->escape_identifiers($this->_table);
        $primary = $this->_database->escape_identifiers($this->primary);
        $whereStr = join(" AND ", $where);
@@ON_CONFLICT@@

        // Insert when nothing matches, and read the row back either way.
        $query = "WITH inserted AS ("
            . "INSERT INTO $table (" . join(", ", $columns) . ") "
            . "SELECT " . join(", ", $values) . " "
            . "WHERE NOT EXISTS (SELECT 1 FROM $table WHERE $whereStr)$onConflict "
            . "RETURNING *"
            . "), existing AS ("
            . "SELECT * FROM $table WHERE $whereStr AND NOT EXISTS (SELECT 1 FROM inserted) ORDER BY $primary DESC LIMIT 1"
            . ") "
            . "SELECT *, 1 AS ci_inserted FROM inserted UNION ALL SELECT *, 0 FROM existing";
        $row = $this->_database->query($query)->row();

        if (!$row) {
            // Another request inserted the same row after our check, it is there now.
            $inserted = FALSE;
            return $this->matchRow($where);
        }

        $inserted = (int) $row->ci_inserted === 1;
        unset($row->ci_inserted);
        return $row;
    }
PHP;

    const ON_CONFLICT = <<<'PHP'
        // Skip the insert when a concurrent request inserted the same row after our check.
        $onConflict = " ON CONFLICT DO NOTHING";
PHP;

    const ON_CONFLICT_SOFT_DELETE = <<<'PHP'
        // A conflict can be a soft deleted row, that must fail loudly instead of being skipped.
        // Only skip it when Soft Delete is off.
        $onConflict = $this->softDelete ? "" : " ON CONFLICT DO NOTHING";
PHP;

    /**
     * storeOrUpdate() for PostgreSQL: one query with writeable CTEs.
     */
    const STORE_OR_UPDATE_POSTGRE = <<<'PHP'
    /**
     * Insert data to database if not exists, then select the row.
     * Update data if exists, then select the row.
     * Everything is done in one query.
     *
     * By default the row is looked for with $conditions, or with every field
     * in $param except the ones in $this->exceptions. That needs no unique index.
     * If the latest matching row is the one to update, it is the only one updated.
     * If $this->uniqueKeys is set, an atomic upsert on that unique index is done instead.
     *
@@UPSERT_RESTORE_NOTE@@
@@SOFT_DELETE_NOTE@@
     * !IMPORTANT!
     * It's advisable to not pass anything in datetime format,
     * encrypted and hashed data in $conditions,
     * as you will most likely get unexpected results.
     * Make sure you put all the datetime format, encrypted, hashed and json fields
     * in $this->exceptions to avoid unexpected results.
     *
     * @param array $param
     * @param array $conditions
     *
     * @return object|null
     */
    public function storeOrUpdate($param, $conditions = []) {
        list($columns, $values, $set, $where) = $this->buildMatch($param, $conditions);
        $table = $this->_database->escape_identifiers($this->_table);
        $primary = $this->_database->escape_identifiers($this->primary);
        $whereStr = join(" AND ", $where);
@@ON_CONFLICT@@

        if (count($this->uniqueKeys) > 0) {
            // Atomic upsert on the unique index, $conditions is not used.
            $keys = array_map([$this, "quote"], $this->uniqueKeys);
            foreach ($this->uniqueKeys as $key) {
                if (!array_key_exists($key, $param)) {
                    throw new InvalidArgumentException("Missing unique key field: $key");
                }
            }

            $update = [];
            foreach ($columns as $column) {
                if (!in_array($column, $keys)) {
                    $update[] = "$column = EXCLUDED.$column";
                }
            }
@@RESTORE@@
            if (count($update) === 0) {
                $update[] = "{$keys[0]} = EXCLUDED.{$keys[0]}";
            }

            $query = "INSERT INTO $table (" . join(", ", $columns) . ") VALUES (" . join(", ", $values) . ") "
                . "ON CONFLICT (" . join(", ", $keys) . ") DO UPDATE SET " . join(", ", $update) . " RETURNING *";
            return $this->_database->query($query)->row();
        }

        // Update the latest matching row, or insert when there is none.
        $query = "WITH checking AS (SELECT $primary FROM $table WHERE $whereStr ORDER BY $primary DESC LIMIT 1), "
            . "updated AS (UPDATE $table SET " . join(", ", $set) . " WHERE $primary IN (SELECT $primary FROM checking) RETURNING *), "
            . "inserted AS (INSERT INTO $table (" . join(", ", $columns) . ") SELECT " . join(", ", $values)
            . " WHERE NOT EXISTS (SELECT 1 FROM checking)$onConflict RETURNING *) "
            . "SELECT * FROM updated UNION ALL SELECT * FROM inserted";

        // If a concurrent request inserted the row meanwhile, the INSERT above does nothing,
        // the second run then finds that row and updates it.
        for ($try = 0; $try < 2; $try++) {
            $row = $this->_database->query($query)->row();
            if ($row) {
                return $row;
            }
        }

        return null;
    }
PHP;

    const RAW_SOFT_DELETE = <<<'PHP'
        // Soft deleted rows are left out when $this->softDelete is TRUE.
        $trashed = $this->softDeleteSql("clean");
        if ($trashed !== "") {
            $where[] = $trashed;
        }
PHP;

    const RESTORE = <<<'PHP'
            if ($this->softDelete) {
                // Storing a soft deleted row brings it back.
                foreach ($this->softDeleteParams as $p) {
                    $column = $this->quote($p);
                    if (!in_array($column, $columns)) {
                        $update[] = "$column = NULL";
                    }
                }
            }
PHP;

    /**
     * storeOrUpdate() for MySQL: no MERGE, so a guarded INSERT first, then an UPDATE if it inserted nothing.
     */
    const STORE_OR_UPDATE_MYSQL = <<<'PHP'
    /**
     * Insert data to database if not exists, then select the row.
     * Update data if exists, then select the row.
     *
     * By default the row is looked for with $conditions, or with every field
     * in $param except the ones in $this->exceptions. That needs no unique index.
     * It takes a guarded INSERT and, if that inserted nothing, an UPDATE of the latest
     * matching row, inside a transaction.
     * Two requests writing the same NEW row at the same moment can deadlock in this mode,
     * the loser is rolled back and gets null. Set $this->uniqueKeys for rows written concurrently.
     * If $this->uniqueKeys is set, an atomic upsert on that unique index is done instead.
     *
@@UPSERT_RESTORE_NOTE@@
@@SOFT_DELETE_NOTE@@
     * !IMPORTANT!
     * It's advisable to not pass anything in datetime format,
     * encrypted and hashed data in $conditions,
     * as you will most likely get unexpected results.
     * Make sure you put all the datetime format, encrypted, hashed and json fields
     * in $this->exceptions to avoid unexpected results.
     *
     * @param array $param
     * @param array $conditions
     *
     * @return object|null
     */
    public function storeOrUpdate($param, $conditions = []) {
        list($columns, $values, $set, $where, $after) = $this->buildMatch($param, $conditions);
        $table = $this->_database->escape_identifiers($this->_table);
        $primary = $this->_database->escape_identifiers($this->primary);

        if (count($this->uniqueKeys) > 0) {
            // Atomic upsert on the unique index, $conditions is not used.
            $keys = array_map([$this, "quote"], $this->uniqueKeys);
            $find = [];
            foreach ($this->uniqueKeys as $key) {
                if (!array_key_exists($key, $param)) {
                    throw new InvalidArgumentException("Missing unique key field: $key");
                }
                $find[] = $this->quote($key) . " = " . $this->_database->escape($param[$key]);
            }

            $update = [];
            foreach ($columns as $column) {
                if (!in_array($column, $keys)) {
                    $update[] = "$column = VALUES($column)";
                }
            }
@@RESTORE@@
            if (count($update) === 0) {
                $update[] = "{$keys[0]} = {$keys[0]}";
            }

            $this->_database->query(
                "INSERT INTO $table (" . join(", ", $columns) . ") VALUES (" . join(", ", $values) . ") "
                . "ON DUPLICATE KEY UPDATE " . join(", ", $update)
            );
            return $this->matchRow($find);
        }

        $after = $this->pinRow($where, $after);
        $this->_database->trans_start();
        $result = $this->_database->query(
            "INSERT INTO $table (" . join(", ", $columns) . ") "
            . "SELECT " . join(", ", $values) . "@@FROM_DUAL@@ "
            . "WHERE NOT EXISTS (SELECT 1 FROM $table WHERE " . join(" AND ", $where) . ")"
        );
        if ($result !== FALSE && $this->_database->affected_rows() === 0) {
            $this->_database->query(
                "UPDATE $table SET " . join(", ", $set) . " WHERE " . join(" AND ", $where) . " ORDER BY $primary DESC LIMIT 1"
            );
        }
        if (!$this->_database->trans_complete()) {
            // Rolled back, for example by a deadlock with a request writing the same new row.
            return null;
        }

        return $this->matchRow($after);
    }
PHP;

    /**
     * storeOrUpdate() for SQLite: same idea as MySQL, with a sub query because UPDATE has no LIMIT.
     */
    const STORE_OR_UPDATE_SQLITE = <<<'PHP'
    /**
     * Insert data to database if not exists, then select the row.
     * Update data if exists, then select the row.
     *
     * By default the row is looked for with $conditions, or with every field
     * in $param except the ones in $this->exceptions. That needs no unique index.
     * It takes a guarded INSERT and, if that inserted nothing, an UPDATE of the latest
     * matching row, inside a transaction.
     * Two requests writing the same NEW row at the same moment can deadlock in this mode,
     * the loser is rolled back and gets null. Set $this->uniqueKeys for rows written concurrently.
     * If $this->uniqueKeys is set, an atomic upsert on that unique index is done instead
     * (SQLite 3.24 or newer).
     *
@@UPSERT_RESTORE_NOTE@@
@@SOFT_DELETE_NOTE@@
     * !IMPORTANT!
     * It's advisable to not pass anything in datetime format,
     * encrypted and hashed data in $conditions,
     * as you will most likely get unexpected results.
     * Make sure you put all the datetime format, encrypted, hashed and json fields
     * in $this->exceptions to avoid unexpected results.
     *
     * @param array $param
     * @param array $conditions
     *
     * @return object|null
     */
    public function storeOrUpdate($param, $conditions = []) {
        list($columns, $values, $set, $where, $after) = $this->buildMatch($param, $conditions);
        $table = $this->_database->escape_identifiers($this->_table);
        $primary = $this->_database->escape_identifiers($this->primary);

        if (count($this->uniqueKeys) > 0) {
            // Atomic upsert on the unique index, $conditions is not used.
            $keys = array_map([$this, "quote"], $this->uniqueKeys);
            $find = [];
            foreach ($this->uniqueKeys as $key) {
                if (!array_key_exists($key, $param)) {
                    throw new InvalidArgumentException("Missing unique key field: $key");
                }
                $find[] = $this->quote($key) . " = " . $this->_database->escape($param[$key]);
            }

            $update = [];
            foreach ($columns as $column) {
                if (!in_array($column, $keys)) {
                    $update[] = "$column = EXCLUDED.$column";
                }
            }
@@RESTORE@@
            if (count($update) === 0) {
                $update[] = "{$keys[0]} = EXCLUDED.{$keys[0]}";
            }

            $this->_database->query(
                "INSERT INTO $table (" . join(", ", $columns) . ") VALUES (" . join(", ", $values) . ") "
                . "ON CONFLICT (" . join(", ", $keys) . ") DO UPDATE SET " . join(", ", $update)
            );
            return $this->matchRow($find);
        }

        $after = $this->pinRow($where, $after);
        $this->_database->trans_start();
        $result = $this->_database->query(
            "INSERT INTO $table (" . join(", ", $columns) . ") "
            . "SELECT " . join(", ", $values) . "@@FROM_DUAL@@ "
            . "WHERE NOT EXISTS (SELECT 1 FROM $table WHERE " . join(" AND ", $where) . ")"
        );
        if ($result !== FALSE && $this->_database->affected_rows() === 0) {
            $this->_database->query(
                "UPDATE $table SET " . join(", ", $set) . " WHERE $primary = "
                . "(SELECT $primary FROM $table WHERE " . join(" AND ", $where) . " ORDER BY $primary DESC LIMIT 1)"
            );
        }
        if (!$this->_database->trans_complete()) {
            // Rolled back, for example by a deadlock with a request writing the same new row.
            return null;
        }

        return $this->matchRow($after);
    }
PHP;

    /**
     * storeOrUpdate() for Oracle: one MERGE.
     * The "USING" row also carries the primary key of the latest matching row,
     * so only that row is updated, and nothing matches (so it is inserted) when there is none.
     */
    const STORE_OR_UPDATE_ORACLE = <<<'PHP'
    /**
     * Insert data to database if not exists, then select the row.
     * Update data if exists, then select the row.
     * The write is one MERGE query.
     *
     * The row is looked for with $conditions, or with every field in $param
     * except the ones in $this->exceptions. That needs no unique index.
     * If the latest matching row is the one to update, it is the only one updated.
     *
@@SOFT_DELETE_NOTE@@
     * !IMPORTANT!
     * It's advisable to not pass anything in datetime format,
     * encrypted and hashed data in $conditions,
     * as you will most likely get unexpected results.
     * Make sure you put all the datetime format, encrypted, hashed and json fields
     * in $this->exceptions to avoid unexpected results.
     *
     * @param array $param
     * @param array $conditions
     *
     * @return object|null
     */
    public function storeOrUpdate($param, $conditions = []) {
        list($columns, $values, , $where, $after) = $this->buildMatch($param, $conditions);
        $table = $this->_database->escape_identifiers($this->_table);
        $primary = $this->_database->escape_identifiers($this->primary);
        $match = $this->quote("ci_match");
        $after = $this->pinRow($where, $after);

        // The values are not selected in USING: an untyped NULL there breaks date columns.
        $update = [];
        foreach ($columns as $i => $column) {
            // MERGE can not update a column used in its ON clause.
            if ($column !== $primary) {
                $update[] = "tgt.$column = " . $values[$i];
            }
        }
        $matched = count($update) > 0 ? "WHEN MATCHED THEN UPDATE SET " . join(", ", $update) . " " : "";

        $this->_database->query(
            "MERGE INTO $table tgt "
            . "USING (SELECT (SELECT $primary FROM (SELECT $primary FROM $table WHERE " . join(" AND ", $where) . " ORDER BY $primary DESC) WHERE ROWNUM = 1) AS $match "
            . "FROM DUAL) src "
            . "ON (tgt.$primary = src.$match) "
            . $matched
            . "WHEN NOT MATCHED THEN INSERT (" . join(", ", $columns) . ") VALUES (" . join(", ", $values) . ")"
        );

        return $this->matchRow($after);
    }
PHP;

    /**
     * storeOrUpdate() for SQL Server 2008 or newer: one MERGE.
     * Same idea as Oracle. A MERGE statement must end with a semicolon.
     */
    const STORE_OR_UPDATE_SQLSRV = <<<'PHP'
    /**
     * Insert data to database if not exists, then select the row.
     * Update data if exists, then select the row.
     * The write is one MERGE query.
     *
     * The row is looked for with $conditions, or with every field in $param
     * except the ones in $this->exceptions. That needs no unique index.
     * If the latest matching row is the one to update, it is the only one updated.
     *
@@SOFT_DELETE_NOTE@@
     * !IMPORTANT!
     * It's advisable to not pass anything in datetime format,
     * encrypted and hashed data in $conditions,
     * as you will most likely get unexpected results.
     * Make sure you put all the datetime format, encrypted, hashed and json fields
     * in $this->exceptions to avoid unexpected results.
     *
     * @param array $param
     * @param array $conditions
     *
     * @return object|null
     */
    public function storeOrUpdate($param, $conditions = []) {
        list($columns, $values, , $where, $after) = $this->buildMatch($param, $conditions);
        $table = $this->_database->escape_identifiers($this->_table);
        $primary = $this->_database->escape_identifiers($this->primary);
        $match = $this->quote("ci_match");
        $after = $this->pinRow($where, $after);

        // The values are not selected in USING: an untyped NULL there breaks date columns.
        $update = [];
        foreach ($columns as $i => $column) {
            // The primary key is usually an identity column, it can not be updated.
            if ($column !== $primary) {
                $update[] = "tgt.$column = " . $values[$i];
            }
        }
        $matched = count($update) > 0 ? "WHEN MATCHED THEN UPDATE SET " . join(", ", $update) . " " : "";

        // HOLDLOCK makes MERGE safe against a concurrent request inserting the same row.
        $this->_database->query(
            "MERGE INTO $table WITH (HOLDLOCK) AS tgt "
            . "USING (SELECT (SELECT TOP 1 $primary FROM $table WHERE " . join(" AND ", $where) . " ORDER BY $primary DESC) AS $match) AS src "
            . "ON tgt.$primary = src.$match "
            . $matched
            . "WHEN NOT MATCHED THEN INSERT (" . join(", ", $columns) . ") VALUES (" . join(", ", $values) . ");"
        );

        return $this->matchRow($after);
    }
PHP;

    /**
     * storeOrUpdate() for drivers without a dialect: look the row up, then insert or update.
     */
    const STORE_OR_UPDATE_GENERIC = <<<'PHP'
    /**
     * Insert data to database if not exists, then select the row.
     * Update data if exists, then select the row.
     *
     * There is no dialect for this driver, so this looks the row up and then
     * inserts or updates it, inside a transaction. That is not atomic.
     * The row is looked for with $conditions, or with every field in $param
     * except the ones in $this->exceptions.
     *
@@SOFT_DELETE_NOTE@@
     * @param array $param
     * @param array $conditions
     *
     * @return object|null
     */
    public function storeOrUpdate($param, $conditions = []) {
        list(, , , $where, $after) = $this->buildMatch($param, $conditions);

        $after = $this->pinRow($where, $after);
        $this->_database->trans_start();
        $existing = $this->matchRow($where);
        if ($existing) {
            $this->_database->where($this->primary, $existing->{$this->primary})->update($this->_table, $param);
        } else {
            $this->_database->insert($this->_table, $param);
        }
        $this->_database->trans_complete();

        return $this->matchRow($after);
    }
PHP;

    /**
     * insertIfNotExists() for drivers without a dialect: look the row up, then insert.
     */
    const INSERT_IF_NOT_EXISTS_GENERIC = <<<'PHP'
    /**
     * Insert data to database only if no row matches.
     * The row is returned either way.
     *
     * There is no dialect for this driver, so this looks the row up and then
     * inserts it. That is not atomic.
     *
@@SOFT_DELETE_NOTE@@
     * @param array $param
     * @param array $conditions
     * @param bool  $inserted   Set to TRUE if the row was inserted now, FALSE if it was already there.
     *
     * @return object|null
     */
    public function insertIfNotExists($param, $conditions = [], &$inserted = null) {
        list(, , , $where, $after) = $this->buildMatch($param, $conditions);

        $existing = $this->matchRow($where);
        $inserted = !$existing;
        if ($existing) {
            return $existing;
        }

        $this->_database->insert($this->_table, $param);
        return $this->matchRow($after);
    }
PHP;

    const BUILD_MATCH = <<<'PHP'
    /**
     * Build the SQL pieces shared by insertIfNotExists() and storeOrUpdate().
     *
     * $conditions tells which row we are talking about. When it is empty, every
     * field in $param is used instead, except the ones in $this->exceptions.
     * A NULL value@@EMPTY_STRING_NOTE@@ is compared with IS NULL.
     *
     * @param array $param
     * @param array $conditions
     *
     * @throws InvalidArgumentException
     *
     * @return array [$columns, $values, $set, $where, $after]
     *               $where finds the row before it is written,
     *               $after finds the same row once $param is written.
     */
    protected function buildMatch($param, $conditions = []) {
        $columns = $values = $set = $where = $after = [];

        foreach ($param as $key => $p) {
            $column = $this->quote($key);
            $value = is_null($p) ? "NULL" : $this->_database->escape($p);
            $columns[] = $column;
            $values[] = $value;
            $set[] = "$column = $value";
        }

        $identity = count($conditions) > 0 ? $conditions : $param;
        foreach ($identity as $key => $p) {
            if (in_array($key, $this->exceptions)) {
                continue;
            }

            $column = $this->quote($key);
            $where[] = @@IS_NULL_P@@ ? "$column IS NULL" : "$column = " . $this->_database->escape($p);

            // $param may give the row a new value for that field.
            $new = array_key_exists($key, $param) ? $param[$key] : $p;
            $after[] = @@IS_NULL_NEW@@ ? "$column IS NULL" : "$column = " . $this->_database->escape($new);
        }

        if (count($where) === 0) {
            throw new InvalidArgumentException("Nothing is left to find the row with, pass \$conditions.");
        }

@@SOFT_DELETE_MATCH@@
        return [$columns, $values, $set, $where, $after];
    }
PHP;

    const SOFT_DELETE_MATCH = <<<'PHP'
        // Soft deleted rows do not count, the same way get() ignores them.
        $trashed = $this->softDeleteSql("clean");
        if ($trashed !== "") {
            $where[] = $after[] = $trashed;
        }

PHP;

    const QUOTE = <<<'PHP'
    /**
     * Quote a column name for the current connection.
     * Names are checked because they end up in hand written queries.
     *
     * @param string $name
     *
     * @throws InvalidArgumentException
     *
     * @return string
     */
    protected function quote($name) {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_$#]*$/', $name)) {
            throw new InvalidArgumentException("Invalid column name: $name");
        }

        return $this->_database->escape_identifiers($name);
    }
PHP;

    const MATCH_ROW_DEFAULT = <<<'PHP'
    /**
     * Latest row matching conditions made by buildMatch().
     *
     * @param array $where
     *
     * @return object|null
     */
    protected function matchRow($where) {
        $table = $this->_database->escape_identifiers($this->_table);
        $primary = $this->_database->escape_identifiers($this->primary);

        return $this->_database->query(
            "SELECT * FROM $table WHERE " . join(" AND ", $where) . " ORDER BY $primary DESC LIMIT 1"
        )->row();
    }
PHP;

    const MATCH_ROW_SQLSRV = <<<'PHP'
    /**
     * Latest row matching conditions made by buildMatch().
     *
     * @param array $where
     *
     * @return object|null
     */
    protected function matchRow($where) {
        $table = $this->_database->escape_identifiers($this->_table);
        $primary = $this->_database->escape_identifiers($this->primary);

        return $this->_database->query(
            "SELECT TOP 1 * FROM $table WHERE " . join(" AND ", $where) . " ORDER BY $primary DESC"
        )->row();
    }
PHP;

    const MATCH_ROW_ORACLE = <<<'PHP'
    /**
     * Latest row matching conditions made by buildMatch().
     *
     * @param array $where
     *
     * @return object|null
     */
    protected function matchRow($where) {
        $table = $this->_database->escape_identifiers($this->_table);
        $primary = $this->_database->escape_identifiers($this->primary);

        return $this->_database->query(
            "SELECT * FROM (SELECT * FROM $table WHERE " . join(" AND ", $where) . " ORDER BY $primary DESC) WHERE ROWNUM = 1"
        )->row();
    }
PHP;

    const MATCH_ROW_GENERIC = <<<'PHP'
    /**
     * Latest row matching conditions made by buildMatch().
     *
     * @param array $where
     *
     * @return object|null
     */
    protected function matchRow($where) {
        $this->_database->from($this->_table);
        foreach ($where as $condition) {
            $this->_database->where($condition, NULL, FALSE);
        }

        return $this->_database->order_by($this->primary, "DESC")->limit(1)->get()->row();
    }
PHP;

    /**
     * PostgreSQL does not need it, its RETURNING gives back the written row itself.
     */
    const PIN_ROW = <<<'PHP'
    /**
     * Conditions that find the row again once storeOrUpdate() has written it.
     *
     * When $param changes a field used to find the row, another row may already have
     * the new value, so the row is looked up by its primary key instead of by $after.
     *
     * @param array $where
     * @param array $after
     *
     * @return array
     */
    protected function pinRow($where, $after) {
        if ($where === $after) {
            return $after;
        }

        $row = $this->matchRow($where);
        return $row
            ? [$this->quote($this->primary) . " = " . $this->_database->escape($row->{$this->primary})]
            : $after;
    }
PHP;

    const INSERT_BATCH = <<<'PHP'
    /**
     * Batch insert data to database.
     *
     * @param array $param
     *
     * @return bool
     */
    public function insert($param) {
        // CodeIgniter 3 always run insert_batch even if you pass 0 array,
        // and it will throw error, so we need to check if $param is empty.
        if (count($param) === 0) {
            return TRUE;
        }
        $this->_database->insert_batch($this->_table, $param);
        return TRUE;
    }
PHP;

    const PDO_PROCEDURES = <<<'PHP'
    /**
     * Parse string procedures OB.
     *
     * Example:
     * $param = [
     *   ['string' => 'myname'],
     *   ['int' => '333'],
     *   ['string' => 'mynametwo'],
     *   ['string' => 'myaddress'],
     *   ['string' => '21-Nov-2023'],
     *   ['stringNullable' => null],
     *   'username',
     * ];
     * $procedure = $this->parseProsedur('GAI_Pros(null, ?, ?, ?, ?, ?, ?)', $param);
     * echo $procedure;
     *
     * @param string $procedure
     * @param array  $param
     *
     * @throws \Exception
     *
     * @return string|null
     */
    // public function parseProcedures($procedure, $param) {
    //     if (substr_count($procedure, '?') !== count($param)) {
    //         throw new Exception('Total $param is not equal to placeholder in $procedure!', 1);
    //     }

    //     // Replace ? in procedure string to %s because we're using vsprintf
    //     $procedure = str_replace('?', '%s', $procedure);

    //     $temp = [];
    //     if (count($param) === 0) {
    //         return null;
    //     }

    //     foreach ($param as $p) {
    //         // If $p is not an array, make it one
    //         if (!is_array($p)) {
    //             $p = ['string' => $p];
    //         }

    //         // Get its type data
@@FIRST_KEY@@

    //         switch ($var) {
    //             case 'string':
    //                 $temp[] = $this->_database->escape($p[$var]);
    //                 break;
    //             case 'int':
    //                 $temp[] = $p[$var];
    //                 break;
    //             case 'date':
    //                 $temp[] = "TO_DATE(".$this->_database->escape($p[$var]).", 'YYYY-MM-DD')";
    //                 break;
    //             case 'stringNullable':
    //                 $temp[] = empty($p[$var]) ? "NULL" : $this->_database->escape($p[$var]);
    //                 break;
    //             case 'intNullable':
    //                 $temp[] = empty($p[$var]) ? "NULL" : $p[$var];
    //                 break;
    //             case 'dateNullable':
    //                 $temp[] = empty($p[$var]) ? "NULL" : "TO_DATE(".$this->_database->escape($p[$var]).", 'YYYY-MM-DD')";
    //                 break;
    //             default:
    //                 $temp[] = $this->_database->escape($p[$var]);
    //                 break;
    //         }
    //     }

    //     return vsprintf($procedure, $temp);
    // }

    /**
     * Run procedures OB.
     *
     * @param array $procedures
     *
     * @return bool
     */
    // public function runProcedure($procedures) {
    //     if (count($procedures) === 0) {
    //         return true;
    //     }

    //     // We are going to run every procedures provided.
    //     $this->ob = $this->load->database('otherdb', TRUE);
    //     $result = $this->ob->query('BEGIN ' . join(';', $procedures) . '; END;');
    //     return $result ? true : false;
    // }
PHP;

    const DATATABLES = <<<'PHP'
    /**
     * Datatables.
     *
     * @param string|int  $length
     * @param string|int  $start
     * @param string|null $search
     *
     * @return array
     */
    public function datatables($length = 10, $start = 0, $search = NULL) {
        $result = $this->queryDatatables($length, $start, $search);
        $countResult = count($result);

        if ($countResult >= $length) {
            $resultNextPage = $this->queryDatatables($length, $start + $length, $search);
            $countResultNextPage = count($resultNextPage);
            if ($countResultNextPage >= $length) {
                $totalRecords = $start + (2 * $length);
            } else {
                $totalRecords = $start + $length + $countResultNextPage;
            }

            unset($resultNextPage, $countResultNextPage);
        } else {
            $totalRecords = $start + $countResult;
        }

        unset($countResult);
        return [
            'totalRecords' => $totalRecords,
            'data' => $result ? $this->parse($result, $start) : [],
        ];
    }
PHP;

    const PARSE = <<<'PHP'
    /**
     * Parse datatables.
     *
     * @param array      $length
     * @param string|int $start
     *
     * @return array
     */
    public function parse($result, $start = 0) {
        foreach ($result as $r) {
@@PARSE_NUMBER@@
            $r->actions = '';
        }

        return $result;
    }
PHP;

    const QUERY_DATATABLES = <<<'PHP'
    /**
     * Datatables.
     *
     * @param string|int  $length
     * @param string|int  $start
     * @param string|null $search
     *
     * @return array
     */
    public function queryDatatables($length = 10, $start = 0, $search = NULL) {
        $this->_database->select();
        $this->_database->from($this->_table);
@@SOFT_DELETE_CLEAN@@
        if (!empty($search)) {
            // Your LIKE query.
            // $search = strtolower($search);
            // $this->_database->group_start();
            //     $this->_database->like('LOWER(name)', $search);
            //     $this->_database->or_like('LOWER(phone)', $search);
            // $this->_database->group_end();
        }
        $this->_database->limit($length, $start);
        $query = $this->_database->get();
        $result = $query->result();

        // Free up memory
        $query->free_result();

        return $result;
    }
PHP;

    const QUERY_DATATABLES_PDO = <<<'PHP'
    /**
     * Datatables.
     *
     * @param string|int  $length
     * @param string|int  $start
     * @param string|null $search
     *
     * @return array
     */
    public function queryDatatables($length = 10, $start = 0, $search = NULL) {
        /**
         * Since CodeIgniter 3 default behavior when using LIMIT OFFSET in
         * SQL Server 2008 and old Oracle DB always break the query
         * when subquery exists in SELECT statement, we will use this workaround.
         * Example query which will not work:
         * $this->_database->select("*,
         *     (CASE WHEN is_active = 1 THEN 'Active' ELSE 'Inactive' END) AS status,
         *     COALESCE((SELECT COUNT(*) FROM details WHERE details.header_id = header.id), 0) AS count")
         *     ->from("header")->limit(10, 0)->get()->result();
         */

        // Please modify anything below this line according to your needs.
        $where = [];
@@RAW_SOFT_DELETE@@
        if (!empty($search)) {
            // Your LIKE query.
            // $search = $this->_database->escape_like_str(strtolower($search));
            // $q = [
            //     "LOWER(name) LIKE '%$search%' ESCAPE '!'",
            //     "LOWER(phone) LIKE '%$search%' ESCAPE '!'",
            // ];
            // if (count($q) > 0) {
            //     $where[] = "(" . join(" OR ", $q) . ")";
            // }
        }

        // WHERE statement only if $where is not empty
        $whereStr = count($where) > 0 ? "WHERE " . join(" AND ", $where) : "";
        $first = $start + 1; // Row numbers start at 1
        $last = $start + $length;

        // Define what you want to select here.
        $subq = "SELECT *
            FROM \"{$this->_table}\"
            $whereStr
            ORDER BY \"{$this->primary}\" ASC";

        // We will wrap your query here.
        // You can modify this according to your needs,
        // but we will use this as default.
        $finalQuery = "SELECT * FROM (
            SELECT INNERQ.*, ROWNUM RNUM FROM ($subq) INNERQ WHERE ROWNUM <= $last
        ) OUTERQ WHERE OUTERQ.RNUM >= $first ORDER BY OUTERQ.RNUM ASC";

        $query = $this->_database->query($finalQuery);
        $result = $query->result();

        // Free up memory
        $query->free_result();

        unset($where, $whereStr, $subq, $first, $last, $finalQuery);
        return $result;
    }
PHP;

    const QUERY_DATATABLES_SQLSRV = <<<'PHP'
    /**
     * Datatables.
     *
     * @param string|int  $length
     * @param string|int  $start
     * @param string|null $search
     *
     * @return array
     */
    public function queryDatatables($length = 10, $start = 0, $search = NULL) {
        /**
         * Since CodeIgniter 3 default behavior when using LIMIT OFFSET in
         * SQL Server 2008 and old Oracle DB always break the query
         * when subquery exists in SELECT statement, we will use this workaround.
         * Example query which will not work:
         * $this->_database->select("*,
         *     (CASE WHEN is_active = 1 THEN 'Active' ELSE 'Inactive' END) AS status,
         *     COALESCE((SELECT COUNT(*) FROM details WHERE details.header_id = header.id), 0) AS count")
         *     ->from("header")->limit(10, 0)->get()->result();
         */

        // Please modify anything below this line according to your needs.
        $where = [];
@@RAW_SOFT_DELETE@@
        if (!empty($search)) {
            // Your LIKE query.
            // $search = $this->_database->escape_like_str(strtolower($search));
            // $q = [
            //     "LOWER(CONVERT(VARCHAR(MAX), name)) LIKE '%$search%' ESCAPE '!'",
            //     "LOWER(CONVERT(VARCHAR(MAX), phone)) LIKE '%$search%' ESCAPE '!'",
            // ];
            // if (count($q) > 0) {
            //     $where[] = "(" . join(" OR ", $q) . ")";
            // }
        }

        // WHERE statement only if $where is not empty
        $whereStr = count($where) > 0 ? "WHERE " . join(" AND ", $where) : "";
        $first = $start + 1; // Row numbers start at 1
        $last = $start + $length;

        // Define what you want to select here.
        // You can use custom order for ROW_NUMBER () here. Example:
        // (ORDER BY \"{$this->primary}\" ASC, created_at DESC, code ASC)
        $subq = "SELECT *, ROW_NUMBER () OVER (ORDER BY \"{$this->primary}\" ASC) AS rownum
            FROM \"{$this->_table}\"
            $whereStr";

        // We will wrap your query here.
        // You can modify this according to your needs,
        // but we will use this as default.
        // SQL Server does not allow ORDER BY inside $subq, so the order is applied here.
        $finalQuery = "SELECT * FROM ($subq) INNERQ WHERE INNERQ.rownum BETWEEN $first AND $last ORDER BY INNERQ.rownum ASC";

        $query = $this->_database->query($finalQuery);
        $result = $query->result();

        // Free up memory
        $query->free_result();

        unset($where, $whereStr, $subq, $first, $last, $finalQuery);
        return $result;
    }
PHP;

    const TOTAL_RECORDS = <<<'PHP'
    /**
     * Total all records with filter.
     *
     * @return int
     */
    public function totalRecords() {
        $this->_database->select();
        $this->_database->from($this->_table);
@@SOFT_DELETE_CLEAN@@
        $result = $this->_database->count_all_results();
        return $result ? $result : 0;
    }
PHP;

    const TOGGLE_SOFT_DELETE = <<<'PHP'
    /**
     * Toggle soft delete
     *
     * @param string|int $id
     * @param string     $condition "restore" or "delete"
     *
     * @return bool
     */
    public function toggleSoftDelete($id, $condition = "restore") {
        $param = [];
        if ($condition === "restore") {
            // Define your own parameters here.
            foreach ($this->softDeleteParams as $p) {
                $param[$p] = NULL;
            }
        } else {
            // Define your own parameters here.
            foreach ($this->softDeleteParams as $p) {
                $param[$p] = $p === "deleted_at" ? date("Y-m-d H:i:s") : "admin";
            }
        }

        return $this->update($id, $param);
    }
PHP;

    const SOFT_DELETE = <<<'PHP'
    /**
     * Soft Delete parameters.
     *
     * @param string $switchParam
     *
     * @return void
     */
    public function softDelete($switchParam = "clean") {
        if ($this->softDelete) {
            // - "clean"only return all record that IS NOT deleted.
            // - "trashed" only return all record that IS deleted.
            // - "all" return all record.
            // Default is "clean"
            switch ($switchParam) {
                case "clean":
                    $this->_database->group_start();
                        foreach ($this->softDeleteParams as $param) {
                            $this->_database->where("$param IS NULL");
                        }
                    $this->_database->group_end();
                    break;
                case "trashed":
                    $this->_database->group_start();
                        foreach ($this->softDeleteParams as $param) {
                            $this->_database->where("$param IS NOT NULL");
                        }
                    $this->_database->group_end();
                    break;
                case "all":
                    break;
                default:
                    $this->_database->group_start();
                        foreach ($this->softDeleteParams as $param) {
                            $this->_database->where("$param IS NULL");
                        }
                    $this->_database->group_end();
                    break;
            }
        }
    }
PHP;

    const SOFT_DELETE_SQL = <<<'PHP'
    /**
     * Soft Delete parameters as a SQL string, for queries written by hand.
     * Same switches as softDelete().
     *
     * @param string $switchParam "clean", "trashed" or "all"
     *
     * @return string Empty when there is nothing to filter.
     */
    public function softDeleteSql($switchParam = "clean") {
        if (!$this->softDelete || $switchParam === "all") {
            return "";
        }

        $nullable = $switchParam === "trashed" ? " IS NOT NULL" : " IS NULL";
        $conditions = [];
        foreach ($this->softDeleteParams as $param) {
            $conditions[] = $this->_database->escape_identifiers($param) . $nullable;
        }

        return count($conditions) > 0 ? "(" . join(" AND ", $conditions) . ")" : "";
    }
PHP;
}
