<?php

declare(strict_types=1);

namespace DeployTool;

use DeployTool\Remote\Process;

/**
 * Speed-up "Dashboard checks in the background": the dashboard's slow checks (each site over
 * FTP/SSH, the quiet fetch from GitHub) run in src/checks-worker.php, so php -S, which answers
 * one request at a time, never keeps the next page waiting on them. The page queues a check,
 * then asks for its result.
 *
 * storage/checks/<id>.job is waiting, <id>.doing is being done, <id>.json is the result.
 * Renaming claims a job, so the worker and a page that gave up waiting never both do it.
 */
final class Checks
{
    /** A job nobody took this long (the worker can't start: no php.exe, say) is done by the page. */
    public const INLINE_AFTER = 8;

    /** The worker ends after this long with nothing to do; the next check starts it again. */
    private const IDLE_SECONDS = 600;

    /** Results and jobs nobody asked for again (a closed tab) are removed after this long. */
    private const KEEP_SECONDS = 600;

    /** Queues a check and makes sure the worker runs. Returns the job id. */
    public static function queue(string $type, array $args): string
    {
        $id = bin2hex(random_bytes(8));
        JsonStore::writeFile(self::file($id, 'job'), ['type' => $type, 'args' => $args]);
        Process::ensure('checks', true);
        return $id;
    }

    /** The result of a queued check, or null while it is still waiting or being done. */
    public static function result(string $id): ?array
    {
        if (!preg_match('/^[0-9a-f]{16}$/', $id)) {
            return ['ok' => false, 'error' => 'Unknown check.'];
        }
        clearstatcache();
        $result = self::file($id, 'json');
        if (is_file($result)) {
            $data = json_decode((string) file_get_contents($result), true);
            @unlink($result);
            return is_array($data) ? $data : ['ok' => false, 'error' => 'The check left no result.'];
        }
        $job = self::file($id, 'job');
        if (is_file($job)) {
            if (time() - (int) filemtime($job) < self::INLINE_AFTER || Process::isRunning('checks')) {
                return null;
            }
            return self::claim($id); // the worker didn't start: do it here, like before
        }
        if (is_file(self::file($id, 'doing'))) {
            return Process::isRunning('checks') ? null : ['ok' => false, 'error' => 'The check stopped halfway. Reload to try again.'];
        }
        return ['ok' => false, 'error' => 'This check is gone. Reload to try again.'];
    }

    /** The body of src/checks-worker.php: does jobs as they come, oldest first. */
    public static function main(): void
    {
        $lock = Process::lock('checks');
        if ($lock === null) {
            return; // already running
        }
        $code = Process::codeVersion();
        $restart = false;
        $idleSince = time();
        $lastLook = 0;
        try {
            while (time() - $idleSince < self::IDLE_SECONDS) {
                $did = false;
                foreach (self::waiting() as $id) {
                    $did = self::claim($id, true) !== null || $did;
                }
                if ($did) {
                    $idleSince = time();
                    continue;
                }
                if (time() - $lastLook >= 5) {
                    $lastLook = time();
                    if (!Settings::on('feature_background_checks')) {
                        break;
                    }
                    if (Process::codeVersion() !== $code) {
                        $restart = true; // the tool was updated: PHP keeps the old code in memory
                        break;
                    }
                    self::removeOld();
                }
                usleep(150000);
            }
        } finally {
            Process::release($lock);
        }
        if ($restart) {
            Process::spawn('checks');
        }
    }

    /** Takes the job and does it; null when someone else took it first. */
    private static function claim(string $id, bool $save = false): ?array
    {
        $doing = self::file($id, 'doing');
        if (!@rename(self::file($id, 'job'), $doing)) {
            return null;
        }
        $job = json_decode((string) file_get_contents($doing), true);
        $result = self::run(is_array($job) ? $job : []);
        if ($save) {
            JsonStore::writeFile(self::file($id, 'json'), $result);
        }
        @unlink($doing);
        return $result;
    }

    /** One check, as the page did it before this speed-up. Never throws. */
    public static function run(array $job): array
    {
        $args = $job['args'] ?? [];
        try {
            switch ($job['type'] ?? '') {
                case 'site':
                    $site = Sites::get((string) ($args['site'] ?? ''));
                    if ($site === null) {
                        return ['ok' => false, 'error' => 'Unknown site.'];
                    }
                    return SiteStatus::check($site, $args['source_commit'] ?? null);
                case 'fetch':
                    $source = Sources::get((string) ($args['source'] ?? ''));
                    if ($source === null) {
                        return ['ok' => false, 'error' => 'Unknown local.'];
                    }
                    try {
                        Sources::fetch($source);
                    } catch (\RuntimeException $e) {
                        if (!Sources::isManaged($source)) {
                            throw $e;
                        }
                        // a managed copy stopped by malware markers: its card shows them
                    }
                    return ['ok' => true];
            }
            return ['ok' => false, 'error' => 'Unknown check.'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /** @return string[] ids of waiting jobs, oldest first */
    private static function waiting(): array
    {
        $files = glob(self::dir() . '/*.job') ?: [];
        usort($files, static fn (string $a, string $b): int => (int) @filemtime($a) <=> (int) @filemtime($b));
        return array_map(static fn (string $file): string => basename($file, '.job'), $files);
    }

    private static function removeOld(): void
    {
        foreach (array_merge(glob(self::dir() . '/*.json') ?: [], glob(self::dir() . '/*.job') ?: []) as $file) {
            if (time() - (int) @filemtime($file) > self::KEEP_SECONDS) {
                @unlink($file);
            }
        }
    }

    private static function dir(): string
    {
        $dir = STORAGE_DIR . '/checks';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        return $dir;
    }

    private static function file(string $id, string $kind): string
    {
        return self::dir() . "/$id.$kind";
    }
}
