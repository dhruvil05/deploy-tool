<?php
/**
 * Add or edit a site: basics, where it is and how to log in, and its web address.
 *
 * @var array $site
 * @var array $errors
 * @var ?string $originalKey
 * @var array $sourceOptions
 */

use DeployTool\FtpTransport;
use DeployTool\HostKeys;
use DeployTool\Http;
use DeployTool\Sites;

$hasError = static fn (string $field): string => isset($errors[$field]) ? ' has-error' : '';
$error = static fn (string $field): string => isset($errors[$field]) ? '<p class="error-text">' . e($errors[$field]) . '</p>' : '';
$type = $site['type'];
$types = [
    'ftp' => ['FTPS', 'A server you reach over FTP. Works with any host.'],
    'ssh' => ['SSH', 'Fastest: the server reads and writes files in batches. Needs SSH access.'],
    'folder' => ['Folder', 'A folder on this computer, for testing.'],
];
?>
<header class="card run-hero">
    <p class="run-hero-kind"><span class="run-kind kind-deploy">Site</span><?php if ($site['production']): ?><span class="badge badge-danger">Production</span><?php endif ?></p>
    <h1><?= $originalKey === null ? 'Add a site' : e($site['name']) ?></h1>
    <p class="meta">A site is where code gets deployed: a server or a test folder. It gets its code from a local or from another site.</p>
</header>

<?php if ($errors): ?>
    <div class="notice notice-danger">Some fields need a fix: they're marked below.</div>
<?php endif ?>

