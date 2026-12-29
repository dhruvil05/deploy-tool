<?php

declare(strict_types=1);

namespace DeployTool;

/**
 * Speed-up "Run SQL with a deploy": the tool reaching a site's database itself, to run SQL
 * before or after the upload and to back it up, for any kind of site. Two ways (the site's
 * "db_method"):
 *
 *  - direct: this computer connects to the MySQL server (the host must allow remote MySQL
 *    for this computer's address, e.g. cPanel → Remote MySQL);
 *  - helper: a temporary PHP file is uploaded to the site, does one job when called with a
 *    one-time token, and deletes itself (for hosts that only allow MySQL from the server).
 *    The login goes in that request, over HTTPS, and is never written on the server.
 *
 * "server" (the default) is the older way for SSH and folder sites: mysqldump run there, for
 * the backup only.
 */
final class Database
{
    public const METHODS = [
        'server' => 'mysqldump on the server (SSH and folder sites; backup only)',
        'direct' => 'Direct connection from this computer',
        'helper' => 'Temporary helper file on the site',
    ];

    public static function method(array $site): string
    {
        $method = (string) ($site['db_method'] ?? '');
        return isset(self::METHODS[$method]) ? $method : 'server';
    }

    /** Whether the tool reaches this site's database itself, so it can run SQL and back it up. */
    public static function reachable(array $site): bool
    {
        return Settings::on('feature_run_sql') && trim((string) ($site['db_name'] ?? '')) !== ''
            && in_array(self::method($site), ['direct', 'helper'], true);
    }

    /** A line for the site page's "Test database" button. Throws with what went wrong. */
    public static function test(array $site): string
    {
        if (self::method($site) === 'helper') {
            $answer = self::callHelper($site, ['action' => 'test']);
        } else {
            $db = self::connect($site);
            $answer = ['version' => $db->server_info, 'tables' => (int) $db->query('SHOW TABLES')->num_rows, 'tls' => self::usesTls($db)];
            $db->close();
        }
        return 'Connected to MySQL ' . $answer['version'] . ': database ' . $site['db_name'] . ' has ' . (int) $answer['tables'] . ' table(s).'
            . (self::method($site) === 'direct' && empty($answer['tls']) ? (empty($site['db_tls']) ? ' Not encrypted (TLS is unticked).' : ' Not encrypted: the host offered no TLS.') : '');
    }

    /**
     * Runs $statements from index $start, stopping at the first error.
     *
     * @return array{done: int, error: ?string} done: the index of the next statement to run
     */
    public static function run(array $site, array $statements, int $start): array
    {
        if (self::method($site) === 'helper') {
            $answer = self::callHelper($site, ['action' => 'run', 'statements' => json_encode(array_values($statements)), 'start' => $start]);
        } else {
            $db = self::connect($site);
            try {
                $answer = dt_sql_run($db, array_values($statements), $start);
            } finally {
                $db->close();
            }
        }
        return ['done' => (int) $answer['done'], 'error' => isset($answer['error']) ? (string) $answer['error'] : null];
    }

    /** Writes a backup of the site's database (plain SQL) to $file. Throws when it isn't complete. */
    public static function dump(array $site, string $file): void
    {
        if (self::method($site) === 'helper') {
            self::callHelper($site, ['action' => 'dump'], $file);
        } else {
            $db = self::connect($site);
            $out = fopen($file, 'wb');
            try {
                dt_sql_dump($db, static function (string $text) use ($out): void {
                    fwrite($out, $text);
                });
            } catch (\RuntimeException $e) {
                fwrite($out, "\n-- Dump failed: " . $e->getMessage() . "\n");
            } finally {
                fclose($out);
                $db->close();
            }
        }
        clearstatcache();
        $size = (int) @filesize($file);
        $tail = (string) @file_get_contents($file, false, null, max(0, $size - 400));
        if (!str_ends_with($tail, "-- Dump complete\n")) {
            $why = preg_match('/-- Dump failed: (.*)$/m', $tail, $m) ? $m[1] : 'it stopped before the end';
            throw new \RuntimeException("The database backup is incomplete ($why).");
        }
    }

