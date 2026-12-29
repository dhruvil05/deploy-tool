<?php

declare(strict_types=1);

namespace DeployTool;

/**
 * Deploy targets. Each site gets its code from a local ('local:<key>', a repository and
 * branch on this computer) or from the commit another site runs ('site:<key>').
 * A site is reached over FTPS ('ftp'), over SSH ('ssh'), or is a folder on this computer
 * ('folder', for testing).
 */
final class Sites
{
    public const TYPES = ['ftp', 'ssh', 'folder'];

    private const BLANK = [
        'key' => '',
        'name' => '',
        'type' => 'ftp',
        'source' => '',
        'production' => false,
        'hidden' => false,
        'host' => '',
        'port' => 21,
        'username' => '',
        'password' => '',
        'root' => '/',
        'verify_tls' => true,
        'connections' => 4,
        'ssh_host' => '',
        'ssh_port' => 22,
        'ssh_user' => '',
        'ssh_key' => '',
        'ssh_root' => '',
        'ssh_php' => 'php',
        'path' => '',
        'url' => '',
        'check_path' => '/admin/authentication',
        // Speed-ups "Commands after a deploy" and "Database backup" (SSH and folder sites).
        'post_commands' => '',
        'db_name' => '',
        'db_user' => '',
        'db_password' => '',
        'db_host' => 'localhost',
        'db_dump' => 'mysqldump',
        // Speed-up "Run SQL with a deploy": how the tool reaches the database (Database::METHODS).
        'db_method' => 'server',
        'db_port' => 3306,
        'db_tls' => true,
    ];

    /** Site fields kept encrypted on disk. */
    private const SECRET_FIELDS = ['password', 'db_password'];

    /** Shown until the sites are saved for the first time. */
    private const DEFAULT_SITES = [
        'staging-site' => [
            'key' => 'staging-site',
            'name' => 'Staging site',
            'source' => 'local',
            'host' => '148.66.159.26',
            'verify_tls' => false, // an IP address: no certificate can match it
            'url' => 'https://stagingoffice.dvijinfotech.com',
        ] + self::BLANK,
        'prod' => [
            'key' => 'prod',
            'name' => 'Prod',
            'source' => 'site:staging-site',
            'production' => true,
            'url' => 'https://office.dvijinfotech.com',
        ] + self::BLANK,
    ];

    public static function all(): array
    {
        $sites = JsonStore::exists('sites') ? self::stored() : self::DEFAULT_SITES;
        $firstLocal = 'local:' . Sources::firstKey();
        return array_map(static function (array $site) use ($firstLocal): array {
            $site += self::BLANK;
            if ($site['source'] === 'local' || $site['source'] === '') {
                $site['source'] = $firstLocal; // saved before there were several locals
            }
            return $site;
        }, $sites);
    }

    /** sites.json with the FTP passwords unlocked; plain passwords saved before are sealed now. */
    private static function stored(): array
    {
        $sites = JsonStore::read('sites');
        if (array_filter($sites, static fn (array $site): bool => Secrets::needsSealing($site, self::SECRET_FIELDS))) {
            self::write($sites);
        }
        return array_map(static fn (array $site): array => Secrets::openFields($site, self::SECRET_FIELDS), $sites);
    }

    /** Saves sites.json with the FTP passwords sealed. */
    private static function write(array $sites): void
    {
        JsonStore::write('sites', array_map(static fn (array $site): array => Secrets::sealFields($site, self::SECRET_FIELDS), $sites));
    }

    public static function isSaved(): bool
    {
        return JsonStore::exists('sites');
    }

    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    public static function blank(): array
    {
        return ['source' => 'local:' . Sources::firstKey(), 'connections' => (int) Settings::get('ftp_connections')] + self::BLANK;
    }

    public static function transport(array $site): Transport
    {
        if ($site['type'] === 'ftp' && Secrets::isSealed($site['password'])) {
            throw new \RuntimeException("The saved FTP password of {$site['name']} can't be unlocked on this computer (its key file is missing or different). Type the password again on the site's page.");
        }
        return match ($site['type']) {
            'folder' => new FolderTransport($site['path']),
            'ssh' => new SshTransport($site),
            default => new FtpTransport($site),
        };
    }