<form method="post" action="index.php?r=site-save" class="edit-grid" id="site-form" autocomplete="off">
    <input type="hidden" name="_csrf" value="<?= e(Http::csrfToken()) ?>">
    <input type="hidden" name="original_key" value="<?= e($originalKey ?? '') ?>">

    <div class="settings-col">
        <section class="card settings-card">
            <h2>Basics</h2>
            <div class="field-row">
                <div class="field<?= $hasError('name') ?>">
                    <label for="name">Name</label>
                    <input type="text" id="name" name="name" value="<?= e($site['name']) ?>" placeholder="Staging site" required>
                    <?= $error('name') ?>
                </div>
                <div class="field<?= $hasError('key') ?>">
                    <label for="key">Key</label>
                    <input type="text" id="key" name="key" value="<?= e($site['key']) ?>" placeholder="staging-site" <?= $originalKey !== null ? 'readonly' : 'required' ?>>
                    <?= $error('key') ?>
                </div>
            </div>
            <p class="help field-note">The key names backups and history, so it can't be changed later.</p>

            <div class="field<?= $hasError('source') ?>">
                <label for="source">Gets code from</label>
                <select id="source" name="source">
                    <?php foreach ($sourceOptions as $value => $label): ?>
                        <option value="<?= e($value) ?>" <?= $site['source'] === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach ?>
                </select>
                <p class="help">Staging gets your local branch. Prod gets exactly the commit that is on the staging site.</p>
                <?= $error('source') ?>
            </div>

            <label class="choice-tile toggle-tile">
                <input type="checkbox" name="production" value="1" <?= $site['production'] ? 'checked' : '' ?>>
                <strong>Production site</strong>
                <span>Deploys must be confirmed by typing the site key, and files removed in git are never deleted automatically.</span>
            </label>
        </section>

        <section class="card settings-card">
            <h2>Website</h2>
            <div class="field<?= $hasError('url') ?>">
                <label for="url">Site address</label>
                <input type="text" id="url" name="url" value="<?= e($site['url']) ?>" placeholder="https://">
                <p class="help">Used for the site check after a deploy and, on FTP sites, by the fingerprint compare. Optional for SSH and folder sites.</p>
                <?= $error('url') ?>
            </div>
            <div class="field<?= $hasError('check_path') ?>">
                <?php $smartChecks = \DeployTool\Settings::on('feature_smart_checks'); ?>
                <label for="check_path"><?= $smartChecks ? 'Check pages' : 'Check page' ?></label>
                <input type="text" id="check_path" name="check_path" value="<?= e($site['check_path']) ?>" placeholder="<?= $smartChecks ? '/login, /admin/dashboard' : '/login' ?>">
                <p class="help"><?= $smartChecks
                    ? 'Loaded before and after every deploy; each must answer HTTP 200 without PHP errors, and a page that breaks or gets much slower is named. Separate several with commas (up to 10). Blank skips the check.'
                    : 'Loaded after every deploy; it must answer HTTP 200 without PHP errors. Leave blank to skip the check.' ?></p>
                <?= $error('check_path') ?>
            </div>
        </section>
    </div>

    <div class="settings-col">
        <section class="card settings-card">
            <h2>Where the site is</h2>
            <div class="choice-tiles type-tiles" role="radiogroup" aria-label="Where the site is">
                <?php foreach ($types as $value => [$label, $help]): ?>
                    <label class="choice-tile">
                        <input type="radio" name="type" value="<?= e($value) ?>" class="js-site-type" <?= $type === $value ? 'checked' : '' ?>>
                        <strong><?= e($label) ?><?php if ($value === 'ssh'): ?> <span class="pill pill-success">fastest</span><?php endif ?></strong>
                        <span><?= e($help) ?></span>
                    </label>
                <?php endforeach ?>
            </div>

            <div class="js-type-group type-fields" data-type="ftp" <?= $type === 'ftp' ? '' : 'hidden' ?>>
                <div class="field-row">
                    <div class="field<?= $hasError('host') ?>">
                        <label for="host">FTP host</label>
                        <input type="text" id="host" name="host" value="<?= e($site['host']) ?>" placeholder="ftp.example.com">
                        <?= $error('host') ?>
                    </div>
                    <div class="field field-small<?= $hasError('port') ?>">
                        <label for="port">Port</label>
                        <input type="number" id="port" name="port" value="<?= (int) $site['port'] ?>" min="1" max="65535">
                        <?= $error('port') ?>
                    </div>
                </div>
                <div class="field-row">
                    <div class="field<?= $hasError('username') ?>">
                        <label for="username">Username</label>
                        <input type="text" id="username" name="username" value="<?= e($site['username']) ?>">
                        <?= $error('username') ?>
                    </div>
                    <div class="field<?= $hasError('password') ?>">
                        <label for="password">Password</label>
                        <input type="password" id="password" name="password" value="" autocomplete="new-password"
                               placeholder="<?= $site['password'] !== '' ? 'Saved. Blank keeps it.' : '' ?>">
                        <?= $error('password') ?>
                    </div>
                </div>
                <div class="field-row">
                    <div class="field<?= $hasError('root') ?>">
                        <label for="root">FTP folder</label>
                        <input type="text" id="root" name="root" value="<?= e($site['root']) ?>" placeholder="/">
                        <?= $error('root') ?>
                    </div>
                    <div class="field field-small<?= $hasError('connections') ?>">
                        <label for="connections">Connections</label>
                        <input type="number" id="connections" name="connections" value="<?= (int) $site['connections'] ?>" min="1" max="<?= FtpTransport::MAX_CONNECTIONS ?>">
                        <?= $error('connections') ?>
                    </div>
                </div>
                <p class="help field-note">The folder that holds index.php, counted from where the login lands (/ when it lands right in the app folder). Files go over this many connections side by side: 4 is safe on most hosts, 1 if the server limits connections.</p>
                <label class="checkbox">
                    <input type="checkbox" name="verify_tls" value="1" <?= $site['verify_tls'] ? 'checked' : '' ?>>
                    <span>Check the server's certificate</span>
                </label>
                <p class="help">Keep this on: without it, anyone between you and the server could pose as it and read the FTP password. Turn it off only when the host is an IP address, which no certificate can match.</p>
            </div>

            <div class="js-type-group type-fields" data-type="ssh" <?= $type === 'ssh' ? '' : 'hidden' ?>>
                <div class="field-row">
                    <div class="field<?= $hasError('ssh_host') ?>">
                        <label for="ssh_host">SSH host</label>
                        <input type="text" id="ssh_host" name="ssh_host" value="<?= e($site['ssh_host']) ?>">
                        <?= $error('ssh_host') ?>
                    </div>
                    <div class="field field-small<?= $hasError('ssh_port') ?>">
                        <label for="ssh_port">Port</label>
                        <input type="number" id="ssh_port" name="ssh_port" value="<?= (int) $site['ssh_port'] ?>" min="1" max="65535">
                        <?= $error('ssh_port') ?>
                    </div>
                </div>
                <div class="field<?= $hasError('ssh_user') ?>">
                    <label for="ssh_user">Username</label>
                    <input type="text" id="ssh_user" name="ssh_user" value="<?= e($site['ssh_user']) ?>">
                    <p class="help">On cPanel this is the cPanel account name, not an FTP sub-account.</p>
                    <?= $error('ssh_user') ?>
                </div>
                <div class="field<?= $hasError('ssh_key') ?>">
                    <label for="ssh_key">Private key file</label>
                    <input type="text" id="ssh_key" name="ssh_key" value="<?= e($site['ssh_key']) ?>" placeholder="C:\Users\you\.ssh\id_ed25519">
                    <p class="help">SSH sites log in with a key without a passphrase, never a password. Add its public half on the server (cPanel → SSH Access → Manage SSH Keys → Import, then Authorize). Blank uses your default key.</p>
                    <?= $error('ssh_key') ?>
                </div>
                <div class="field-row">
                    <div class="field<?= $hasError('ssh_root') ?>">
                        <label for="ssh_root">Folder on the server</label>
                        <input type="text" id="ssh_root" name="ssh_root" value="<?= e($site['ssh_root']) ?>" placeholder="~/public_html/office">
                        <?= $error('ssh_root') ?>
                    </div>
                    <div class="field field-small<?= $hasError('ssh_php') ?>">
                        <label for="ssh_php">PHP command</label>
                        <input type="text" id="ssh_php" name="ssh_php" value="<?= e($site['ssh_php']) ?>">
                        <?= $error('ssh_php') ?>
                    </div>
                </div>
                <p class="help field-note">The folder that holds index.php: a full path, or one starting with ~/ for your home folder. The PHP command runs the tool's small helper there; usually just php.</p>

                <?php $saved = $originalKey !== null ? Sites::get($originalKey) : null; ?>
                <div class="server-key" id="server-key">
                    <h3>Server key</h3>
                    <?php if ($saved === null || $saved['type'] !== 'ssh'): ?>
                        <p class="meta">Save the site first. Then check the server's SSH key here and trust it: the tool only connects to servers whose key you trusted.</p>
                    <?php else: ?>
                        <?php $trusted = HostKeys::trusted($saved['ssh_host'], (int) $saved['ssh_port']); ?>
                        <?php if ($trusted): ?>
                            <p class="meta">Trusted for <code><?= e(HostKeys::hostSpec($saved['ssh_host'], (int) $saved['ssh_port'])) ?></code>. The tool refuses to connect if the server shows any other key.</p>
                            <ul class="server-key-list">
                                <?php foreach ($trusted as $key): ?>
                                    <li><span class="badge badge-success">Trusted</span> <code><?= e($key['fingerprint']) ?></code> <span class="meta"><?= e($key['type']) ?></span></li>
                                <?php endforeach ?>
                            </ul>
                        <?php else: ?>
                            <p class="meta">Not trusted yet, so the tool won't connect. Look the key up, compare its fingerprint with the one your host shows (cPanel → SSH Access, or ask them), then trust it.</p>
                        <?php endif ?>
                        <div class="server-key-actions">
                            <button type="button" class="small js-hostkey-scan" data-site="<?= e($saved['key']) ?>" data-busy="Looking up…">Look up the server's key</button>
                            <span class="meta">Uses the saved host and port; save first if you changed them.</span>
                        </div>
                        <ul class="server-key-list js-hostkey-result" aria-live="polite"></ul>
                    <?php endif ?>
                </div>
            </div>

            <div class="js-type-group type-fields" data-type="folder" <?= $type === 'folder' ? '' : 'hidden' ?>>
                <div class="field<?= $hasError('path') ?>">
                    <label for="path">Folder</label>
                    <input type="text" id="path" name="path" value="<?= e($site['path']) ?>" placeholder="C:\deploy-test\staging">
                    <p class="help">A plain copy of the site's files, not a git folder. The tool treats it exactly like a server.</p>
                    <?= $error('path') ?>
                    <?php if (!isset($errors['path']) && ($warning = Sites::checkoutWarning($site)) !== null): ?>
                        <p class="warning-text"><?= e($warning) ?></p>
                    <?php endif ?>
                </div>
            </div>
        </section>

        <?php // Speed-ups "Commands after a deploy" (SSH and folder sites), "Database backup" and "Run SQL with a deploy". ?>
        <?php $postCommands = \DeployTool\Settings::on('feature_post_commands'); $dbBackup = \DeployTool\Settings::on('feature_db_backup'); $runSql = \DeployTool\Settings::on('feature_run_sql'); ?>
        <?php if ($postCommands): ?>
            <section class="card settings-card js-type-group" data-type="ssh folder" <?= in_array($type, ['ssh', 'folder'], true) ? '' : 'hidden' ?>>
                <h2>After a deploy</h2>
                <div class="field<?= $hasError('post_commands') ?>">
                    <label for="post_commands">Commands after a deploy <span class="optional">optional</span></label>
                    <textarea id="post_commands" name="post_commands" rows="3" class="mono-input" placeholder="composer install --no-dev --optimize-autoloader&#10;php artisan migrate --force"><?= e($site['post_commands']) ?></textarea>
                    <p class="help">One per line, run in the site's folder after the files are uploaded (SSH: on the server; folder: on this computer). Shown at every review; a failed one stops the run. Only you set these here: the AI assistant can't.</p>
                    <?= $error('post_commands') ?>
                </div>
            </section>
        <?php endif ?>
        <?php if ($dbBackup || $runSql): ?>
            <?php $dbSaved = ($site['db_password'] ?? '') !== ''; $method = \DeployTool\Database::method($site); ?>
            <section class="card settings-card<?= $runSql ? '' : ' js-type-group' ?>" <?= $runSql ? '' : 'data-type="ssh folder" ' . (in_array($type, ['ssh', 'folder'], true) ? '' : 'hidden') ?>>
                <h2>Database <span class="optional">optional</span></h2>
                <p class="help"><?= $runSql
                    ? 'With a database name, every deploy and match first backs it up, and the review lets you add SQL to run before or after the upload.'
                    : 'With a database name, every deploy and match first saves a mysqldump of it next to the file backup. The login goes to mysqldump privately, never on the command line.' ?></p>
                <?php if ($runSql): ?>
                    <div class="field<?= $hasError('db_method') ?>">
                        <label for="db_method">How the tool reaches it</label>
                        <select id="db_method" name="db_method">
                            <?php foreach (\DeployTool\Database::METHODS as $value => $label): ?>
                                <option value="<?= e($value) ?>"<?= $method === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach ?>
                        </select>
                        <p class="help"><strong>Direct:</strong> this computer connects to MySQL; the host must allow remote MySQL from your address (cPanel → Remote MySQL), and the host is the server's name or IP.
                            <strong>Helper file:</strong> for hosts that only allow MySQL from the server. A small PHP file goes up for each job, needs a one-time code, and deletes itself; the login is sent to it over HTTPS and never saved on the server. The host is as the server sees it, usually <code>localhost</code>. Needs the site address.</p>
                        <?= $error('db_method') ?>
                    </div>
                <?php endif ?>
                <div class="field-row">
                    <div class="field<?= $hasError('db_name') ?>">
                        <label for="db_name">Database name</label>
                        <input type="text" id="db_name" name="db_name" value="<?= e($site['db_name']) ?>" autocomplete="off">
                        <?= $error('db_name') ?>
                    </div>
                    <div class="field<?= $hasError('db_user') ?>">
                        <label for="db_user">User</label>
                        <input type="text" id="db_user" name="db_user" value="<?= e($site['db_user']) ?>" autocomplete="off">
                        <?= $error('db_user') ?>
                    </div>
                </div>
                <div class="field-row">
                    <div class="field<?= $hasError('db_password') ?>">
                        <label for="db_password">Password</label>
                        <input type="password" id="db_password" name="db_password" value="" autocomplete="new-password" placeholder="<?= $dbSaved ? 'Saved. Blank keeps it.' : '' ?>">
                        <?php if ($dbSaved): ?><label class="checkbox"><input type="checkbox" name="db_password_remove" value="1"> <span>Remove the saved password</span></label><?php endif ?>
                        <?= $error('db_password') ?>
                    </div>
                    <div class="field<?= $hasError('db_host') ?>">
                        <label for="db_host">Host</label>
                        <input type="text" id="db_host" name="db_host" value="<?= e($site['db_host']) ?>">
                        <?= $error('db_host') ?>
                    </div>
                </div>
                <?php if ($runSql): ?>
                    <div class="field-row">
                        <div class="field<?= $hasError('db_port') ?>">
                            <label for="db_port">Port</label>
                            <input type="number" id="db_port" name="db_port" value="<?= e((string) ($site['db_port'] ?? 3306)) ?>" min="1" max="65535">
                            <?= $error('db_port') ?>
                        </div>
                        <div class="field">
                            <p class="field-label">Encryption</p>
                            <label class="checkbox"><input type="checkbox" name="db_tls" value="1"<?= ($site['db_tls'] ?? true) ? ' checked' : '' ?>> <span>Use TLS for a direct connection</span></label>
                            <p class="help">Untick only if the host's MySQL has no TLS; the login and SQL then travel unencrypted.</p>
                        </div>
                    </div>
                <?php endif ?>
                <div class="field<?= $hasError('db_dump') ?>">
                    <label for="db_dump">mysqldump program</label>
                    <input type="text" id="db_dump" name="db_dump" value="<?= e($site['db_dump']) ?>" class="mono-input">
                    <p class="help"><?= $runSql ? 'Only for "mysqldump on the server". ' : '' ?>Usually just <code>mysqldump</code>. For a folder site on Laragon, the full path, e.g. <code>C:\laragon\bin\mysql\mysql-8.0\bin\mysqldump.exe</code>.</p>
                    <?= $error('db_dump') ?>
                </div>
                <?php if ($runSql && $originalKey !== null): ?>
                    <p><button type="button" class="small js-db-test" data-site="<?= e($originalKey) ?>">Test database</button>
                        <span class="meta js-db-test-result">Tests the saved settings: save your changes first.</span></p>
                <?php endif ?>
            </section>
        <?php endif ?>
    </div>

    <div class="save-bar">
        <span class="meta">Passwords stay on this computer, encrypted.</span>
        <a class="button" href="index.php?r=sites">Cancel</a>
        <button type="submit" class="primary">Save site</button>
    </div>
</form>
<?php // Server key → Trust: sends the fingerprint you compared (the server is asked again). ?>
<form method="post" action="index.php?r=ssh-trust" id="ssh-trust-form">
    <input type="hidden" name="_csrf" value="<?= e(Http::csrfToken()) ?>">
    <input type="hidden" name="site" value="<?= e((string) $originalKey) ?>">
    <input type="hidden" name="fingerprint" class="js-hostkey-fingerprint">
</form>
