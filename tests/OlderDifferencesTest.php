<?php

declare(strict_types=1);

use DeployTool\CompareRun;
use DeployTool\Git;
use DeployTool\JsonStore;
use DeployTool\RunStore;
use DeployTool\Settings;
use DeployTool\Sites;

/**
 * Speed-up "Tell new changes from older differences". A repo of A (base) and B (a.php changed,
 * new.php added, crlf.php only converted to Unix line endings); a folder site recorded on A whose
 * app/.htaccess was edited on the server, whose license file was never uploaded and whose old.php
 * got Windows line endings there: those are older differences, unrelated to B.
 *
 * @return array{0: string, 1: array<string, string>} the site folder and the commits by letter
 */
function olderSetup(?string $recorded = 'A', array $settings = []): array
{
    $repo = Tests::repo([
        ['base', ['index.php' => '1', 'a.php' => 'a1', 'app/.htaccess' => 'Require all denied', 'modules/x/.lic' => 'key', 'crlf.php' => "x\r\ny\r\n", 'old.php' => "p\n"]],
        ['feature', ['a.php' => 'a2', 'new.php' => 'n', 'crlf.php' => "x\ny\n"]],
    ]);
    $git = new Git($repo, Settings::gitBinary());
    $git->okRaw(['update-ref', 'refs/remotes/origin/main', 'HEAD']);
    $shas = ['A' => $git->resolve('HEAD~1'), 'B' => $git->resolve('HEAD')];
    $site = Tests::folder('site');
    foreach (['index.php' => '1', 'a.php' => 'a1', 'app/.htaccess' => 'Require all denied # server only', 'crlf.php' => "x\r\ny\r\n", 'old.php' => "p\r\n"] as $path => $contents) {
        @mkdir(dirname("$site/$path"), 0777, true);
        file_put_contents("$site/$path", $contents);
    }
    if ($recorded !== null) {
        @mkdir("$site/application/.deploy", 0777, true);
        file_put_contents("$site/application/.deploy/state.json", json_encode(['commit' => $shas[$recorded]]));
    }
    JsonStore::write('sources', ['shop' => ['key' => 'shop', 'name' => 'Shop', 'repo_path' => $repo, 'branch' => 'main', 'remote' => 'origin', 'extra_protected' => '']]);
    JsonStore::write('sites', ['stg' => ['key' => 'stg', 'name' => 'Staging', 'type' => 'folder', 'source' => 'local:shop', 'production' => false, 'path' => $site, 'url' => '', 'check_path' => '']]);
    JsonStore::write('settings', $settings + ['deployer_name' => 'Tester', 'background_runs' => '0']);
    return [$site, $shas];
}

function olderCompare(string $commit): array
{
    $run = scopedStep(CompareRun::create(Sites::get('stg'), $commit, 'fingerprint')['id']);
    check($run['status'] === 'done', 'the compare finishes: ' . ($run['error'] ?? $run['status']));
    return $run;
}

test('older differences: files no new commit changed are told apart, marked and unticked', function () {
    [, $shas] = olderSetup();
    $run = olderCompare($shas['B']);
    check($run['result']['differs'] === ['a.php', 'app/.htaccess'] && $run['result']['missing'] === ['modules/x/.lic', 'new.php'], 'four files don\'t match');
    check($run['result']['eol'] === ['crlf.php', 'old.php'], 'two files differ only in line endings');
    check($run['result']['older'] === ['base' => $shas['A'], 'commits' => 1, 'paths' => ['app/.htaccess', 'modules/x/.lic'], 'eol_new' => ['crlf.php']], 'the .htaccess edited on the server and the license never uploaded are older; crlf.php\'s line endings come from B');
    check(array_keys(CompareRun::olderIn($run)) === ['app/.htaccess', 'modules/x/.lic'], 'olderIn gives them as a set');
    check(array_keys(CompareRun::eolFromCommits($run)) === ['crlf.php'], 'eolFromCommits gives B\'s line-ending file');

    $html = DeployTool\View::partial('compare_result', ['run' => $run]);
    check(str_contains($html, '5 files on the server don\'t match the commit') && str_contains($html, '3 from the commit the server doesn\'t have yet (1 of them only line endings), 2 older differences'), 'the headline splits the five');
    check(str_contains($html, 'data-list="eol_new"') && str_contains($html, 'Line endings from the commit'), 'B\'s line-ending file has its own list');
    check((bool) preg_match('/value="crlf\.php" data-list="eol_new" checked/', $html) && (bool) preg_match('/value="old\.php" data-list="eol">/', $html), 'ticked there; the older line-ending file stays under "Line endings only", unticked');
    check(str_contains($html, 'older-files') && str_contains($html, '<code>modules/x/.lic</code> · missing on server'), 'the note lists the older ones');
    check((bool) preg_match('/value="a\.php"[^>]*checked/', $html) && (bool) preg_match('/value="new\.php"[^>]*checked/', $html), 'the new commit\'s files start ticked');
    check(!preg_match('/value="app\/\.htaccess"[^>]*checked/', $html) && !preg_match('/value="modules\/x\/\.lic"[^>]*checked/', $html), 'the older ones start unticked');
    check(substr_count($html, 'older-badge') === 2, 'and are marked "older"');
    check(str_contains($html, 'js-pick-count">3<') && str_contains($html, 'of 6 file(s) ticked'), 'three files ticked to send, of six');

    $details = scopedTool('get_run', ['run_id' => $run['id']]);
    check(($details['older_differences']['paths'] ?? null) === ['app/.htaccess', 'modules/x/.lic'], 'the assistant sees them');
    $match = scopedTool('prepare_match', ['compare_run_id' => $run['id']]);
    check(isset($match['run_id']), 'the assistant can prepare a match: ' . json_encode($match));
    $sync = RunStore::load($match['run_id']);
    check(array_column($sync['files'], 'path') === ['a.php', 'new.php', 'crlf.php'], 'without paths it sends only the new commit\'s files, its line-ending one too: ' . json_encode(array_column($sync['files'], 'path')));
    check(($details['line_endings_from_commits']['paths'] ?? null) === ['crlf.php'], 'and get_run names that one');
    $sync['status'] = 'cancelled';
    RunStore::save($sync);
    $all = scopedTool('prepare_match', ['compare_run_id' => $run['id'], 'paths' => ['a.php', 'app/.htaccess']]);
    check(in_array('app/.htaccess', array_column(RunStore::load($all['run_id'])['files'], 'path'), true), 'named in paths, an older one is sent');
});

test('older differences: nothing to go by, the compared version itself, and switched off', function () {
    [, $shas] = olderSetup(null);
    check(!isset(olderCompare($shas['B'])['result']['older']), 'no recorded version: not worked out');

    [, $shas] = olderSetup('B');
    $same = olderCompare($shas['B']);
    check(!isset($same['result']['older']), 'compared with the version the server is on: every difference is old, so no split');
    $html = DeployTool\View::partial('compare_result', ['run' => $same]);
    check(!str_contains($html, 'older-files') && (bool) preg_match('/value="app\/\.htaccess"[^>]*checked/', $html), 'and everything starts ticked as before');

    [, $shas] = olderSetup('A', ['feature_older_differences' => '0']);
    $off = olderCompare($shas['B']);
    check(!isset($off['result']['older']), 'switched off: not worked out');
    check((bool) preg_match('/value="app\/\.htaccess"[^>]*checked/', DeployTool\View::partial('compare_result', ['run' => $off])), 'and every file starts ticked');
});
