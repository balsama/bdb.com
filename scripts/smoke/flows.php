<?php

/**
 * @file
 * Signs up, registers for an event and files a report, as a visitor would.
 *
 * Creates accounts and content, so it only runs against a throwaway site that
 * is served from this checkout:
 *
 * php scripts/smoke/flows.php http://127.0.0.1:8888
 *
 * Not covered: image uploads (they go to the real DigitalOcean Space),
 * reCAPTCHA, and actual email delivery.
 */

namespace Bdb\Smoke;

require_once __DIR__ . '/Browser.php';
require_once __DIR__ . '/Report.php';

$base = rtrim($argv[1] ?? '', '/');
if (!preg_match('/^(localhost|127\.0\.0\.1|.+\.(test|localhost))$/', (string) parse_url($base, PHP_URL_HOST))) {
    fwrite(STDERR, "Usage: php flows.php http://127.0.0.1:8888 (local sites only)\n");
    exit(2);
}

$backend = function (string $action, string $argument = '') use ($base): mixed {
    $command = [PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/backend.php', $action, $base, $argument];
    exec(implode(' ', array_map('escapeshellarg', $command)), $output, $code);
    if ($code) {
        exit($code);
    }
    return json_decode(implode("\n", $output), true);
};
$mailTo = function (string $address, string $pattern) use ($backend): ?array {
    foreach (array_reverse($backend('mail')) as $mail) {
        if ($mail['to'] === $address && preg_match($pattern, $mail['subject'] . "\n" . $mail['body'])) {
            return $mail;
        }
    }
    return null;
};

$admin = new Browser($base);
$report = new Report();
$expect = function (string $label, Browser $page, string $text, int $status = 200) use ($report): bool {
    $ok = $page->status === $status && stripos($page->text(), $text) !== false;
    $main = Browser::textOf($page->body, '//main') ?: $page->text();
    $detail = "HTTP $page->status at $page->url, wanted \"$text\" in: " . mb_strcut($main, 0, 400);
    return $report->check($label, $ok, $detail);
};

echo "Preparing $base\n";
$setup = $backend('setup');
['open' => $open, 'closed' => $closed] = $setup['events'];
$name = 'smoke' . bin2hex(random_bytes(4));
$email = "$name@example.com";
$password = bin2hex(random_bytes(12));

$admin->get($backend('admin-login'));

echo "\nAccount\n";
$visitor = new Browser($base);
$visitor->get('/user/register')->submit('user-register-form', ['name' => $name, 'mail' => $email]);
$expect('Sign up', $visitor, 'A welcome message with further instructions has been sent');
$welcome = $mailTo($email, '#/user/reset/#');
if (!$report->check('Welcome email has a sign-in link', (bool) $welcome)) {
    $report->finish();
}
preg_match('#https?://\S+/user/reset/\S+#', $welcome['body'], $link);
$visitor->get(html_entity_decode($link[0]))->submit('user-pass-reset', []);
$expect('Sign-in link works', $visitor, 'one-time login link');
$visitor->submit('user-form', ['pass[pass1]' => $password, 'pass[pass2]' => $password]);
$expect('Set a password', $visitor, 'The changes to your profile have been saved');

$visitor = new Browser($base);
$visitor->get('/user/login')->submit('user-login-form', ['name' => $name, 'pass' => 'wrong']);
$expect('Wrong password is rejected', $visitor, 'Unrecognized username or password');
$visitor->get('/user/login')->submit('user-login-form', ['name' => $email, 'pass' => $password]);
$expect('Log in with email address', $visitor, $name);
$expect('Member cannot open admin pages', $visitor->get('/admin/people'), 'ready to register');
foreach (['first', 'cached'] as $visit) {
    $page = (new Browser($base))->get('/admin/people/details');
    $expect("Visitor is sent to the sign-up page ($visit)", $page, 'you must:');
}

echo "\nEvent registration\n";
$visitor->get('/register')->submit('registration-add-form', ['field_event' => $open]);
$expect('Register for an event', $visitor, 'You have successfully registered for Event: Smoke Test Event');
$report->check('Confirmation email', (bool) $mailTo($email, "/Congratulations $name/"));
$visitor->get('/registration/add')->submit('registration-add-form', ['field_event' => $open]);
$expect('Registering twice is rejected', $visitor, 'is already registered for');
$visitor->get('/registration/add')->submit('registration-add-form', ['field_event' => $closed]);
$expect('Closed event is rejected', $visitor, 'is now closed');
$expect('Profile page lists the registration', $visitor->get('/user'), 'Smoke Test Event');
$expect('Event page shows', $visitor->get("/event/$open"), 'Smoke Test Event');

echo "\nEvent report\n";
$form = $visitor->get('/node/add/event_report')->body;
$option = Browser::xpath($form)->query('//select[@name="field_registration"]/option[@value!="_none"]')->item(0);
if ($report->check('Report form offers the registration', (bool) $option)) {
    $values = [
        'field_registration' => $option->getAttribute('value'),
        'body[0][value]' => '<p>Saw a kingfisher near the harbor.</p>',
    ];
    $visitor->submit('node-event-report-form', $values);
    $expect('Create a report', $visitor, "$name | Smoke Test Event report");
    $reportUrl = $visitor->url;
    $expect('Report text is shown', $visitor, 'Saw a kingfisher near the harbor.');
    $visitor->get('/node/add/event_report')->submit('node-event-report-form', $values);
    $expect('A second report is rejected', $visitor, 'has already created an Event Report');

    preg_match('#href="[^"]*(/node/\d+/edit)"#', $visitor->get($reportUrl)->body, $edit);
    if ($report->check('Report has an edit link', (bool) $edit)) {
        $values['body[0][value]'] = '<p>Saw two kingfishers.</p>';
        $visitor->get($edit[1])->submit('node-event-report-edit-form', $values);
        $expect('Edit the report', $visitor, 'Saw two kingfishers.');
        $expect('Editing keeps the title', $visitor, "$name | Smoke Test Event report");
    }

    // Reports stay unpublished until an administrator approves them.
    $public = (new Browser($base))->get('/event-reports');
    $report->check('Unapproved report is not public', $public->status === 200 && !str_contains($public->body, $name));
    // Use the content list for that: the edit form only offers the current
    // user's registrations, so it can't save somebody else's report.
    $row = Browser::xpath($admin->get('/admin/content')->body)
        ->query("//tr[contains(., '$name')]//input[starts-with(@name, 'node_bulk_form')]")->item(0);
    $admin->submit('views-form-content-page-1', [
        $row?->getAttribute('name') => $row?->getAttribute('value'),
        'action' => 'node_publish_action',
    ]);
    $expect('Admin publishes the report', $admin, 'Publish content was applied to 1 item');
    $expect('Event reports page', (new Browser($base))->get('/event-reports'), $name);
    $backend('cron');
    $results = (new Browser($base))->get('/search/node?keys=kingfishers');
    $expect('Search finds the report', $results, "$name | Smoke Test Event report");
}

echo "\nOther forms\n";
$guest = new Browser($base);
$guest->get('/contact')->submit('contact-message-feedback-form', [
    'name' => 'Smoke Test',
    'mail' => $email,
    'subject[0][value]' => "Question from $name",
    'message[0][value]' => 'Is this working?',
], 'Send message');
$expect('Contact form', $guest, 'Your message has been sent');
$found = array_filter($backend('mail'), fn($mail) => str_contains($mail['subject'], "Question from $name"));
$report->check('Contact form email', (bool) $found);
$guest->get('/user/password')->submit('user-pass', ['name' => $email]);
$expect('Request a password reset', $guest, 'an email will be sent');
$report->check('Password reset email', (bool) $mailTo($email, '/request to reset the password/i'));

echo "\nAdministration\n";
$pages = [
    '/admin/content' => "$name | Smoke Test Event report",
    '/admin/content/registrations' => $name,
    '/admin/content/event' => 'Smoke Test Event',
    '/admin/people' => $name,
    '/admin/people/details' => $email,
    '/admin/structure/block' => 'Block layout',
    '/admin/appearance/settings/bdb' => 'Primary base color',
    '/admin/reports/status' => 'Status report',
    '/node/add/article' => 'Create Article',
    '/event/add' => 'Event Name',
];
foreach ($pages as $path => $text) {
    $expect($path, $admin->get($path), $text);
}

$errors = array_unique($backend('errors', (string) $setup['log']));
$report->check('No errors in the site log', !$errors, implode("\n          ", array_slice($errors, 0, 8)));
$report->finish();
