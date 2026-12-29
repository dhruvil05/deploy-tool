<?php

declare(strict_types=1);

use DeployTool\Database;
use DeployTool\DeployRun;
use DeployTool\JsonStore;
use DeployTool\RunStore;
use DeployTool\Sites;

/**
 * A throwaway database on this computer's MySQL (Laragon's: root, no password) for $test,
 * dropped afterwards. Without a local MySQL the test is skipped.
 */
function withTestDatabase(callable $test): void
{
    mysqli_report(MYSQLI_REPORT_OFF);
    $db = extension_loaded('mysqli') ? @new mysqli('127.0.0.1', 'root', '', '', 3306) : null;
    if ($db === null || $db->connect_errno) {
        check(true, 'skipped: no MySQL at 127.0.0.1 (root, no password)');
        return;
    }
    $name = 'dt_test_' . bin2hex(random_bytes(4));
    $db->query("CREATE DATABASE `$name`");
    $db->select_db($name);
    try {
        $test($db, $name, ['db_host' => '127.0.0.1', 'db_port' => 3306, 'db_user' => 'root', 'db_password' => '', 'db_name' => $name, 'db_tls' => false]);
    } finally {
        $db->query("DROP DATABASE `$name`");
        $db->close();
    }
}

test('run SQL: statements are split like the mysql program reads a file; risky ones are named', function () {
    $sql = "-- note; not a statement\nCREATE TABLE t (id INT, name VARCHAR(20));\nINSERT INTO t VALUES (1, 'a;b'), (2, \"it\\\"s\"), (3, 'it''s');\n"
        . "/* about the trigger */\nDELIMITER \$\$\nCREATE TRIGGER tr BEFORE INSERT ON t FOR EACH ROW BEGIN SET NEW.name = UPPER(NEW.name); END\$\$\nDELIMITER ;\n"
        . "# done\nUPDATE t SET name = 'x';\nDELETE FROM t WHERE id = 1;\nDROP TABLE old;\nALTER TABLE t DROP COLUMN name;\n;\n";
    $statements = Database::split($sql);
    check(count($statements) === 7, '7 statements (comments and empty ones dropped): ' . json_encode($statements));
    check($statements[1] === "INSERT INTO t VALUES (1, 'a;b'), (2, \"it\\\"s\"), (3, 'it''s')", 'a ; inside quotes stays in the statement');
    check(str_ends_with($statements[2], 'UPPER(NEW.name); END'), 'DELIMITER keeps a trigger body whole');
    check(Database::risky($statements) === [3 => 'changes every row (no WHERE)', 5 => 'drops a table or database', 6 => 'drops a column, index or key'], 'risky: ' . json_encode(Database::risky($statements)));
});

test('run SQL: a direct connection runs statements, stops at the first error, backs up completely (restorable)', function () {
    withTestDatabase(function (mysqli $db, string $name, array $login) {
        $site = ['db_method' => 'direct'] + $login;
        check(str_contains(Database::test($site), "database $name has 0 table(s)"), 'Test database connects');
        $setup = Database::split("CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(20));\nDELIMITER ;;\nCREATE TRIGGER tr BEFORE INSERT ON t FOR EACH ROW BEGIN SET NEW.name = UPPER(NEW.name); END;;\nDELIMITER ;\nINSERT INTO t VALUES (1, 'it''s'), (2, NULL);\nCREATE VIEW v AS SELECT id FROM t;");
        check(Database::run($site, $setup, 0) === ['done' => 4, 'error' => null], 'all statements ran');
        $result = Database::run($site, ['INSERT INTO t VALUES (3, \'c\')', 'INSERT INTO nope VALUES (1)', 'INSERT INTO t VALUES (4, \'d\')'], 0);
        check($result['done'] === 1 && str_contains((string) $result['error'], "nope' doesn't exist"), 'stopped at the failing statement: ' . json_encode($result));
        check((int) $db->query('SELECT COUNT(*) FROM t')->fetch_row()[0] === 3, 'the statement after it did not run');

        $file = Tests::folder('dump') . '/dump.sql';
        Database::dump($site, $file);
        $dump = (string) file_get_contents($file);
        check(str_contains($dump, "INSERT INTO `t` VALUES ('1','IT\\'S')") && str_contains($dump, 'NULL') && str_contains($dump, 'CREATE TRIGGER `tr`') && str_contains($dump, 'VIEW `v`') && str_ends_with($dump, "-- Dump complete\n"), 'the backup has the rows, NULLs, the trigger and the view, and is complete');

        $db->query("CREATE DATABASE `{$name}_r`");
        try {
            $restored = Database::run(['db_name' => "{$name}_r"] + $site, Database::split($dump), 0);
            $copy = new mysqli('127.0.0.1', 'root', '', "{$name}_r");
            $copy->query("INSERT INTO t VALUES (9, 'low')");
            check($restored['error'] === null && (int) $copy->query('SELECT COUNT(*) FROM v')->fetch_row()[0] === 4
                && $copy->query('SELECT name FROM t WHERE id = 9')->fetch_row()[0] === 'LOW', 'the backup restores: rows, view and trigger work: ' . (string) $restored['error']);
            $copy->close();
        } finally {
            $db->query("DROP DATABASE `{$name}_r`");
        }
    });
});