    /** What is missing before this site can be reached, or null when nothing is. */
    public static function missingLogin(array $site): ?string
    {
        return match ($site['type']) {
            'ftp' => $site['host'] === '' || $site['username'] === '' || $site['password'] === '' ? 'FTP details are missing. Edit this site to add them.' : null,
            'ssh' => $site['ssh_host'] === '' || $site['ssh_user'] === '' || $site['ssh_root'] === '' ? 'SSH details are missing. Edit this site to add them.' : null,
            default => null,
        };
    }

    /** The local at the start of this site's pipeline. */
    public static function rootSource(array $site): array
    {
        $sites = self::all();
        $seen = [];
        $ref = $site['source'];
        while (str_starts_with($ref, 'site:')) {
            $key = substr($ref, 5);
            if (!isset($sites[$key]) || isset($seen[$key])) {
                throw new \RuntimeException("{$site['name']} is not connected to a local. Choose where it gets its code from.");
            }
            $seen[$key] = true;
            $ref = $sites[$key]['source'];
        }
        return Sources::get(substr($ref, 6))
            ?? throw new \RuntimeException("{$site['name']} is not connected to a local. Choose where it gets its code from.");
    }

    /** For a folder site inside a git checkout: the checkout's top folder, else null. */
    public static function gitCheckoutRoot(array $site): ?string
    {
        if ($site['type'] !== 'folder' || $site['path'] === '' || !is_dir($site['path'])) {
            return null;
        }
        $dir = realpath($site['path']);
        while (is_string($dir) && $dir !== '') {
            if (file_exists($dir . DIRECTORY_SEPARATOR . '.git')) {
                return $dir;
            }
            $parent = dirname($dir);
            if ($parent === $dir) {
                break;
            }
            $dir = $parent;
        }
        return null;
    }

    /** True when a folder site is inside the very repository its pipeline deploys from. */
    public static function isInsideOwnLocal(array $site): bool
    {
        $checkout = self::gitCheckoutRoot($site);
        if ($checkout === null) {
            return false;
        }
        try {
            $repo = realpath(self::rootSource($site)['repo_path']);
        } catch (\RuntimeException) {
            return false;
        }
        return is_string($repo) && strcasecmp($repo, $checkout) === 0;
    }

    /** Why deploying into this folder site will confuse git, or null when it won't. */
    public static function checkoutWarning(array $site): ?string
    {
        $checkout = self::gitCheckoutRoot($site);
        return $checkout === null ? null : "$checkout is a git checkout. The tool copies files into it without using git, "
            . 'so they show up there as uncommitted changes and can block git pull. For testing, use a plain copy of the files instead.';
    }

    /**
     * For a folder site that is a git checkout: what git there thinks versus what was deployed,
     * and the command that lines git up with the deployed commit without touching any file.
     *
     * @return array{checkout: string, head: ?string, recorded: ?string, command: ?string, note: string}|null
     */
    public static function checkoutStatus(array $site): ?array
    {
        $checkout = self::gitCheckoutRoot($site);
        if ($checkout === null) {
            return null;
        }
        $head = (new Git($checkout, Settings::gitBinary()))->resolve('HEAD');
        try {
            $recorded = ServerState::read(self::transport($site))['commit'] ?? null;
        } catch (\RuntimeException) {
            $recorded = null;
        }

        $command = null;
        if ($recorded === null) {
            $note = 'Nothing has been deployed here yet, so there is nothing to fix.';
        } elseif ($recorded === $head) {
            $note = 'Git here is already on the deployed commit ' . short_sha($recorded) . '. Nothing to fix.';
        } elseif (strcasecmp((string) realpath($site['path']), $checkout) !== 0) {
            $note = "The site is a subfolder of the checkout $checkout, so git there can't simply be moved to the deployed commit. Use a plain copy of the files.";
        } else {
            $dir = str_replace('\\', '/', $checkout);
            $command = sprintf('git -C "%s" fetch && git -C "%s" reset %s', $dir, $dir, $recorded);
            $note = 'Git here is on ' . short_sha($head) . ' but the files are from the deployed commit ' . short_sha($recorded)
                . '. This command moves git to that commit and keeps every file as it is. Run it in Git Bash.'
                . ' If git says the commit is unknown, push it from your local first.';
        }
        return ['checkout' => $checkout, 'head' => $head, 'recorded' => $recorded, 'command' => $command, 'note' => $note];
    }

