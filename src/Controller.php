<?php

declare(strict_types=1);

namespace DeployTool;

use DeployTool\Ai\Provider;

/** Dashboard, sites, locals and settings. Runs are in RunController. */
final class Controller
{
    public function handle(string $route): void
    {
        // Speed-ups "Chat with the assistant from Discord / Slack": keep their background processes running.
        Discord\Bridge::ensure();
        Slack\Bridge::ensure();
        Scheduler::ensure(); // server watch and uptime monitor
        match ($route) {
            'dashboard' => $this->dashboard(),
            'fetch' => $this->fetch(),
            'fetch-quiet' => $this->fetchQuiet(),
            'pull' => $this->pull(),
            'discord-test' => $this->discordTest(),
            'slack-test' => $this->slackTest(),
            'watch' => $this->watch(),
            'watch-check' => $this->watchCheck(),
            'watch-seen' => $this->watchSeen(),
            'commit-files' => $this->commitFiles(),
            'commit-diff' => $this->commitDiff(),
            'sites' => $this->sites(),
            'site-edit' => $this->siteEdit(),
            'site-save' => $this->siteSave(),
            'site-delete' => $this->siteDelete(),
            'site-status' => $this->siteStatus(),
            'db-test' => $this->dbTest(),
            'site-source' => $this->siteSource(),
            'site-hide' => $this->siteHide(),
            'source-edit' => $this->sourceEdit(),
            'source-save' => $this->sourceSave(),
            'source-delete' => $this->sourceDelete(),
            'protect-info' => $this->protectInfo(),
            'protect-add' => $this->protectAdd(),
            'settings' => $this->settings(),
            'settings-save' => $this->settingsSave(),
            'ai-models' => $this->aiModels(),
            'ai-test' => $this->aiTest(),
            'storage-save' => $this->storageSave(),
            'storage-browse' => $this->storageBrowse(),
            'cloud-test' => $this->cloudTest(),
            'cloud-backup-now' => $this->cloudBackupNow(),
            'cloud-list' => $this->cloudList(),
            'cloud-restore' => $this->cloudRestore(),
            'ssh-hostkey' => $this->sshHostKey(),
            'ssh-trust' => $this->sshTrust(),
            'login' => $this->login(),
            'logout' => $this->logout(),
            'security-save' => $this->securitySave(),
            'assistant', 'assistant-new', 'assistant-send', 'assistant-confirm', 'assistant-poll', 'assistant-stop', 'assistant-rename', 'assistant-delete' => (new AssistantController())->handle($route),
            default => (new RunController())->handle($route),
        };
    }

    private function dashboard(): void
    {
        // One local at a time: the one picked in the switcher, remembered in a cookie.
        $sources = Sources::all();
        $key = (string) ($_GET['local'] ?? $_COOKIE['dt_local'] ?? '');
        if (!isset($sources[$key])) {
            $key = (string) array_key_first($sources);
        } elseif (isset($_GET['local'])) {
            setcookie('dt_local', $key, ['expires' => time() + 365 * 86400, 'httponly' => true, 'samesite' => 'Lax']);
        }
        try {
            $local = LocalStatus::collect($sources[$key]);
        } catch (\RuntimeException $e) {
            $local = ['source' => $sources[$key], 'error' => $e->getMessage()];
        }

        $runs = RunStore::summaries();
        $openRuns = RunStore::open($runs);
        CloudBackup::maybeStart(); // the daily cloud backup, in the background, when one is due
        foreach ($openRuns as $run) {
            Worker::ensure($run); // picks up runs whose worker ended, for example after a restart
        }
        $layout = Sites::pipelines();
        $pipeline = current(array_filter($layout['pipelines'], static fn (array $p): bool => $p['source']['key'] === $key));
        $siteCounts = [];
        foreach ($layout['pipelines'] as $p) {
            $siteCounts[$p['source']['key']] = array_sum(array_map(static fn (array $row): int => count($row['sites']), $p['rows']));
        }
        View::render('dashboard', [
            'page' => 'dashboard',
            'sources' => $sources,
            'siteCounts' => $siteCounts,
            'local' => $local,
            'pipeline' => $pipeline,
            'layout' => $layout,
            'stats' => Activity::forSource($runs, $key),
            'nameMissing' => Settings::get('deployer_name') === '',
            'openRuns' => $openRuns,
        ], 'Dashboard');
    }