    /**
     * SQL text → statements, the way the mysql program reads a file: ; ends a statement
     * (outside quotes and comments) and "DELIMITER $$" lines change that, for triggers and
     * procedures. Line comments are dropped; empty statements are skipped.
     *
     * @return list<string>
     */
    public static function split(string $sql): array
    {
        $statements = [];
        $current = '';
        $delimiter = ';';
        $length = strlen($sql);
        $push = static function () use (&$current, &$statements): void {
            if (trim((string) preg_replace('#/\*.*?\*/#s', '', $current)) !== '') {
                $statements[] = trim($current);
            }
            $current = '';
        };
        for ($i = 0; $i < $length;) {
            $lineStart = $i === 0 || $sql[$i - 1] === "\n";
            if ($lineStart && preg_match('/\G[ \t]*DELIMITER[ \t]+(\S+)[ \t]*(?:\r?\n|$)/Ai', $sql, $m, 0, $i)
                && trim((string) preg_replace('#/\*.*?\*/#s', '', $current)) === '') {
                $delimiter = $m[1];
                $current = '';
                $i += strlen($m[0]);
                continue;
            }
            $char = $sql[$i];
            $next = $sql[$i + 1] ?? '';
            if ($char === '#' || ($char === '-' && $next === '-' && ($i + 2 >= $length || ctype_space($sql[$i + 2])))) {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end;
                continue;
            }
            if ($char === '/' && $next === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $end = $end === false ? $length : $end + 2;
                $current .= substr($sql, $i, $end - $i);
                $i = $end;
                continue;
            }
            if ($char === "'" || $char === '"' || $char === '`') {
                $j = $i + 1;
                while ($j < $length) {
                    if ($sql[$j] === '\\' && $char !== '`') {
                        $j += 2;
                        continue;
                    }
                    if ($sql[$j] === $char) {
                        if (($sql[$j + 1] ?? '') !== $char) {
                            break;
                        }
                        $j++; // a doubled quote is a quote
                    }
                    $j++;
                }
                $current .= substr($sql, $i, $j - $i + 1);
                $i = $j + 1;
                continue;
            }
            if (substr_compare($sql, $delimiter, $i, strlen($delimiter), true) === 0) {
                $push();
                $i += strlen($delimiter);
                continue;
            }
            $current .= $char;
            $i++;
        }
        $push();
        return $statements;
    }

    /**
     * Statements worth a second look at the review.
     *
     * @return array<int, string> index => why
     */
    public static function risky(array $statements): array
    {
        $found = [];
        foreach ($statements as $index => $statement) {
            $flat = strtoupper((string) preg_replace('/\s+/', ' ', (string) preg_replace('#/\*.*?\*/#s', ' ', $statement)));
            $flat = ltrim($flat);
            $why = match (true) {
                (bool) preg_match('/^DROP (TABLE|DATABASE|SCHEMA)\b/', $flat) => 'drops a table or database',
                str_starts_with($flat, 'TRUNCATE') => 'empties a table',
                preg_match('/^(DELETE|UPDATE)\b/', $flat) && !preg_match('/\bWHERE\b/', $flat) => 'changes every row (no WHERE)',
                (bool) preg_match('/^ALTER TABLE .*\bDROP\b/', $flat) => 'drops a column, index or key',
                default => null,
            };
            if ($why !== null) {
                $found[$index] = $why;
            }
        }
        return $found;
    }

    private static function connect(array $site): \mysqli
    {
        require_once __DIR__ . '/database-functions.php';
        if (!extension_loaded('mysqli')) {
            throw new \RuntimeException('This PHP has no mysqli extension, which a direct database connection needs. Turn it on in php.ini (extension=mysqli).');
        }
        mysqli_report(MYSQLI_REPORT_OFF); // errors come back as values, like in the helper
        $db = mysqli_init();
        $db->options(MYSQLI_OPT_CONNECT_TIMEOUT, 10);
        $flags = 0;
        if (!empty($site['db_tls'])) {
            // Encrypts against anyone listening on the way; shared hosts rarely have a certificate this computer could check.
            $db->ssl_set(null, null, null, null, null);
            $flags = MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_DONT_VERIFY_SERVER_CERT;
        }
        if (!@$db->real_connect((string) $site['db_host'], (string) $site['db_user'], (string) $site['db_password'], (string) $site['db_name'], (int) ($site['db_port'] ?? 3306) ?: 3306, null, $flags)) {
            $error = (string) ($db->connect_error ?: mysqli_connect_error());
            throw new \RuntimeException('Could not connect to the database: ' . $error . (str_contains($error, '2002') || str_contains($error, 'timed out') || str_contains($error, 'refused') || str_contains($error, 'not allowed')
                ? ' Check the host and port, and that the host allows remote MySQL from this computer\'s address (cPanel → Remote MySQL).' : ''));
        }
        $db->set_charset('utf8mb4');
        return $db;
    }

    private static function usesTls(\mysqli $db): bool
    {
        $row = $db->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
        return $row !== false && (string) ($row->fetch_row()[1] ?? '') !== '';
    }