    /** Git for the repository at the start of this site's pipeline. */
    public static function git(array $site): Git
    {
        return Sources::git(self::rootSource($site));
    }

    public static function sourceLabel(array $site): string
    {
        if (str_starts_with($site['source'], 'local:')) {
            $source = Sources::get(substr($site['source'], 6));
            return $source !== null ? 'Local ' . Sources::label($source) : 'missing local';
        }
        return self::get(substr($site['source'], 5))['name'] ?? 'missing site';
    }

    /** Choices for "Gets code from": every local, and every site that wouldn't make a loop. */
    public static function sourceOptions(?string $siteKey): array
    {
        $options = [];
        foreach (Sources::all() as $key => $source) {
            $options['local:' . $key] = 'Local · ' . Sources::label($source);
        }
        $excluded = $siteKey === null ? [] : self::subtree($siteKey);
        foreach (self::all() as $key => $site) {
            if (!in_array($key, $excluded, true)) {
                $options['site:' . $key] = $site['name'];
            }
        }
        return $options;
    }

    /**
     * Pipelines for the dashboard, per local: rows of connected sites. A site's first
     * visible follower continues its row; any other follower starts a new row.
     *
     * @return array{pipelines: array, unconnected: array, hidden: array}
     */
    public static function pipelines(): array
    {
        $sites = self::all();
        $children = [];
        foreach ($sites as $key => $site) {
            $children[$site['source']][] = $key;
        }
        $placed = [];
        $pipelines = [];

        foreach (Sources::all() as $sourceKey => $source) {
            $rows = [];
            $build = static function (string $key, int $row) use (&$build, &$rows, &$placed, $children, $sites): void {
                if (isset($placed[$key])) {
                    return;
                }
                $placed[$key] = true;
                $site = $sites[$key];
                if (!$site['hidden']) {
                    $rows[$row]['sites'][] = $site;
                }
                foreach ($children['site:' . $key] ?? [] as $index => $child) {
                    if ($index === 0 && !$site['hidden']) {
                        $build($child, $row);
                    } else {
                        $rows[] = ['from' => $site['name'] . ($site['hidden'] ? ' (hidden)' : ''), 'sites' => []];
                        $build($child, array_key_last($rows));
                    }
                }
            };
            foreach ($children['local:' . $sourceKey] ?? [] as $head) {
                $rows[] = ['from' => null, 'sites' => []];
                $build($head, array_key_last($rows));
            }
            $pipelines[] = [
                'source' => $source,
                'rows' => array_values(array_filter($rows, static fn (array $row): bool => $row['sites'] !== [])),
            ];
        }

        return [
            'pipelines' => $pipelines,
            'unconnected' => array_values(array_filter($sites, static fn (array $site): bool => !isset($placed[$site['key']]) && !$site['hidden'])),
            'hidden' => array_values(array_filter($sites, static fn (array $site): bool => $site['hidden'])),
        ];
    }

    /**
     * Sites per local for the Sites page, in pipeline order, hidden ones included. Each entry
     * is ['site', 'from' (what it gets code from), 'step', 'level']: a site's first follower
     * continues its line, any other follower starts a branch one level in. Sites that don't
     * lead back to a local go under 'unconnected'.
     *
     * @return array{locals: array<string, list<array>>, unconnected: list<array>}
     */
    public static function bySource(): array
    {
        $sites = self::all();
        $children = [];
        foreach ($sites as $key => $site) {
            $children[$site['source']][] = $key;
        }
        $placed = [];
        $locals = [];
        foreach (Sources::all() as $sourceKey => $source) {
            $entries = [];
            $add = static function (string $key, string $from, int $step, int $level) use (&$add, &$entries, &$placed, $children, $sites): void {
                if (isset($placed[$key])) {
                    return;
                }
                $placed[$key] = true;
                $entries[] = ['site' => $sites[$key], 'from' => $from, 'step' => $step, 'level' => $level];
                foreach ($children['site:' . $key] ?? [] as $index => $child) {
                    $add($child, $sites[$key]['name'], $step + 1, $level + ($index > 0 ? 1 : 0));
                }
            };
            foreach ($children['local:' . $sourceKey] ?? [] as $head) {
                $add($head, 'Local ' . Sources::label($source), 1, 0);
            }
            $locals[$sourceKey] = $entries;
        }
        return ['locals' => $locals, 'unconnected' => array_values(array_diff_key($sites, $placed))];
    }

