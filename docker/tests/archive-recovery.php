<?php
require_once __DIR__ . '/../mediawiki/archive-recovery.php';

$root = sys_get_temp_dir() . '/archive-scan-' . bin2hex(random_bytes(12));
mkdir($root, 0700);
$dir = $root . '/' . hash('sha256', 'existing:');
$run = $dir . '/' . str_repeat('a', 32);
$file = $run . '/state.json';
$check = static function (bool $selected) use ($root): void {
    $actual = farmArchiveTargets(['existing', 'new'], $root, false);
    if ($actual !== ($selected ? ['existing', 'new'] : ['new'])) {
        throw new RuntimeException('Unexpected archive targets: ' . json_encode($actual));
    }
};
try {
    mkdir($dir);
    $check(false);
    if (farmArchiveTargets(['existing', 'new'], $root, true) !== ['existing', 'new']) {
        throw new RuntimeException('Full sweep must include empty directories');
    }
    mkdir($run);
    $check(true);
    foreach (['complete', 'failed', 'needs-attention', 'paused', 'queued', 'running', 'unknown'] as $status) {
        file_put_contents($file, json_encode(['status' => $status]));
        $check(in_array($status, ['queued', 'running', 'unknown'], true));
    }
    file_put_contents($file, '{');
    $check(true);
    file_put_contents($file, '{"status":"complete"}' . str_repeat(' ', 1048576));
    $check(true);
    file_put_contents($file, '{"status":"complete"}');
    $check(false);
    $other = $dir . '/' . str_repeat('b', 32);
    mkdir($other);
    file_put_contents($other . '/state.json', '{"status":"queued","recoveryDue":123}');
    $check(true);
    unlink($other . '/state.json');
    symlink($file, $other . '/state.json');
    $check(true);
    echo "Archive recovery selection tests passed.\n";
} finally {
    if (isset($other)) {
        @unlink($other . '/state.json');
        @rmdir($other);
    }
    @unlink($file);
    @rmdir($run);
    @rmdir($dir);
    rmdir($root);
}