    /**
     * Uploads the helper, calls it once and removes it. With $outFile the answer (a backup)
     * is written there; otherwise it is JSON.
     */
    private static function callHelper(array $site, array $fields, ?string $outFile = null): array
    {
        $base = rtrim(trim((string) $site['url']), '/');
        $host = strtolower(trim((string) parse_url($base, PHP_URL_HOST), '[]'));
        if ($base === '' || !preg_match('#^https?://#i', $base)) {
            throw new \RuntimeException('The helper file needs the site address (on the site\'s page), pointing at the folder the files go to.');
        }
        if (!str_starts_with(strtolower($base), 'https://') && !in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            throw new \RuntimeException('The helper file needs the site address to start with https://, so the database login and the SQL aren\'t sent in plain text.');
        }
        $id = bin2hex(random_bytes(8));
        $token = bin2hex(random_bytes(24));
        $name = "dt-db-$id.php";
        $transport = Sites::transport($site);
        $out = $outFile !== null ? fopen($outFile, 'wb') : null;
        try {
            $transport->put($name, self::helperScript(hash('sha256', $token)));
            $verify = !Fingerprint::isIpUrl($base);
            $login = ['host' => (string) $site['db_host'], 'port' => (int) ($site['db_port'] ?? 3306) ?: 3306, 'user' => (string) $site['db_user'], 'password' => (string) $site['db_password'], 'name' => (string) $site['db_name']];
            $curl = curl_init("$base/$name");
            curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query(['t' => $token, 'login' => json_encode($login)] + $fields),
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 1800,
                CURLOPT_SSL_VERIFYPEER => $verify,
                CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
                CURLOPT_ENCODING => '', // gzip when the server offers it: backups shrink a lot
            ] + ($out !== null ? [CURLOPT_FILE => $out] : [CURLOPT_RETURNTRANSFER => true]));
            $body = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($body === false) {
                throw new \RuntimeException('The helper file could not be reached (' . curl_error($curl) . ').');
            }
        } finally {
            if ($out !== null) {
                fclose($out);
            }
            try {
                $transport->delete($name); // it deletes itself; this makes sure
            } catch (\RuntimeException) {
                // already gone
            }
        }
        if ($status !== 200) {
            throw new \RuntimeException("The helper file answered HTTP $status. Check that the site address points at the folder the files go to, and that PHP runs there.");
        }
        if ($out !== null) {
            return [];
        }
        $answer = json_decode((string) $body, true);
        if (!is_array($answer)) {
            throw new \RuntimeException('The helper file gave an answer the tool could not read: ' . mb_substr(trim(strip_tags((string) $body)), 0, 200));
        }
        if (isset($answer['fatal'])) {
            throw new \RuntimeException('On the server: ' . $answer['fatal']);
        }
        return $answer;
    }

    /** The helper: one request with the token, then it's gone. Written for PHP 7.0+. */
    public static function helperScript(string $tokenHash): string
    {
        $head = <<<'PHP'
<?php
// Temporary file from the deploy tool: runs SQL on, or backs up, this site's database for one
// request, then deletes itself. Does nothing without its token; stops working after 15 minutes.
if (!isset($_POST['t']) || !hash_equals('__TOKEN_HASH__', hash('sha256', (string) $_POST['t']))) {
    http_response_code(404);
    exit;
}
$expired = time() - filemtime(__FILE__) > 900;
@unlink(__FILE__); // one request only
if ($expired) {
    http_response_code(410);
    exit;
}
@set_time_limit(0);
PHP;
        $dispatch = <<<'PHP'

$answer = function ($data) {
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
};
if (!class_exists('mysqli')) {
    $answer(array('fatal' => 'PHP on the server has no mysqli extension.'));
}
$login = json_decode(isset($_POST['login']) ? (string) $_POST['login'] : '', true);
mysqli_report(MYSQLI_REPORT_OFF);
$db = mysqli_init();
$db->options(MYSQLI_OPT_CONNECT_TIMEOUT, 10);
if (!is_array($login) || !@$db->real_connect($login['host'], $login['user'], $login['password'], $login['name'], (int) $login['port'])) {
    $answer(array('fatal' => 'Could not connect to the database: ' . mysqli_connect_error() . ' (the host is as seen from the server, often localhost).'));
}
$db->set_charset('utf8mb4');
$action = isset($_POST['action']) ? $_POST['action'] : '';
if ($action === 'test') {
    $answer(array('version' => $db->server_info, 'tables' => $db->query('SHOW TABLES')->num_rows));
}
if ($action === 'run') {
    $statements = json_decode(isset($_POST['statements']) ? (string) $_POST['statements'] : '', true);
    $answer(is_array($statements) ? dt_sql_run($db, $statements, isset($_POST['start']) ? (int) $_POST['start'] : 0) : array('fatal' => 'No statements.'));
}
if ($action === 'dump') {
    header('Content-Type: text/plain; charset=utf-8');
    try {
        dt_sql_dump($db, function ($text) {
            echo $text;
        });
    } catch (Exception $e) {
        echo "\n-- Dump failed: " . $e->getMessage() . "\n";
    }
    exit;
}
$answer(array('fatal' => 'Unknown action.'));
PHP;
        $functions = (string) file_get_contents(__DIR__ . '/database-functions.php');
        $functions = substr($functions, strpos($functions, '<?php') + 5);
        return strtr($head, ['__TOKEN_HASH__' => $tokenHash]) . "\n" . $functions . $dispatch . "\n";
    }
}