    /** Sites in pipeline order (for lists): every site comes after the site it gets code from. */
    public static function ordered(): array
    {
        $sites = self::all();
        $ordered = [];
        $add = static function (string $ref) use (&$add, &$ordered, $sites): void {
            foreach ($sites as $key => $site) {
                if ($site['source'] === $ref && !isset($ordered[$key])) {
                    $ordered[$key] = $site;
                    $add('site:' . $key);
                }
            }
        };
        foreach (array_keys(Sources::all()) as $sourceKey) {
            $add('local:' . $sourceKey);
        }
        return $ordered + $sites;
    }

    /** Changes where a site gets its code from (dashboard dropdown). Returns an error or null. */
    public static function setSource(string $key, string $source): ?string
    {
        $sites = self::all();
        if (!isset($sites[$key])) {
            return 'Site not found.';
        }
        if (!self::isValidSource($sites, $source, $key)) {
            return 'That choice would not connect the site to a local.';
        }
        if (RunStore::activeRunFor($key) !== null) {
            return "{$sites[$key]['name']} has an open run. Finish or cancel it first.";
        }
        $sites[$key]['source'] = $source;
        self::write($sites);
        return null;
    }

    public static function setHidden(string $key, bool $hidden): void
    {
        $sites = self::all();
        if (isset($sites[$key])) {
            $sites[$key]['hidden'] = $hidden;
            self::write($sites);
        }
    }

