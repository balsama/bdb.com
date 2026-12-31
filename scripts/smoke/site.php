<?php

/**
 * @file
 * Read-only checks of a running site. Only sends GET requests, so it is safe to
 * run against production.
 *
 * php scripts/smoke/site.php https://bigdayboston.com
 * php scripts/smoke/site.php https://bigdayboston.com --compare=http://bdb.test
 *
 * With --compare, every page of the second site must also match the first one's
 * title, headings, main text and number of images and links. Run it with a
 * local copy of the production database to see what an upgrade changed.
 */

namespace Bdb\Smoke;

require_once __DIR__ . '/Browser.php';
require_once __DIR__ . '/Pages.php';
require_once __DIR__ . '/Report.php';

$base = rtrim($argv[1] ?? '', '/');
if (!preg_match('#^https?://#', $base)) {
    fwrite(STDERR, "Usage: php site.php https://example.com [--compare=http://other.test]\n");
    exit(2);
}
$compare = null;
foreach (array_slice($argv, 2) as $argument) {
    if (str_starts_with($argument, '--compare=')) {
        $compare = rtrim(substr($argument, 10), '/');
    }
}

// Path => [expected status(es), pattern that must appear].
$expected = [
    '/' => [200, 'Big Day Boston'],
    '/user/login' => [200, 'Forgot password'],
    '/user/register' => [200, 'This name will be used when registering for events'],
    '/user/password' => [200, 'Reset your password'],
    '/register' => [200, 'Create new account'],
    '/contact' => [200, 'Your email address'],
    '/node' => [200, ''],
    '/rss.xml' => [200, ''],
    '/robots.txt' => [200, ''],
    '/search/node?keys=boston' => [200, 'Search results'],
    // Visitors are meant to be sent to the sign-up page, but once Drupal has
    // cached the response they get a plain "Access denied" instead.
    '/admin' => [[200, 403], 'you must:|not authorized'],
    '/node/add/event_report' => [[200, 403], 'you must:|not authorized'],
    '/admin/people' => [[200, 403], 'you must:|not authorized'],
    '/smoke-test-missing-page' => [404, 'Page not found'],
];

$report = new Report();
echo "Checking $base\n";

$sitemap = Pages::fetch(["$base/sitemap.xml"])["$base/sitemap.xml"];
preg_match_all('#<loc>\s*https?://[^/<]+(/?[^<\s]*)#', $sitemap['body'], $matches);
$report->check('/sitemap.xml lists pages', $sitemap['status'] === 200 && $matches[1], "HTTP {$sitemap['status']}");
foreach ($matches[1] as $path) {
    $expected += [($path ?: '/') => [200, '']];
}

$pages = Pages::fetch(array_map(fn($path) => $base . $path, array_keys($expected)));
$others = $compare ? Pages::fetch(array_map(fn($path) => $compare . $path, array_keys($expected))) : [];
$errors = '/The website encountered an unexpected error'
    . '|(Warning|Fatal error|Deprecated function|Notice)\s?: .+ in .+ line \d+/';

$checkPages = function (string $site, array $results) use ($expected, $errors, $report) {
    $assets = [];
    foreach ($expected as $path => [$status, $text]) {
        $page = $results[$site . $path];
        $isHtml = !preg_match('/\.(xml|txt)$/', $path);
        $visible = $isHtml ? Browser::textOf($page['body']) : $page['body'];
        $problems = [];
        if (!in_array($page['status'], (array) $status, true)) {
            $problems[] = "HTTP {$page['status']}, expected " . implode(' or ', (array) $status);
        }
        if ($text !== '' && !preg_match("/$text/i", $visible)) {
            $problems[] = "missing text \"$text\"";
        }
        if (preg_match($errors, $visible, $match)) {
            $problems[] = 'PHP error on page: ' . substr($match[0], 0, 200);
        }
        if ($isHtml && !Browser::xpath($page['body'])->query('//main')->length) {
            $problems[] = 'no main content area';
        }
        $report->check($path, !$problems, implode('; ', $problems));
        if ($isHtml) {
            $assets = array_merge($assets, Pages::assets($page['body'], $site));
        }
    }
    $broken = array_keys(array_filter(Pages::fetch($assets, false), fn($asset) => $asset['status'] !== 200));
    $count = count(array_unique($assets));
    $report->check("$count stylesheets, scripts and images load", $count && !$broken, implode("\n          ", $broken));
};
$checkPages($base, $pages);

if ($compare) {
    echo "\nChecking $compare\n";
    $checkPages($compare, $others);

    echo "\nComparing $compare with $base\n";
    foreach (array_keys($expected) as $path) {
        if (preg_match('/\.(xml|txt)$/', $path) || is_array($expected[$path][0])) {
            continue;
        }
        $old = Pages::summarize($pages[$base . $path]['body']);
        $new = Pages::summarize($others[$compare . $path]['body']);
        $changes = [];
        foreach (array_keys(array_diff_assoc($old, $new)) as $part) {
            // Show the text around the first difference.
            $start = max(0, strspn($old[$part] ^ $new[$part], "\0") - 30);
            $changes[] = sprintf(
                "%s: '%s' became '%s'",
                $part,
                mb_strcut($old[$part], $start, 90),
                mb_strcut($new[$part], $start, 90),
            );
        }
        $report->check("$path matches", !$changes, implode("\n          ", $changes));
    }
}

$report->finish();
