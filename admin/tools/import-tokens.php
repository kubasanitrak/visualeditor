<?php
/**
 * Import design tokens (W3C DTCG JSON, e.g. a Figma variables export).
 * Command line only. Lists the changes first; nothing is written without --apply.
 *
 *   php admin/tools/import-tokens.php tokens.json              show what would change
 *   php admin/tools/import-tokens.php light.json dark.json     a file with "dark" in its name is the dark mode
 *   php admin/tools/import-tokens.php tokens.json --apply      write the changes
 *   php admin/tools/import-tokens.php --export=site.tokens.json
 *       write the site's current tokens (site.tokens.json + site.tokens.dark.json):
 *       the starter file for a designer, in the names the import reads
 *
 * Use MAMP's PHP 8 (/Applications/MAMP/bin/php/php8.2.0/bin/php). Mapping
 * rules: admin/lib/tokens.php and docs/howto.md ("Importing design tokens").
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 2);
require $root . '/site/lib/render.php';
foreach (['items', 'styles', 'chrome', 'fonts', 'tokens'] as $lib) {
    require_once $root . "/admin/lib/$lib.php";
}

$args = array_slice($argv, 1);
$apply = in_array('--apply', $args, true);

foreach ($args as $a) {
    if (!str_starts_with($a, '--export')) continue;
    $out = substr($a, strlen('--export='));
    if (!str_starts_with($a, '--export=') || $out === '' || !str_ends_with($out, '.json') || stripos(basename($out), 'dark') !== false) {
        fwrite(STDERR, "Usage: php admin/tools/import-tokens.php --export=site.tokens.json (a .json name without \"dark\" in it)\n");
        exit(1);
    }
    try {
        $trees = ve_tokens_export();
        $darkOut = substr($out, 0, -5) . '.dark.json';
        $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;
        if (file_put_contents($out, json_encode($trees['light'], $flags) . "\n") === false
            || file_put_contents($darkOut, json_encode($trees['dark'], $flags) . "\n") === false) {
            throw new RuntimeException("Cannot write $out.");
        }
        $count = fn($tree) => array_sum(array_map('count', ve_tokens_flatten($tree, 'light')));
        echo "Wrote $out ({$count($trees['light'])} tokens, light) and $darkOut ({$count($trees['dark'])} tokens, dark).\n";
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
        exit(1);
    }
}

$files = array_values(array_filter($args, fn($a) => !str_starts_with($a, '--')));
if (!$files || in_array('--help', $args, true) || in_array('-h', $args, true)) {
    fwrite(STDERR, "Usage: php admin/tools/import-tokens.php tokens.json [dark.json] [--apply]\n"
        . "       php admin/tools/import-tokens.php --export=site.tokens.json\n");
    exit($files ? 0 : 1);
}

try {
    $tokens = [];
    foreach ($files as $file) {
        $raw = @file_get_contents($file);
        if ($raw === false) throw new RuntimeException("Cannot read $file.");
        $json = json_decode($raw, true);
        if (!is_array($json)) throw new RuntimeException("$file is not valid JSON: " . json_last_error_msg() . '.');
        $mode = ve_tokens_file_mode($file, $json);
        $flat = ve_tokens_flatten($json, $mode);
        $count = array_sum(array_map('count', $flat));
        echo "Read $file: $count tokens" . (count($flat) > 1 ? ' (light and dark)' : " ($mode)") . "\n";
        foreach ($flat as $m => $list) $tokens[$m] = array_merge($tokens[$m] ?? [], $list);
    }

    $plan = ve_tokens_plan($tokens);

    echo "\n";
    if ($plan['changes']) {
        echo 'Changes (' . count($plan['changes']) . "):\n";
        $w = max(array_map(fn($c) => mb_strlen($c['label']), $plan['changes']));
        foreach ($plan['changes'] as $c) {
            echo '  ' . str_pad($c['label'], $w + (strlen($c['label']) - mb_strlen($c['label']))) . "  {$c['from']} -> {$c['to']}   ({$c['path']})\n";
        }
    } else {
        echo "No changes.\n";
    }
    if ($plan['unchanged']) echo "Unchanged: {$plan['unchanged']}\n";
    if ($plan['warnings']) {
        echo "\nNot used, see why (" . count($plan['warnings']) . "):\n";
        foreach ($plan['warnings'] as $wn) echo "  $wn\n";
    }
    if ($plan['ignored']) {
        echo "\nNo matching setting (" . count($plan['ignored']) . "):\n";
        foreach ($plan['ignored'] as $path => $why) echo "  $path" . ($why !== 'no matching setting' ? " ($why)" : '') . "\n";
    }

    echo "\n";
    if (!$plan['changes']) exit(0);
    if (!$apply) {
        echo "Nothing was written. Run again with --apply to make these changes.\n";
        exit(0);
    }
    $recompile = ve_tokens_apply($plan);
    echo "Applied " . count($plan['changes']) . " changes.\n";
    if ($recompile) {
        echo "Breakpoints changed: recompile the CSS and commit it:\n"
            . "  sass --no-source-map --load-path=site/scss site/scss/main.scss site/css/site.css\n";
    }
} catch (VeAdminError $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
