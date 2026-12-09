<?php

declare(strict_types=1);

use DeployTool\Checks;
use DeployTool\JsonStore;
use DeployTool\Remote\Process;
use DeployTool\Sites;
use DeployTool\SiteStatus;

/** Waits up to $seconds for $done() to return something other than null. */
function waitFor(callable $done, int $seconds): mixed
{
    $until = microtime(true) + $seconds;
    do {
        if (($value = $done()) !== null) {
            return $value;
        }
        usleep(200000);
    } while (microtime(true) < $until);
    return null;
}

test('background checks: the worker checks a site and gives the same result as the page did; ends when switched off', function () {
    [, $git] = perfSetup();
    $args = ['site' => 'stg', 'source_commit' => $git->resolve('origin/main')];
    $direct = SiteStatus::check(Sites::get('stg'), $args['source_commit']);

    $id = Checks::queue('site', $args);
    $result = waitFor(static fn () => Checks::result($id), 30);
    check($result === $direct, 'the worker\'s result is the same as checking in the page: ' . json_encode($result));
    check(Process::isRunning('checks'), 'the worker did it (it is still running, waiting for more), not the page');
    check(Checks::result($id)['ok'] === false, 'a result is given once, then it is gone');
    check(Checks::result('../../x')['ok'] === false, 'a made-up id is refused');

    JsonStore::write('settings', ['deployer_name' => 'Tester', 'feature_background_checks' => '0']);
    check(waitFor(static fn () => Process::isRunning('checks') ? null : true, 15) === true, 'the worker ends once the speed-up is off');
});

test('background checks: a job the worker never took is done by the page after a few seconds', function () {
    perfSetup();
    $id = 'abcdef0123456789';
    $job = STORAGE_DIR . "/checks/$id.job";
    JsonStore::writeFile($job, ['type' => 'site', 'args' => ['site' => 'stg', 'source_commit' => null]]);
    check(Checks::result($id) === null, 'a fresh job waits for the worker');
    touch($job, time() - Checks::INLINE_AFTER - 1);
    $result = Checks::result($id);
    check(($result['ok'] ?? null) === true && $result['commit']['subject'] === 'one', 'an old job with no worker running is checked by the page');
    check(!is_file($job) && !is_file(STORAGE_DIR . "/checks/$id.doing"), 'and nothing is left behind');
    check(Checks::run(['type' => 'site', 'args' => ['site' => 'nope']]) === ['ok' => false, 'error' => 'Unknown site.'], 'an unknown site is an error, not a crash');
});
