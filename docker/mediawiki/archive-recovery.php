<?php
/** Cheap scheduling hint only. RunStore remains authoritative for locks, leases and retries. */
function farmArchiveNeedsRecovery(string $root, string $wiki): bool {
    // Mirror RunStore's DBname:DBprefix key. This farm uses an empty DB prefix.
    $directory = $root . '/' . hash('sha256', $wiki . ':');
    if (is_link($directory) || !is_executable($directory)) {
        return true; // Includes new wikis whose first recovery creates the directory.
    }
    $entries = @scandir($directory, SCANDIR_SORT_NONE);
    if ($entries === false) {
        return true;
    }
    foreach ($entries as $id) {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) {
            continue;
        }
        $run = $directory . '/' . $id;
        $path = $run . '/state.json';
        if (is_link($run) || is_link($path) || !is_file($path)) {
            return true;
        }
        // Bound reads in the long-lived scheduler. Fall back on any uncertainty.
        $json = @file_get_contents($path, false, null, 0, 1048577);
        if ($json === false || strlen($json) > 1048576) {
            return true;
        }
        $report = json_decode($json, true, 64);
        if (!in_array($report['status'] ?? null, ['complete', 'failed', 'needs-attention', 'paused'], true)) {
            return true;
        }
    }
    return false;
}

function farmArchiveTargets(array $wikis, string $root, bool $full): array {
    if ($full || !str_starts_with($root, '/') || is_link($root)) {
        return $wikis;
    }
    clearstatcache(true);
    return array_values(array_filter($wikis, static fn(string $wiki): bool =>
        farmArchiveNeedsRecovery($root, $wiki)
    ));
}