test('run SQL: the helper file runs SQL and backs up through the site, then is gone; https is required off this computer', function () {
    withTestDatabase(function (mysqli $db, string $name, array $login) {
        $dir = Tests::folder('helper-site');
        $site = ['key' => 'h', 'name' => 'H', 'type' => 'folder', 'path' => $dir, 'url' => Tests::serve($dir), 'db_method' => 'helper'] + $login + Sites::blank();
        check(str_contains(Database::test($site), 'Connected to MySQL'), 'Test database works through the helper');
        $result = Database::run($site, ['CREATE TABLE h (id INT)', "INSERT INTO h VALUES (1), (2)", 'SELEC 1', 'INSERT INTO h VALUES (3)'], 0);
        check($result['done'] === 2 && $result['error'] !== null, 'ran 2, stopped at the bad one: ' . json_encode($result));
        check(Database::run($site, ['CREATE TABLE h (id INT)', "INSERT INTO h VALUES (1), (2)", 'SELECT 1', 'INSERT INTO h VALUES (3)'], 2) === ['done' => 4, 'error' => null], 'carries on from a given statement');
        $file = Tests::folder('dump') . '/dump.sql';
        Database::dump($site, $file);
        check(str_contains((string) file_get_contents($file), "INSERT INTO `h` VALUES ('1'),\n('2'),\n('3')"), 'backup through the helper');
        check(glob("$dir/dt-db-*.php") === [], 'no helper file is left on the site');

        file_put_contents("$dir/dt-db-test.php", Database::helperScript(hash('sha256', 'right')));
        $context = stream_context_create(['http' => ['method' => 'POST', 'content' => 't=wrong&action=test', 'header' => 'Content-Type: application/x-www-form-urlencoded', 'ignore_errors' => true]]);
        $body = (string) @file_get_contents($site['url'] . '/dt-db-test.php', false, $context);
        check(str_contains($http_response_header[0] ?? '', '404') && $body === '', 'without its code the helper does nothing (404)');
        @unlink("$dir/dt-db-test.php");

        try {
            Database::test(['url' => 'http://example.invalid'] + $site);
            check(false, 'plain http to another computer is refused');
        } catch (RuntimeException $e) {
            check(str_contains($e->getMessage(), 'https://'), 'plain http to another computer is refused');
        }
    });
});

