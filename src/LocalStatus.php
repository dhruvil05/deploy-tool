<?php

declare(strict_types=1);

namespace DeployTool;

/** A local: which commit its first sites would get, and whether it is safe to deploy. */
final class LocalStatus
{
    public static function collect(array $source): array
    {
        $git = Sources::git($source);
        $branch = $source['branch'];
        $remote = $source['remote'];
        $status = [
            'source' => $source,
            'error' => null,
            'warnings' => [],
            'commit' => null,
            'remote_commit' => null,
            'ahead' => 0,
            'behind' => 0,
            'malware' => [],
            'remote_malware' => [],
            'last_fetch' => null,
        ];

        // The dashboard draws this on every visit, and each git call costs ~0.1 s on Windows:
        // two calls (branch tips, then git status) when the malware results are already known (Safety caches them).
        $tips = $git->branchTips($branch, $remote);
        $status['commit'] = $tips['commit'];
        if ($status['commit'] === null) {
            $status['error'] = $git->isRepo() ? "Branch $branch was not found in the repository." : 'The folder of this local is not a git repository.';
            return $status;
        }
        $sha = $status['commit']['sha'];
        $status['malware'] = Safety::malwareFindings($git, $sha);

        // The tool's own copy has no checkout.
        if (!Sources::isManaged($source) && !$tips['checked_out']) {
            $status['warnings'][] = 'You have ' . $git->currentBranch() . " checked out, not $branch.";
        } elseif ($count = count($git->uncommittedFiles())) {
            $status['warnings'][] = "$count file(s) have uncommitted changes. Commit them before deploying.";
        }

        $remoteSha = $tips['remote'];
        $status['remote_commit'] = $remoteSha;
        $status['last_fetch'] = $git->lastFetchTime();
        if ($remoteSha === null) {
            $status['warnings'][] = "$remote/$branch is not known yet. Fetch from GitHub.";
        } elseif ($remoteSha !== $sha) {
            [$status['ahead'], $status['behind']] = $git->aheadBehind($sha, $remoteSha);
            $status['remote_malware'] = Safety::malwareFindings($git, $remoteSha);
        }

        return $status;
    }
}
