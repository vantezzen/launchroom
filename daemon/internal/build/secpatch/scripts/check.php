<?php
// launchroom security updates (D140): after composer install, list the
// versions composer.lock now has for the patched packages. launchroomd
// reads the lines and decides whether each patch is in place. Runs inside
// the build container; reads only the lockfile and launchroom's own files.
$dir = '/opt/launchroom/security/composer';
$cfg = json_decode((string) file_get_contents($dir . '/check.json'), true);
$lock = @file_get_contents($dir . '/status');
$lock = $lock === false ? 'missing' : trim($lock);
$found = [];
foreach ($cfg['names'] as $name) {
    $found[$name] = [];
}
$doc = json_decode((string) @file_get_contents($cfg['lockfile']), true);
if (!is_array($doc)) {
    $lock = 'unreadable';
    $doc = [];
}
foreach (array_merge($doc['packages'] ?? [], $doc['packages-dev'] ?? []) as $p) {
    $name = strtolower((string) ($p['name'] ?? ''));
    if (array_key_exists($name, $found) && isset($p['version'])) {
        $found[$name][] = (string) $p['version'];
    }
}
$lines = [];
foreach ($found as $name => $versions) {
    $lines[] = 'launchroom-security ' . json_encode([
        'ecosystem' => 'packagist',
        'name' => $name,
        'lock' => $lock,
        'versions' => array_slice(array_values(array_unique($versions)), 0, 64),
    ], JSON_UNESCAPED_SLASHES);
}
file_put_contents('/app/.launchroom-security-composer.txt', implode("\n", $lines) . "\n");
echo implode("\n", $lines), "\n";