    private function fetch(): void
    {
        Http::requirePost();
        $source = Sources::get((string) ($_POST['source'] ?? ''));
        if ($source === null) {
            Http::deny(404, 'Local not found.');
        }
        try {
            Http::flash('success', Sources::fetch($source));
        } catch (\RuntimeException $e) {
            Http::flash('danger', $e->getMessage());
        }
        Http::redirect();
    }

    /**
     * Speed-up "Check GitHub in the background": the dashboard's own fetch, then the local's
     * card drawn again (JSON). Like Fetch, it changes no branch or file.
     */
    private function fetchQuiet(): void
    {
        Http::requirePost();
        session_write_close();
        $source = Sources::get((string) ($_POST['source'] ?? ''));
        if ($source === null || !Settings::on('feature_auto_fetch')) {
            Http::json(['ok' => false], 404);
        }
        $job = (string) ($_POST['job'] ?? '');
        if ($job === '' && Settings::on('feature_background_checks')) {
            Http::json(['pending' => true, 'job' => Checks::queue('fetch', ['source' => $source['key']])]);
        }
        $result = $job === '' ? Checks::run(['type' => 'fetch', 'args' => ['source' => $source['key']]]) : Checks::result($job);
        if ($result === null) {
            Http::json(['pending' => true, 'job' => $job]);
        }
        if (!$result['ok']) {
            Http::json(['ok' => false, 'error' => $result['error'] ?? '']);
        }
        try {
            Http::json(['ok' => true, 'html' => View::partial('local_card', ['local' => LocalStatus::collect($source)])]);
        } catch (\RuntimeException $e) {
            Http::json(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    /** Speed-up "Pull from GitHub": a fast-forward-only pull that stops on malware (CommitFiles::pull). */
    private function pull(): void
    {
        Http::requirePost();
        $source = Sources::get((string) ($_POST['source'] ?? ''));
        if ($source === null || !Settings::on('feature_git_pull')) {
            Http::deny(404, 'Local not found.');
        }
        try {
            Http::flash('success', CommitFiles::pull($source));
        } catch (\RuntimeException $e) {
            Http::flash('danger', $e->getMessage());
        }
        Http::redirect('local=' . urlencode($source['key']));
    }

    /** Speed-up "Watch servers for changes": a site's latest findings. */
    private function watch(): void
    {
        $site = Sites::get((string) ($_GET['site'] ?? ''));
        if ($site === null) {
            Http::deny(404, 'Site not found.');
        }
        View::render('watch', ['page' => 'dashboard', 'site' => $site, 'result' => ServerWatch::result($site['key'])], 'Server watch · ' . $site['name']);
    }

    /** "Check now" on the watch page (also works with the speed-up off, as a one-off look). */
    private function watchCheck(): void
    {
        Http::requirePost();
        $site = Sites::get((string) ($_POST['site'] ?? ''));
        if ($site === null) {
            Http::deny(404, 'Site not found.');
        }
        session_write_close();
        set_time_limit(300);
        ServerWatch::check($site); // a problem is saved with the result and shown on the page
        Http::redirect('r=watch&site=' . urlencode($site['key']));
    }

    private function watchSeen(): void
    {
        Http::requirePost();
        $key = (string) ($_POST['site'] ?? '');
        ServerWatch::markSeen($key);
        Http::redirect('r=watch&site=' . urlencode($key));
    }

    /**
     * Settings → Speed-ups → Discord → Test connection (JSON): the bot's name, whether it can
     * read the channel, and the link that adds the bot to a server. Uses the token typed in
     * the field, or the saved one when it's blank. Nothing is saved.
     */
    private function discordTest(): void
    {
        Http::requirePost();
        session_write_close();
        $token = trim((string) ($_POST['token'] ?? '')) ?: Settings::get('discord_bot_token');
        $channel = trim((string) ($_POST['channel'] ?? ''));
        if ($token === '') {
            Http::json(['ok' => false, 'error' => 'Paste the bot token first.']);
        }
        $api = new Discord\Api($token);
        try {
            $me = $api->me();
        } catch (\RuntimeException $e) {
            Http::json(['ok' => false, 'error' => $e->getMessage()]);
        }
        // View Channel, Send Messages, Add Reactions, Read Message History, Create Public Threads, Send Messages in Threads.
        $invite = 'https://discord.com/oauth2/authorize?' . http_build_query(['client_id' => $me['id'], 'scope' => 'bot', 'permissions' => '309237713984']);
        $answer = ['ok' => true, 'bot' => (string) ($me['username'] ?? 'bot'), 'invite' => $invite];
        if ($channel !== '') {
            try {
                $found = $api->channel($channel);
                $answer['channel'] = '#' . (string) ($found['name'] ?? $channel);
            } catch (\RuntimeException $e) {
                $answer['ok'] = false;
                $answer['error'] = $e->getMessage() . ' Add the bot to your server with the link below, then test again.';
            }
        }
        Http::json($answer);
    }

    /**
     * Settings → Speed-ups → Slack → Test connection (JSON): the bot's name, whether it is in
     * the channel, and whether the app-level token can open a Socket Mode connection. Uses the
     * tokens typed in the fields, or the saved ones when blank. Nothing is saved.
     */
    private function slackTest(): void
    {
        Http::requirePost();
        session_write_close();
        $bot = trim((string) ($_POST['token'] ?? '')) ?: Settings::get('slack_bot_token');
        $app = trim((string) ($_POST['app_token'] ?? '')) ?: Settings::get('slack_app_token');
        $channel = strtoupper(trim((string) ($_POST['channel'] ?? '')));
        if ($bot === '' || $app === '') {
            Http::json(['ok' => false, 'error' => 'Paste both tokens first: the bot token (xoxb-…) and the app-level token (xapp-…).']);
        }
        $api = new Slack\Api($bot, $app);
        try {
            $me = $api->whoAmI();
            $answer = ['ok' => true, 'bot' => (string) ($me['user'] ?? 'bot') . (isset($me['team']) ? ' in ' . $me['team'] : '')];
            $api->socketUrl(); // proves the app-level token and that Socket Mode is on
            if ($channel !== '') {
                $info = $api->channel($channel);
                $answer['channel'] = '#' . (string) ($info['name'] ?? $channel);
                if (array_key_exists('is_member', $info) && !$info['is_member']) {
                    $answer['ok'] = false;
                    $answer['error'] = "The bot is not in {$answer['channel']} yet: type /invite @{$me['user']} in that channel, then test again.";
                }
            }
        } catch (\RuntimeException $e) {
            Http::json(['ok' => false, 'error' => $e->getMessage()]);
        }
        Http::json($answer);
    }

    /** Speed-up "Files of each commit": the commits from..to with their file trees (HTML part). */
    private function commitFiles(): void
    {
        [$source, $git] = $this->commitSource();
        $to = self::commitParam($git, 'to');
        $from = isset($_GET['from']) ? self::commitParam($git, 'from') : null;
        try {
            $data = CommitFiles::between($git, $from, $to);
            echo View::partial('commit_files', ['source' => $source['key'], 'commitData' => $data, 'fromGiven' => $from !== null]);
        } catch (\RuntimeException $e) {
            echo '<p class="error-text">' . e($e->getMessage()) . '</p>';
        }
        exit;
    }

    /** One file's changes in one commit (HTML part, opened under the file in the tree). */
    private function commitDiff(): void
    {
        [, $git] = $this->commitSource();
        $sha = self::commitParam($git, 'sha');
        $path = (string) ($_GET['path'] ?? '');
        if (!in_array($path, array_column(CommitFiles::filesOf($git, $sha), 1), true)) {
            Http::deny(404, 'That file is not part of this commit.');
        }
        // Never read malware into this computer's temp files, where Defender would flag it.
        if (Safety::malwareFindings($git, $sha) !== []) {
            echo '<p class="error-text">This commit has malware markers, so its changes are not opened here.</p>';
            exit;
        }
        $diff = CommitFiles::diff($git, $sha, $path);
        if ($diff['binary']) {
            echo '<p class="meta">A binary file (an image, font or archive): its changes can\'t be shown as text.</p>';
        } elseif ($diff['rows'] === []) {
            echo '<p class="meta">No changes in the text (only the file\'s permissions changed).</p>';
        } else {
            echo '<p class="meta commit-diff-stats"><span class="added">+' . $diff['added'] . '</span> <span class="removed">−' . $diff['removed'] . '</span></p>'
                . View::partial('diff_unified', ['rows' => $diff['rows']]);
        }
        exit;
    }

    /** @return array{0: array, 1: Git} the local named in ?source=, for the commit file views */
    private function commitSource(): array
    {
        session_write_close();
        $source = Sources::get((string) ($_GET['source'] ?? ''));
        if ($source === null || !Settings::on('feature_commit_files')) {
            Http::deny(404, 'Local not found.');
        }
        return [$source, Sources::git($source)];
    }

    /** A full commit sha from the query string that the local's repository has. */
    private static function commitParam(Git $git, string $name): string
    {
        $sha = (string) ($_GET[$name] ?? '');
        if (preg_match('/^[0-9a-f]{40}$/', $sha) !== 1 || $git->resolve($sha) === null) {
            Http::deny(404, 'That commit is not in this local\'s repository.');
        }
        return $sha;
    }

    private function sites(): void
    {
        View::render('sites', [
            'page' => 'sites',
            'tree' => Sites::bySource(),
            'saved' => Sites::isSaved(),
            'sources' => Sources::all(),
        ], 'Sites');
    }

    private function siteEdit(): void
    {
        $key = isset($_GET['key']) ? (string) $_GET['key'] : null;
        $site = $key === null ? Sites::blank() : Sites::get($key);
        if ($site === null) {
            Http::deny(404, 'Site not found.');
        }
        if ($key === null && isset($_GET['source']) && array_key_exists((string) $_GET['source'], Sites::sourceOptions(null))) {
            $site['source'] = (string) $_GET['source'];
        }
        $this->renderSiteForm($site, [], $key);
    }

    private function siteSave(): void
    {
        Http::requirePost();
        $originalKey = ($_POST['original_key'] ?? '') !== '' ? (string) $_POST['original_key'] : null;
        [$errors, $site] = Sites::save($_POST, $originalKey);
        if ($errors) {
            $this->renderSiteForm($site, $errors, $originalKey);
            return;
        }
        Http::flash('success', "{$site['name']} saved.");
        if (($warning = Sites::checkoutWarning($site)) !== null) {
            Http::flash('warning', $warning);
        }
        Http::redirect('r=sites');
    }

    private function siteDelete(): void
    {
        Http::requirePost();
        $error = Sites::delete((string) ($_POST['key'] ?? ''));
        Http::flash($error === null ? 'success' : 'danger', $error ?? 'Site deleted.');
        Http::redirect('r=sites');
    }

    /** Dashboard dropdown: where a site gets its code from. */
    private function siteSource(): void
    {
        Http::requirePost();
        $key = (string) ($_POST['key'] ?? '');
        $error = Sites::setSource($key, (string) ($_POST['source'] ?? ''));
        $site = Sites::get($key);
        Http::flash($error === null ? 'success' : 'danger', $error ?? "{$site['name']} now gets its code from " . Sites::sourceLabel($site) . '.');
        Http::redirect();
    }

    private function siteHide(): void
    {
        Http::requirePost();
        Sites::setHidden((string) ($_POST['key'] ?? ''), ($_POST['hidden'] ?? '') === '1');
        Http::redirect();
    }

    /** JSON for the dashboard cards and the "Test connection" button. Read-only. */
    private function siteStatus(): void
    {
        Http::requireToken();
        session_write_close();
        $site = Sites::get((string) ($_GET['site'] ?? ''));
        if ($site === null) {
            Http::json(['ok' => false, 'error' => 'Unknown site.'], 404);
        }
        $sourceCommit = (string) ($_GET['source_commit'] ?? '');
        $sourceCommit = preg_match('/^[0-9a-f]{40}$/', $sourceCommit) ? $sourceCommit : null;
        $check = ['type' => 'site', 'args' => ['site' => $site['key'], 'source_commit' => $sourceCommit]];

        $job = (string) ($_GET['job'] ?? '');
        if ($job === '' && Settings::on('feature_background_checks')) {
            Http::json(['pending' => true, 'job' => Checks::queue('site', $check['args'])]);
        }
        $status = $job === '' ? Checks::run($check) : Checks::result($job);
        if ($status === null) {
            Http::json(['pending' => true, 'job' => $job]);
        }
        Http::json([
            'ok' => $status['ok'],
            'commit' => $status['state']['commit'] ?? null,
            'html' => View::partial('site_status', ['site' => $site, 'status' => $status]),
        ]);
    }

    /** Speed-up "Run SQL with a deploy": the site page's "Test database" button (JSON). Read-only. */
    private function dbTest(): void
    {
        Http::requirePost();
        session_write_close();
        $site = Sites::get((string) ($_POST['site'] ?? ''));
        if ($site === null || !Settings::on('feature_run_sql')) {
            Http::json(['ok' => false, 'message' => 'Unknown site.'], 404);
        }
        if (trim((string) $site['db_name']) === '' || !Database::reachable($site)) {
            Http::json(['ok' => false, 'message' => 'Save a database name with "Direct connection" or "Helper file" first.']);
        }
        try {
            Http::json(['ok' => true, 'message' => Database::test($site)]);
        } catch (\RuntimeException $e) {
            Http::json(['ok' => false, 'message' => $e->getMessage()]);
        }
    }

    private function sourceEdit(): void
    {
        $key = isset($_GET['key']) ? (string) $_GET['key'] : null;
        $source = $key === null ? Sources::blank() : Sources::get($key);
        if ($source === null) {
            Http::deny(404, 'Local not found.');
        }
        $this->renderSourceForm($source, [], $key);
    }

    private function sourceSave(): void
    {
        Http::requirePost();
        $originalKey = ($_POST['original_key'] ?? '') !== '' ? (string) $_POST['original_key'] : null;
        [$errors, $source] = Sources::save($_POST, $originalKey);
        if ($errors) {
            $this->renderSourceForm($source, $errors, $originalKey);
            return;
        }
        Http::flash('success', "Local {$source['name']} saved.");
        Http::redirect('r=source-edit&key=' . urlencode($source['key'])); // stay, to keep adjusting protected paths
    }

    private function sourceDelete(): void
    {
        Http::requirePost();
        $error = Sources::delete((string) ($_POST['key'] ?? ''));
        Http::flash($error === null ? 'success' : 'danger', $error ?? 'Local deleted.');
        Http::redirect('r=sites');
    }

    /** The folder picker on the local form: folders, rule counts, server-only folders (JSON). */
    private function protectInfo(): void
    {
        Http::requirePost();
        session_write_close();
        $key = (string) ($_POST['original_key'] ?? '');
        $source = [
            'repo_path' => rtrim(trim((string) ($_POST['repo_path'] ?? '')), '\\/'),
            'branch' => trim((string) ($_POST['branch'] ?? '')),
            'extra_protected' => (string) ($_POST['extra_protected'] ?? ''),
        ];
        if ($source['repo_path'] === '' || !is_dir($source['repo_path'])) {
            Http::json(['ok' => false, 'error' => 'Enter the repository folder to see its folders.']);
        }
        try {
            Http::json(ProtectPicker::info($source, Sources::get($key) !== null ? $key : null));
        } catch (\RuntimeException $e) {
            Http::json(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    /** "Protect" on a compare result: adds the rule to the local the compare used. */
    private function protectAdd(): void
    {
        Http::requirePost();
        $run = RunStore::load((string) ($_POST['id'] ?? ''));
        $source = RunStore::source($run);
        $rule = (string) ($_POST['rule'] ?? '');
        try {
            Sources::addProtected($source['key'], $rule);
            Http::flash('success', "Protected $rule for {$source['name']}: it is never uploaded, deleted or read on its sites.");
        } catch (\RuntimeException $e) {
            Http::flash('danger', $e->getMessage());
        }
        Http::redirect('r=run&id=' . urlencode($run['id']) . '&open=extra#extra');
    }

    private function settings(): void
    {
        $this->renderSettings(Settings::all(), [], Ai::settings(), self::settingsTab($_GET['tab'] ?? null), CloudBackup::settings());
    }

    private function settingsSave(): void
    {
        Http::requirePost();
        $posted = array_map(static fn ($value): string => is_string($value) ? $value : '', $_POST);
        // Every section is checked before anything is saved, so all mistakes show at once.
        [$ai, $errors] = Ai::allowed() ? Ai::fromInput($_POST) : [Ai::settings(), []];
        [$cloud, $cloudErrors] = CloudBackup::fromInput($_POST);
        $errors += $cloudErrors + Settings::save($_POST, false);
        if ($errors) {
            // Open the section with the first mistake, unless the one in view has one too.
            $tab = self::settingsTab($_POST['tab'] ?? null);
            $tabs = array_map([Settings::class, 'tabOf'], array_keys($errors));
            $this->renderSettings(array_merge(Settings::all(), $posted), $errors, $ai, in_array($tab, $tabs, true) ? $tab : $tabs[0], $cloud);
            return;
        }
        Settings::save($_POST);
        CloudBackup::save($cloud);
        if (Ai::allowed()) {
            Ai::save($ai);
        }
        Http::flash('success', 'Settings saved.');
        Http::redirect('r=settings&tab=' . self::settingsTab($_POST['tab'] ?? null));
    }

    private static function settingsTab(mixed $tab): string
    {
        return in_array($tab, Settings::TABS, true) ? $tab : 'general';
    }

    /** Settings page: the provider's model list, for the form's current (unsaved) AI fields. */
    private function aiModels(): void
    {
        $this->aiCall(static fn (Provider $provider): array => ['models' => $provider->models()]);
    }

    /** Settings page: one test request with the form's current (unsaved) AI fields. */
    private function aiTest(): void
    {
        $this->aiCall(static fn (Provider $provider): array => $provider->test());
    }

    private function aiCall(callable $call): never
    {
        Http::requirePost();
        if (!Ai::allowed()) {
            Http::json(['ok' => false, 'error' => 'The AI assistant is turned off in .env.'], 404);
        }
        [$settings] = Ai::fromInput($_POST);
        try {
            Http::json(['ok' => true] + $call(new Provider($settings)));
        } catch (\RuntimeException $e) {
            Http::json(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    private function renderSiteForm(array $site, array $errors, ?string $originalKey): void
    {
        View::render('site_edit', [
            'page' => 'sites',
            'site' => $site,
            'errors' => $errors,
            'originalKey' => $originalKey,
            'sourceOptions' => Sites::sourceOptions($originalKey),
        ], $originalKey === null ? 'Add site' : 'Edit site');
    }

    private function renderSourceForm(array $source, array $errors, ?string $originalKey): void
    {
        View::render('source_edit', [
            'page' => 'sites',
            'source' => $source,
            'errors' => $errors,
            'originalKey' => $originalKey,
        ], $originalKey === null ? 'Add local' : 'Edit local');
    }

    private function renderSettings(array $values, array $errors, array $ai, string $tab, array $cloud): void
    {
        View::render('settings', [
            'page' => 'settings',
            'tab' => $tab,
            'cloud' => $cloud,
            'cloudSaved' => CloudBackup::settings(),
            'values' => $values,
            'errors' => $errors,
            'aiAllowed' => Ai::allowed(),
            'ai' => $ai,
            'aiKeySaved' => Ai::settings()['api_key'] !== '',
            'gitBinary' => Settings::gitBinary($values['git_path'] ?? ''),
            'phpBinary' => Settings::phpBinary($values['php_path'] ?? ''),
            'sshBinary' => Settings::sshBinary($values['ssh_path'] ?? ''),
            'storage' => $this->storageSummary(),
            'security' => [
                'password' => Auth::enabled(),
                'secrets' => Secrets::status(),
                'unreadable' => Secrets::$unreadable,
                'exposure' => JsonStore::read('exposure'),
            ],
        ], 'Settings');
    }

    /** Where the tool keeps its data, and how much of it there is, for the Settings page. */
    private function storageSummary(): array
    {
        $backups = glob(STORAGE_DIR . '/backups/*.zip') ?: [];
        return [
            'dir' => StorageLocation::display(STORAGE_DIR),
            'default' => StorageLocation::display(DEFAULT_STORAGE_DIR),
            'isDefault' => StorageLocation::isDefault(),
            'fromEnv' => StorageLocation::fromEnvironment(),
            'missing' => STORAGE_MISSING,
            'bytes' => self::storageBytes(),
            'runs' => count(glob(RunStore::dir() . '/*.json') ?: []),
            'backups' => count($backups),
            'backupBytes' => array_sum(array_map('filesize', $backups)),
        ];
    }

    /** The data folder's size, counted at most every 10 minutes: walking every run and backup file slowed every Settings visit. */
    private static function storageBytes(): int
    {
        $file = STORAGE_DIR . '/cache/storage-size.json';
        $cached = is_file($file) && filemtime($file) > time() - 600 ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_int($cached['bytes'] ?? null)) {
            $cached = ['bytes' => StorageLocation::size(STORAGE_DIR)];
            JsonStore::writeFile($file, $cached);
        }
        return $cached['bytes'];
    }

    /** Settings → Storage: switch the data folder (or back to storage/ here). */
    private function storageSave(): void
    {
        Http::requirePost();
        $useDefault = ($_POST['storage_mode'] ?? '') === 'default';
        $path = trim((string) ($_POST['storage_path'] ?? ''));
        try {
            if (!$useDefault && $path === '') {
                throw new \RuntimeException('Choose a folder, or pick "storage folder next to the tool".');
            }
            $from = StorageLocation::display(STORAGE_DIR);
            StorageLocation::change($useDefault ? null : $path, ($_POST['storage_copy'] ?? '') === '1');
            Http::flash('success', 'The tool now keeps its data in ' . StorageLocation::display($useDefault ? DEFAULT_STORAGE_DIR : $path)
                . ". The old folder ($from) was left as it is; delete it yourself once you're sure.");
            if (!$useDefault && ($warning = StorageLocation::warning($path)) !== null) {
                Http::flash('warning', $warning);
            }
        } catch (\RuntimeException $e) {
            Http::flash('danger', $e->getMessage());
        }
        Http::redirect('r=settings&tab=storage');
    }

    /** Settings → Cloud backup: checks the bucket with the form's current (unsaved) fields. */
    private function cloudTest(): void
    {
        Http::requirePost();
        [$cloud, $errors] = CloudBackup::fromInput($_POST);
        $missing = array_intersect_key($errors, array_flip(['cloud_endpoint', 'cloud_bucket', 'cloud_region', 'cloud_access_key', 'cloud_secret_key']));
        if ($missing) {
            Http::json(['ok' => false, 'error' => reset($missing)]);
        }
        try {
            CloudBackup::test($cloud);
            Http::json(['ok' => true, 'message' => "Connected: the bucket {$cloud['bucket']} answers with these keys."]);
        } catch (\RuntimeException $e) {
            Http::json(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    /** Settings → Cloud backup: one backup now, with the saved settings. */
    private function cloudBackupNow(): void
    {
        Http::requirePost();
        session_write_close();
        set_time_limit(900);
        try {
            $result = CloudBackup::backup();
            Http::json(['ok' => true, 'message' => 'Backed up ' . $result['files'] . ' files (' . number_format($result['size'] / 1048576, 2) . ' MB, encrypted) as ' . basename($result['name']) . '.']);
        } catch (\RuntimeException $e) {
            Http::json(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    /** Settings → Cloud backup: the backups in the bucket. */
    private function cloudList(): void
    {
        Http::requirePost();
        try {
            Http::json(['ok' => true, 'backups' => array_map(static fn (array $b): array => [
                'key' => $b['key'],
                'name' => $b['name'],
                'size' => number_format($b['size'] / 1048576, 2) . ' MB',
                'when' => date('d M Y, H:i', $b['modified']) . ' · ' . ago($b['modified']),
            ], CloudBackup::list())]);
        } catch (\RuntimeException $e) {
            Http::json(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    private function cloudRestore(): void
    {
        Http::requirePost();
        set_time_limit(900);
        try {
            $result = CloudBackup::restore((string) ($_POST['key'] ?? ''), (string) ($_POST['passphrase'] ?? ''));
            Http::flash('success', "Restored {$result['files']} files from " . basename((string) $_POST['key']) . ". The data from before is in {$result['safety']}.");
        } catch (\RuntimeException $e) {
            Http::flash('danger', 'Not restored: ' . $e->getMessage());
        }
        Http::redirect('r=settings&tab=cloud');
    }

    /** Site page → Server key: the SSH server's key as it shows it now, to compare (JSON). */
    private function sshHostKey(): void
    {
        Http::requireToken();
        session_write_close();
        $site = Sites::get((string) ($_GET['site'] ?? ''));
        if ($site === null || $site['type'] !== 'ssh') {
            Http::json(['ok' => false, 'error' => 'Not an SSH site.'], 404);
        }
        try {
            $keys = HostKeys::scan($site['ssh_host'], (int) $site['ssh_port'], $site['ssh_user']);
            $trusted = array_column(HostKeys::trusted($site['ssh_host'], (int) $site['ssh_port']), 'fingerprint');
            Http::json(['ok' => true, 'keys' => array_map(static fn (array $key): array => [
                'type' => $key['type'],
                'fingerprint' => $key['fingerprint'],
                'trusted' => in_array($key['fingerprint'], $trusted, true),
            ], $keys)]);
        } catch (\RuntimeException $e) {
            Http::json(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    /** Site page → Server key: trusts the key with the fingerprint you compared. */
    private function sshTrust(): void
    {
        Http::requirePost();
        $site = Sites::get((string) ($_POST['site'] ?? ''));
        if ($site === null || $site['type'] !== 'ssh') {
            Http::deny(404, 'Not an SSH site.');
        }
        try {
            HostKeys::trust($site['ssh_host'], (int) $site['ssh_port'], (string) ($_POST['fingerprint'] ?? ''), $site['ssh_user']);
            Http::flash('success', "Trusted {$site['ssh_host']}'s SSH key. The tool now connects to it, and refuses any other key.");
        } catch (\RuntimeException $e) {
            Http::flash('danger', $e->getMessage());
        }
        Http::redirect('r=site-edit&key=' . urlencode($site['key']) . '#server-key');
    }

    /** The sign-in page (only when a password is set in Settings → Security). */
    private function login(): void
    {
        if (!Auth::enabled() || Auth::signedIn()) {
            Http::redirect(Auth::takeReturn());
        }
        $error = null;
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            Http::requirePost();
            $error = Auth::login((string) ($_POST['password'] ?? ''));
            if ($error === null) {
                Http::redirect(Auth::takeReturn());
            }
        }
        View::render('login', ['page' => 'login', 'error' => $error], 'Sign in');
    }

    private function logout(): void
    {
        Http::requirePost();
        Auth::logout();
        Http::redirect('r=login');
    }

    /** Settings → Security: set, change or remove the tool's password. */
    private function securitySave(): void
    {
        Http::requirePost();
        $remove = ($_POST['action'] ?? '') === 'remove';
        $error = Auth::change((string) ($_POST['current'] ?? ''), $remove ? null : (string) ($_POST['new'] ?? ''), (string) ($_POST['repeat'] ?? ''));
        Http::flash($error === null ? 'success' : 'danger', $error ?? ($remove
            ? 'Password removed. Anyone who can use this computer can open the tool again.'
            : 'Password saved. The tool now asks for it, and other browsers were signed out.'));
        Http::redirect('r=settings&tab=security');
    }

    /** Settings → Storage: folders for the picker. */
    private function storageBrowse(): void
    {
        Http::requireToken();
        try {
            Http::json(['ok' => true] + StorageLocation::browse((string) ($_GET['path'] ?? '')));
        } catch (\RuntimeException $e) {
            Http::json(['ok' => false, 'error' => $e->getMessage()]);
        }
    }
}
