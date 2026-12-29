<?php
// Speed-up "Run SQL with a deploy": what is done to a site's database, written once and used
// twice: by the tool itself for a direct connection (Database), and on the server inside the
// temporary helper file (Database::helperScript). So: plain functions, PHP 7.0+, no namespace.

if (!function_exists('dt_sql_run')) {
    /**
     * Runs $statements one by one from index $start, stopping at the first error.
     * Returns ['done' => index of the next statement to run, 'error' => message or null].
     */
    function dt_sql_run($db, array $statements, $start)
    {
        for ($i = (int) $start; $i < count($statements); $i++) {
            $result = $db->query($statements[$i]);
            if ($result === false) {
                return array('done' => $i, 'error' => $db->error !== '' ? $db->error : 'The statement failed.');
            }
            if (is_object($result)) {
                $result->free();
            }
            while ($db->more_results() && $db->next_result()) {
                // a CALL may leave more result sets: drain them
            }
        }
        return array('done' => count($statements), 'error' => null);
    }

    /**
     * Writes a backup of the database to $write (a function taking a string), consistent like
     * mysqldump --single-transaction: tables with their rows, views and triggers. The last
     * line is "-- Dump complete" only when everything was written.
     * shortcut: stored procedures and functions aren't included; add SHOW CREATE PROCEDURE if a site needs them.
     */
    function dt_sql_dump($db, $write)
    {
        $query = function ($sql, $mode = MYSQLI_STORE_RESULT) use ($db) {
            $result = $db->query($sql, $mode);
            if ($result === false) {
                throw new RuntimeException($db->error);
            }
            return $result;
        };
        $name = function ($identifier) {
            return '`' . str_replace('`', '``', $identifier) . '`';
        };
        $noDefiner = function ($sql) {
            return preg_replace('/\sDEFINER\s*=\s*(`[^`]*`|\'[^\']*\'|\S+)@(`[^`]*`|\'[^\']*\'|\S+)/i', '', $sql);
        };
        $db->set_charset('utf8mb4');
        $query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $query('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        $write("-- Database backup by the deploy tool, " . date('Y-m-d H:i:s') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");

        $tables = array();
        $views = array();
        $list = $query('SHOW FULL TABLES');
        while ($row = $list->fetch_row()) {
            if ($row[1] === 'VIEW') {
                $views[] = $row[0];
            } else {
                $tables[] = $row[0];
            }
        }
        $list->free();

        foreach ($tables as $table) {
            $create = $query('SHOW CREATE TABLE ' . $name($table))->fetch_row();
            $write("DROP TABLE IF EXISTS " . $name($table) . ";\n" . $create[1] . ";\n");
            $rows = $query('SELECT * FROM ' . $name($table), MYSQLI_USE_RESULT);
            $insert = '';
            while ($row = $rows->fetch_row()) {
                $values = array();
                foreach ($row as $value) {
                    $values[] = $value === null ? 'NULL' : "'" . $db->real_escape_string($value) . "'";
                }
                $insert .= ($insert === '' ? 'INSERT INTO ' . $name($table) . ' VALUES ' : ",\n") . '(' . implode(',', $values) . ')';
                if (strlen($insert) > 500000) {
                    $write($insert . ";\n");
                    $insert = '';
                }
            }
            if ($db->errno) {
                throw new RuntimeException($db->error);
            }
            $rows->free();
            $write(($insert !== '' ? $insert . ";\n" : '') . "\n");
        }
        foreach ($views as $view) {
            $create = $query('SHOW CREATE VIEW ' . $name($view))->fetch_row();
            $write("DROP VIEW IF EXISTS " . $name($view) . ";\n" . $noDefiner($create[1]) . ";\n\n");
        }
        $triggers = $query('SHOW TRIGGERS');
        $names = array();
        while ($row = $triggers->fetch_assoc()) {
            $names[] = $row['Trigger'];
        }
        $triggers->free();
        foreach ($names as $trigger) {
            $create = $query('SHOW CREATE TRIGGER ' . $name($trigger))->fetch_assoc();
            $write("DROP TRIGGER IF EXISTS " . $name($trigger) . ";\nDELIMITER ;;\n" . $noDefiner($create['SQL Original Statement']) . " ;;\nDELIMITER ;\n\n");
        }
        $query('COMMIT');
        $write("SET FOREIGN_KEY_CHECKS=1;\n-- Dump complete\n");
    }
}