test('run SQL: before the upload, a failed statement stops the deploy before any file; Retry carries on; after-SQL runs; no SQL step', function () {
    withTestDatabase(function (mysqli $db, string $name, array $login) {
        [$site, $run] = afterDeploySetup(['db_method' => 'direct'] + $login);
        check(($run['db_backup']['via'] ?? null) === 'direct', 'the backup goes through the direct connection');
        $run = stepRun($run['id']);
        check($run['status'] === 'review' && $run['db_backup']['size'] > 0, 'backed up before the review: ' . ($run['error'] ?? ''));

        $sql = ['ack_warnings' => '1', 'sql_before' => "CREATE TABLE a (id INT);\nINSERT INTO missing VALUES (1);\nINSERT INTO a VALUES (2);", 'sql_after' => 'UPDATE a SET id = id + 1;'];
        check(str_contains((string) DeployRun::approve($run, $sql), 'risky SQL'), 'an UPDATE without WHERE needs the box ticked');
        RunStore::save($run);
        check(RunStore::load($run['id'])['sql']['before_text'] === $sql['sql_before'], 'the typed SQL is kept with the run even when the approval is refused');
        JsonStore::write('ai', ['perm_approve' => '1']);
        $answer = json_encode(DeployTool\Ai\Tools::run('approve_run', ['run_id' => $run['id']]));
        check(str_contains($answer, 'runs SQL on the database') && RunStore::load($run['id'])['status'] === 'review', 'the assistant never approves a run with SQL: ' . $answer);

        check(DeployRun::approve($run, $sql + ['ack_sql' => '1']) === null && $run['phase'] === 'sql_before', 'approved: the SQL comes first');
        RunStore::save($run);
        $run = stepRun($run['id']);
        check($run['status'] === 'failed' && str_contains((string) $run['error'], 'statement 2 of 3') && str_contains((string) $run['error'], 'No files were uploaded') && file_get_contents("$site/index.php") === '1', 'failed at statement 2, no file changed: ' . $run['error']);
        check($run['sql_done']['before'] === 1 && !empty($run['touched']), 'statement 1 ran (so no "nothing changed" cancel)');

        $db->query('CREATE TABLE missing (id INT)');
        $run['status'] = 'running';
        RunStore::save($run);
        $run = stepRun($run['id']);
        check($run['status'] === 'done' && file_get_contents("$site/index.php") === '2', 'Retry carried on, uploaded, and finished without a SQL step: ' . ($run['error'] ?? $run['status']));
        check($db->query('SELECT GROUP_CONCAT(id) FROM a')->fetch_row()[0] === '3' && (int) $db->query('SELECT COUNT(*) FROM missing')->fetch_row()[0] === 1, 'statement 1 not repeated; the rest and the after-SQL ran');
        check(str_contains(implode("\n", array_column($run['log'], 2)), 'Ran: UPDATE a SET id = id + 1'), 'each statement is in the log');
    });
});

test('run SQL: site settings: FTP needs direct or helper; fields not on the form are kept; off: no SQL, no FTP backup', function () {
    $repo = Tests::repo([['one', ['index.php' => '1']]]);
    JsonStore::write('sources', ['shop' => ['key' => 'shop', 'name' => 'Shop', 'repo_path' => $repo, 'branch' => 'main', 'remote' => 'origin', 'extra_protected' => '']]);
    $ftp = ['name' => 'F', 'type' => 'ftp', 'source' => 'local:shop', 'host' => 'ftp.example.invalid', 'username' => 'u', 'password' => 'p', 'url' => 'https://example.invalid', 'db_name' => 'shop', 'db_user' => 'u'];
    [$errors] = Sites::save($ftp + ['key' => 'f1', 'db_method' => 'server'], null);
    check(isset($errors['db_method']), 'an FTP site can\'t use mysqldump on the server');
    [$errors] = Sites::save($ftp + ['key' => 'f1', 'db_method' => 'helper', 'db_password' => 'pw', 'db_port' => '3307'], null);
    check($errors === [] && Database::reachable(Sites::get('f1')) && Sites::get('f1')['db_port'] === 3307, 'an FTP site with the helper file is reachable');
    [$errors] = Sites::save(['name' => 'F2', 'type' => 'ftp', 'source' => 'local:shop', 'host' => 'ftp.example.invalid', 'username' => 'u', 'url' => 'https://example.invalid'], 'f1');
    $kept = Sites::get('f1');
    check($errors === [] && $kept['db_method'] === 'helper' && $kept['db_name'] === 'shop' && $kept['db_password'] === 'pw', 'saving without the database fields keeps them');

    JsonStore::write('settings', ['feature_run_sql' => '0']);
    check(!Database::reachable(Sites::get('f1')) && DeployRun::create(Sites::get('f1'), 'deploy')['db_backup'] === null, 'off: not reachable, no backup for the FTP site');
});