    /**
     * Validates and saves a site. $originalKey is null when adding.
     * Returns [errors, site]; nothing is saved when there are errors.
     * $passwordLater lets an FTP site be saved without its password (the assistant never
     * handles passwords; the user adds it on the site's page).
     */
    public static function save(array $input, ?string $originalKey, bool $passwordLater = false): array
    {
        $sites = self::all();
        $existing = $originalKey !== null ? ($sites[$originalKey] ?? null) : null;
        if ($originalKey !== null && $existing === null) {
            return [['name' => 'This site no longer exists.'], self::blank()];
        }

        $site = [
            'key' => $originalKey ?? strtolower(trim((string) ($input['key'] ?? ''))),
            'name' => trim((string) ($input['name'] ?? '')),
            'type' => in_array($input['type'] ?? '', self::TYPES, true) ? $input['type'] : 'ftp',
            'source' => (string) ($input['source'] ?? ''),
            'production' => !empty($input['production']),
            'hidden' => $existing['hidden'] ?? false,
            'host' => trim((string) ($input['host'] ?? '')),
            'port' => (int) ($input['port'] ?? 21),
            'username' => trim((string) ($input['username'] ?? '')),
            'password' => (string) ($input['password'] ?? ''),
            'root' => rtrim('/' . trim(trim((string) ($input['root'] ?? '')), '/'), '/') . '/',
            'verify_tls' => !empty($input['verify_tls']),
            'connections' => (int) ($input['connections'] ?? 4),
            'ssh_host' => trim((string) ($input['ssh_host'] ?? '')),
            'ssh_port' => (int) ($input['ssh_port'] ?? 22),
            'ssh_user' => trim((string) ($input['ssh_user'] ?? '')),
            'ssh_key' => trim((string) ($input['ssh_key'] ?? '')),
            'ssh_root' => rtrim(trim((string) ($input['ssh_root'] ?? '')), '/'),
            'ssh_php' => trim((string) ($input['ssh_php'] ?? '')) ?: 'php',
            'path' => rtrim(trim((string) ($input['path'] ?? '')), '\\/'),
            'url' => rtrim(trim((string) ($input['url'] ?? '')), '/'),
            'check_path' => trim((string) ($input['check_path'] ?? '')),
            'post_commands' => trim(implode("\n", array_filter(array_map('trim', preg_split('/\r?\n/', (string) ($input['post_commands'] ?? '')) ?: []), 'strlen'))),
            'db_name' => trim((string) ($input['db_name'] ?? '')),
            'db_user' => trim((string) ($input['db_user'] ?? '')),
            'db_password' => (string) ($input['db_password'] ?? ''),
            'db_host' => trim((string) ($input['db_host'] ?? '')) ?: 'localhost',
            'db_dump' => trim((string) ($input['db_dump'] ?? '')) ?: 'mysqldump',
            'db_method' => isset(Database::METHODS[$input['db_method'] ?? '']) ? $input['db_method'] : 'server',
            'db_port' => (int) ($input['db_port'] ?? 3306),
            'db_tls' => !empty($input['db_tls']),
        ];
        // A form or chat that doesn't show the database fields (its speed-ups off) keeps them as they were.
        if (!array_key_exists('db_name', $input) && $existing !== null) {
            foreach (['db_name', 'db_user', 'db_password', 'db_host', 'db_dump'] as $field) {
                $site[$field] = $existing[$field] ?? self::BLANK[$field];
            }
        }
        if (!array_key_exists('db_method', $input) && $existing !== null) {
            foreach (['db_method', 'db_port', 'db_tls'] as $field) {
                $site[$field] = $existing[$field] ?? self::BLANK[$field];
            }
        }
        if ($site['password'] === '' && $existing !== null) {
            $site['password'] = $existing['password'];
        }
        if (!empty($input['db_password_remove'])) {
            $site['db_password'] = '';
        } elseif ($site['db_password'] === '' && $existing !== null) {
            $site['db_password'] = $existing['db_password'] ?? '';
        }

        $errors = [];
        $commands = $site['post_commands'] === '' ? [] : explode("\n", $site['post_commands']);
        if (count($commands) > 10 || array_filter($commands, static fn (string $c): bool => strlen($c) > 500) !== []) {
            $errors['post_commands'] = 'Up to 10 commands of up to 500 characters each.';
        }
        if ($site['db_name'] !== '' && !preg_match('/^[\w$-]{1,64}$/', $site['db_name'])) {
            $errors['db_name'] = 'Enter the database name (letters, numbers, _ $ or -).';
        }
        if ($site['db_name'] !== '' && !preg_match('/^[\w.@$-]{1,80}$/', $site['db_user'])) {
            $errors['db_user'] = 'Enter the database user.';
        }
        if (!preg_match('/^[\w.:-]{1,253}$/', $site['db_host'])) {
            $errors['db_host'] = 'Enter the database host, usually localhost.';
        }
        if ($site['db_port'] < 1 || $site['db_port'] > 65535) {
            $errors['db_port'] = 'Enter a port between 1 and 65535 (MySQL: usually 3306).';
        }
        if ($site['db_name'] !== '' && $site['db_method'] === 'server' && $site['type'] === 'ftp') {
            $errors['db_method'] = 'FTP sites can\'t run programs on the server: choose a direct connection or the helper file.';
        }
        if ($site['db_name'] !== '' && $site['db_method'] === 'helper' && $site['url'] === '') {
            $errors['db_method'] = 'The helper file needs the site address (below), pointing at the folder the files go to.';
        }
        // The dump command is typed by the user only; it may hold a path with spaces and quotes, but nothing that chains commands.
        if (preg_match('/[;&|<>`$\r\n]/', $site['db_dump'])) {
            $errors['db_dump'] = 'Enter only the mysqldump program (a path is fine), without ; & | < > or $.';
        }
        if (!preg_match('/^[a-z0-9][a-z0-9-]{1,39}$/', $site['key'])) {
            $errors['key'] = 'Use 2 to 40 lowercase letters, numbers or dashes.';
        } elseif ($originalKey === null && isset($sites[$site['key']])) {
            $errors['key'] = 'Another site already uses this key.';
        }
        if ($site['name'] === '') {
            $errors['name'] = 'Enter a name.';
        }
        if (!self::isValidSource($sites, $site['source'], $site['key'])) {
            $errors['source'] = 'Choose where this site gets its code from.';
        } elseif ($existing !== null && $existing['source'] !== $site['source'] && RunStore::activeRunFor($site['key']) !== null) {
            $errors['source'] = 'This site has an open run. Finish it before changing where it gets code from.';
        }

        if ($site['type'] === 'folder') {
            if ($site['path'] === '' || !is_dir($site['path'])) {
                $errors['path'] = 'Folder not found.';
            } elseif (!isset($errors['source']) && self::isInsideOwnLocal($site)) {
                $errors['path'] = 'This folder is inside the repository this site gets its code from. Deploying here would overwrite your working files. Use a separate copy.';
            }
        } elseif ($site['type'] === 'ssh') {
            if (!preg_match('/^[a-z0-9][a-z0-9.-]*$/i', $site['ssh_host'])) {
                $errors['ssh_host'] = 'Enter the SSH host name or IP address.';
            }
            if ($site['ssh_port'] < 1 || $site['ssh_port'] > 65535) {
                $errors['ssh_port'] = 'Enter a port between 1 and 65535.';
            }
            if (!preg_match('/^[a-z0-9_][a-z0-9_.-]*$/i', $site['ssh_user'])) {
                $errors['ssh_user'] = 'Enter the SSH username (letters, numbers, dots, dashes or underscores).';
            }
            if ($site['ssh_key'] !== '' && !is_file($site['ssh_key'])) {
                $errors['ssh_key'] = 'File not found.';
            }
            if ($site['ssh_root'] === '' || !preg_match('#^(/|~/)[\w./~-]*$#', $site['ssh_root']) || str_contains($site['ssh_root'], '..')) {
                $errors['ssh_root'] = 'Enter the folder that holds index.php, starting with / or ~/, for example ~/public_html/office.';
            }
            if (!preg_match('#^[\w./-]+$#', $site['ssh_php'])) {
                $errors['ssh_php'] = 'Enter a command without spaces, for example php or /usr/local/bin/php.';
            }
        } else {
            if (!preg_match('/^[a-z0-9][a-z0-9.-]*$/i', $site['host'])) {
                $errors['host'] = 'Enter the FTP host name or IP address.';
            }
            if ($site['connections'] < 1 || $site['connections'] > FtpTransport::MAX_CONNECTIONS) {
                $errors['connections'] = 'Enter a number from 1 to ' . FtpTransport::MAX_CONNECTIONS . '.';
            }
            if ($site['port'] < 1 || $site['port'] > 65535) {
                $errors['port'] = 'Enter a port between 1 and 65535.';
            }
            if ($site['username'] === '') {
                $errors['username'] = 'Enter the FTP username.';
            }
            if ($site['password'] === '' && !$passwordLater) {
                $errors['password'] = 'Enter the FTP password.';
            }
            if (str_contains($site['root'], '..')) {
                $errors['root'] = 'The folder cannot contain "..".';
            }
        }

        if ($site['url'] !== '' && (!filter_var($site['url'], FILTER_VALIDATE_URL) || !preg_match('#^https?://#', $site['url']))) {
            $errors['url'] = 'Enter the site address, starting with https://';
        } elseif ($site['url'] === '' && $site['type'] === 'ftp') {
            $errors['url'] = 'Enter the site address, starting with https://';
        }
        $checkPaths = array_filter(array_map('trim', preg_split('/[\s,]+/', $site['check_path']) ?: []));
        if (array_filter($checkPaths, static fn (string $path): bool => !str_starts_with($path, '/'))) {
            $errors['check_path'] = 'Start each page with /, for example /admin/authentication (several: separate them with commas).';
        }

        if (!$errors) {
            $sites[$site['key']] = $site;
            self::write($sites);
        }
        return [$errors, $site];
    }

