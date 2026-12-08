<?php
/**
 * Build the upload package (Phase 4): the files a live server needs, as a
 * folder and a zip in build/, ready to upload by FTP.
 *
 *   php admin/tools/build.php               full package: site + admin core + example config
 *   php admin/tools/build.php --site-only   without admin/ (a detached site: the editor removed)
 *   php admin/tools/build.php --no-zip      the folder only
 *   php admin/tools/build.php --force       build even with uncommitted changes
 *
 * Command line only, run on the developer's machine with MAMP's PHP (8.x).
 * The file list comes from git (tracked files only), so local files never
 * ship: config/config.php, uploads (content travels separately, howto §7),
 * token exports, .DS_Store. Developer-only parts are left out: admin/tools/,
 * SCSS sources (site/scss/, and the variants' .scss; the compiled
 * site/css/site.css ships), docs except howto.md.
 *
 * Before packing it checks: every PHP file lints, site.css is newer than the
 * SCSS it is compiled from, and (unless --force) the working tree is clean,
 * so the package matches a commit. config/build.json in the package records
 * the commit, date and admin core version (admin/version.php).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Command line only.');
}

$root = dirname(__DIR__, 2);
chdir($root);
$args = array_slice($argv, 1);
$opt = fn(string $flag) => in_array($flag, $args, true);
foreach ($args as $a) {
    if (!in_array($a, ['--site-only', '--no-zip', '--force', '--help', '-h'], true)) fail("Unknown option $a. Try --help.");
}
if ($opt('--help') || $opt('-h')) {
    echo preg_replace('/^ ?\* ?/m', '', explode('*/', explode('/**', file_get_contents(__FILE__), 2)[1], 2)[0]), "\n";
    exit(0);
}
$siteOnly = $opt('--site-only');

function fail(string $msg): never
{
    fwrite(STDERR, "Error: $msg\n");
    exit(1);
}
function note(string $msg): void
{
    echo $msg, "\n";
}
function git(string $cmd): ?string
{
    $out = [];
    exec('git ' . $cmd . ' 2>/dev/null', $out, $code);
    return $code === 0 ? implode("\n", $out) : null;
}

/** What goes into the package: path prefixes (a trailing / is a folder). Everything else stays out. */
$include = ['index.php', '.htaccess', 'LICENSE', 'site/', 'admin/', 'config/.htaccess', 'config/config.example.php',
            'uploads/.htaccess', 'uploads/demo/', 'docs/howto.md'];
$exclude = ['admin/tools/', 'site/scss/'];
if ($siteOnly) $exclude[] = 'admin/';

/* ---------- checks ---------- */

$tracked = git('ls-files -z');
if ($tracked === null) fail('Not a git checkout (or git is missing): the package is built from the tracked files.');
$files = array_values(array_filter(explode("\0", $tracked), function ($f) use ($include, $exclude) {
    $match = fn(array $list) => (bool) array_filter($list, fn($p) => str_ends_with($p, '/') ? str_starts_with($f, $p) : $f === $p);
    return $f !== '' && $match($include) && !$match($exclude) && basename($f) !== '.DS_Store'
        && !str_ends_with($f, '.scss'); // variant sources sit next to their variant.json; site.css is what ships
}));
if (!in_array('index.php', $files, true) || !in_array('site/css/site.css', $files, true)) fail('index.php or site/css/site.css is not tracked.');

$dirty = git('status --porcelain --untracked-files=no');
if ($dirty) {
    if (!$opt('--force')) fail("Uncommitted changes:\n$dirty\nCommit them first (or --force to build from the working tree as it is).");
    note('Warning: building with uncommitted changes (--force).');
}

// The compiled CSS must be at least as new as its sources (the server never compiles).
$css = filemtime('site/css/site.css');
$newer = array_filter(array_merge(glob('site/scss/*.scss') ?: [], glob('site/scss/*/*/*.scss') ?: [], glob('site/components/*/*.scss') ?: [], glob('site/components/*/*/*.scss') ?: []),
    fn($f) => filemtime($f) > $css);
if ($newer) fail("site/css/site.css is older than:\n  " . implode("\n  ", $newer) . "\nRecompile the CSS (docs/howto.md §9), commit, then build.");

$bad = [];
foreach ($files as $f) {
    if (!str_ends_with($f, '.php')) continue;
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($f) . ' 2>&1', $out, $code);
    if ($code !== 0) $bad[] = $f;
}
if ($bad) fail("PHP syntax errors in:\n  " . implode("\n  ", $bad));

/* ---------- pack ---------- */

require_once "$root/admin/version.php";
$version = VE_CORE_VERSION;
if (!$siteOnly) {
    // Admin code that changed after the last version bump would ship under an old number.
    $bump = git('log -1 --format=%H -- admin/version.php');
    $since = $bump ? array_filter(explode("\n", (string) git("diff --name-only $bump HEAD -- admin ':!admin/tools'"))) : [];
    if ($since) {
        note("Note: admin/ changed since version $version was set (" . count($since) . " file(s), e.g. " . reset($since) . ").\n"
           . "      For a release to live sites, raise VE_CORE_VERSION in admin/version.php and commit.");
    }
}
$commit = git('rev-parse --short HEAD') ?: 'unknown';
$name = 'visualeditor-' . ($siteOnly ? 'site-' : "$version-") . date('Ymd') . '-' . $commit . ($dirty ? '-dirty' : '');
$outDir = "$root/build/$name";
if (is_dir($outDir)) {
    // A rebuild of the same commit replaces the old one.
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($outDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    rmdir($outDir);
}

$bytes = 0;
foreach ($files as $f) {
    $dest = "$outDir/$f";
    if (!is_dir(dirname($dest)) && !mkdir(dirname($dest), 0755, true)) fail("Cannot create " . dirname($dest));
    if (!copy($f, $dest)) fail("Cannot copy $f");
    $bytes += filesize($f);
}
// Empty folders the site writes into (git keeps no empty folders).
foreach (['uploads'] as $dir) if (!is_dir("$outDir/$dir")) mkdir("$outDir/$dir", 0755, true);

$info = [
    'package'  => $siteOnly ? 'site' : 'full',
    'version'  => $siteOnly ? null : $version,
    'commit'   => git('rev-parse HEAD') ?: null,
    'dirty'    => (bool) $dirty,
    'built_at' => gmdate('c'),
    'files'    => count($files),
];
file_put_contents("$outDir/config/build.json", json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

note(sprintf('Built build/%s/ (%d files, %.1f MB)', $name, count($files) + 1, $bytes / 1048576));

if (!$opt('--no-zip')) {
    if (!class_exists('ZipArchive')) {
        note('No zip: this PHP has no zip extension. Upload the folder instead.');
    } else {
        $zipFile = "$root/build/$name.zip";
        @unlink($zipFile);
        $zip = new ZipArchive();
        if ($zip->open($zipFile, ZipArchive::CREATE) !== true) fail("Cannot create $zipFile");
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($outDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $f) {
            $local = $name . '/' . substr($f->getPathname(), strlen($outDir) + 1);
            $f->isDir() ? $zip->addEmptyDir($local) : $zip->addFile($f->getPathname(), $local);
        }
        $zip->close();
        note(sprintf('Zipped build/%s.zip (%.1f MB)', $name, filesize($zipFile) / 1048576));
    }
}

note($siteOnly
    ? 'Site only: no editor inside. Upload over a site, or to a new server with its database and uploads.'
    : 'Next: upload it, create config/config.php from config.example.php, fill the database (docs/howto.md §5).');