test('run SQL: the assistant sets and approves SQL only with "Run SQL with deploys"; risky needs sql_checked; production needs the user\'s tick', function () {
    withTestDatabase(function (mysqli $db, string $name, array $login) {
        [, $run] = afterDeploySetup(['db_method' => 'direct'] + $login);
        $run = stepRun($run['id']);
        JsonStore::write('ai', ['perm_approve' => '1']);
        $off = json_encode(DeployTool\Ai\Tools::run('set_run_sql', ['run_id' => $run['id'], 'before' => 'CREATE TABLE x (id INT);']));
        check(str_contains($off, 'Not allowed') && RunStore::load($run['id'])['sql']['before'] === [], 'permission off: the assistant can\'t set SQL');

        JsonStore::write('ai', ['perm_approve' => '1', 'perm_run_sql' => '1']);
        $set = json_encode(DeployTool\Ai\Tools::run('set_run_sql', ['run_id' => $run['id'], 'before' => "CREATE TABLE x (id INT);\nINSERT INTO x VALUES (1);", 'after' => 'DELETE FROM x;']));
        check(str_contains($set, 'CREATE TABLE x') && str_contains($set, 'changes every row'), 'set: the statements and the risky one come back to show the user: ' . $set);
        check(count(RunStore::load($run['id'])['sql']['before']) === 2 && $db->query("SHOW TABLES LIKE 'x'")->num_rows === 0, 'kept with the run; nothing ran yet');
        $refused = json_encode(DeployTool\Ai\Tools::run('approve_run', ['run_id' => $run['id'], 'warnings_checked' => true]));
        check(str_contains($refused, 'risky SQL statement') && RunStore::load($run['id'])['status'] === 'review', 'risky SQL needs sql_checked');
        DeployTool\Ai\Tools::run('approve_run', ['run_id' => $run['id'], 'warnings_checked' => true, 'sql_checked' => true]);
        $run = stepRun($run['id']);
        check($run['status'] === 'done' && (int) $db->query('SELECT COUNT(*) FROM x')->fetch_row()[0] === 0, 'approved: before-SQL, upload, after-SQL: ' . ($run['error'] ?? $run['status']));

        $sites = JsonStore::read('sites');
        $sites['stg']['db_password'] = 'S3cret-db';
        JsonStore::write('sites', $sites);
        $settings = json_encode(DeployTool\Ai\Tools::run('site_settings', ['site' => 'stg']));
        check(!str_contains($settings, 'S3cret-db') && str_contains($settings, 'has_database_password'), 'site_settings never shows the database password');

        [, $prod] = afterDeploySetup(['db_method' => 'direct', 'production' => true] + $login);
        $prod = stepRun($prod['id']);
        DeployTool\Ai\Tools::run('set_run_sql', ['run_id' => $prod['id'], 'before' => 'CREATE TABLE p (id INT);']);
        $chat = ['messages' => [['role' => 'assistant', 'pending' => true, 'approvals' => [$prod['id']]]]];
        check(DeployTool\Ai\Agent::checkApprovals($chat, [$prod['id'] => ['key' => 'stg', 'ack' => true, 'sql' => false]]) === 'Tick the box to confirm you checked the SQL.', 'the production card wants the user\'s SQL tick');
        check(DeployTool\Ai\Agent::checkApprovals($chat, [$prod['id'] => ['key' => 'stg', 'ack' => true, 'sql' => true]]) === null, 'with the tick and the key, the card passes');
        $refused = json_encode(DeployTool\Ai\Tools::run('approve_run', ['run_id' => $prod['id']], null, [$prod['id'] => ['key' => 'stg', 'ack' => true, 'sql' => false]]));
        check(str_contains($refused, 'did not tick the SQL'), 'production: no approval without the tick');
        DeployTool\Ai\Tools::run('approve_run', ['run_id' => $prod['id']], null, [$prod['id'] => ['key' => 'stg', 'ack' => true, 'sql' => true]]);
        $prod = stepRun($prod['id']);
        check($prod['status'] === 'done' && $db->query("SHOW TABLES LIKE 'p'")->num_rows === 1, 'production with the user\'s tick and key: ran: ' . ($prod['error'] ?? $prod['status']));
    });
});