    /** Returns an error message, or null when deleted. */
    public static function delete(string $key): ?string
    {
        $sites = self::all();
        foreach ($sites as $other) {
            if ($other['source'] === 'site:' . $key) {
                return "{$other['name']} gets its code from this site. Change that first.";
            }
        }
        if (RunStore::activeRunFor($key) !== null) {
            return 'This site has an open run. Finish or cancel it first.';
        }
        unset($sites[$key]);
        self::write($sites);
        return null;
    }

    /** The site and every site that gets code from it, directly or further down. */
    private static function subtree(string $key): array
    {
        $keys = [$key];
        for ($i = 0; $i < count($keys); $i++) {
            foreach (self::all() as $otherKey => $other) {
                if ($other['source'] === 'site:' . $keys[$i] && !in_array($otherKey, $keys, true)) {
                    $keys[] = $otherKey;
                }
            }
        }
        return $keys;
    }

    /** The source must lead, without a loop, to an existing local. */
    private static function isValidSource(array $sites, string $source, string $selfKey): bool
    {
        $seen = [];
        while (str_starts_with($source, 'site:')) {
            $key = substr($source, 5);
            if ($key === $selfKey || !isset($sites[$key]) || isset($seen[$key])) {
                return false;
            }
            $seen[$key] = true;
            $source = $sites[$key]['source'];
        }
        return str_starts_with($source, 'local:') && Sources::get(substr($source, 6)) !== null;
    }
}
