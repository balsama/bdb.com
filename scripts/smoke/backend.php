<?php

/**
 * @file
 * Prepares and inspects the throwaway site used by flows.php.
 *
 * Boots Drupal directly instead of using drush or dr, so it works on either
 * side of the Drupal 12 upgrade. Refuses to run against anything but a SQLite
 * database or a MySQL database whose name ends in "_smoke".
 */

use Drupal\Core\Database\Database;
use Drupal\Core\DrupalKernel;
use Drupal\event\Entity\Event;
use Drupal\user\Entity\User;
use Symfony\Component\HttpFoundation\Request;

[, $action, $base] = $argv + [1 => '', 2 => 'http://localhost'];
chdir(__DIR__ . '/../../web');
$autoloader = require 'autoload.php';
$request = Request::create($base . '/');
$kernel = DrupalKernel::createFromRequest($request, $autoloader, 'prod');
$kernel->boot();
$kernel->preHandle($request);
$request->setSession(new Symfony\Component\HttpFoundation\Session\Session(
    new Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage(),
));

$connection = Database::getConnection();
$database = (string) $connection->getConnectionOptions()['database'];
if ($connection->driver() !== 'sqlite' && !str_ends_with($database, '_smoke')) {
    fwrite(STDERR, "Refusing to run: '$database' is not a throwaway database (SQLite, or a name ending in _smoke).\n");
    exit(2);
}

$state = \Drupal::state();
switch ($action) {
    case 'setup':
        // Collect emails instead of sending them, and switch off the reCAPTCHA
        // checks that a script can't pass.
        $configFactory = \Drupal::configFactory();
        $configFactory->getEditable('system.mail')->set('interface', ['default' => 'test_mail_collector'])->save();
        foreach ($configFactory->listAll('captcha.captcha_point.') as $name) {
            $configFactory->getEditable($name)->set('status', false)->save();
        }
        // Use a test sender address instead of the one from the keys directory.
        $configFactory->getEditable('key.config_override.basic_site_settings_email')->delete();
        $configFactory->getEditable('system.site')->set('mail', 'smoke-test@example.com')->save();
        $state->set('system.test_mail_collector', []);
        if ($connection->schema()->tableExists('flood')) {
            $connection->delete('flood')->execute();
        }

        $events = [];
        foreach (['open' => 'Smoke Test Event', 'closed' => 'Big Day Boston 2025'] as $key => $label) {
            $storage = \Drupal::entityTypeManager()->getStorage('event');
            $event = current($storage->loadByProperties(['label' => $label]))
                ?: Event::create(['label' => $label, 'event_date' => '2030-05-04']);
            $event->save();
            $events[$key] = $event->id();
        }
        drupal_flush_all_caches();
        $lastLog = $connection->query('SELECT MAX(wid) FROM {watchdog}')->fetchField();
        $result = ['events' => $events, 'log' => (int) $lastLog];
        break;

    case 'admin-login':
        $result = user_pass_reset_url(User::load(1)) . '/login';
        break;

    case 'mail':
        $state->resetCache();
        $result = array_map(
            fn($mail) => array_map('strval', array_intersect_key($mail, ['to' => 1, 'subject' => 1, 'body' => 1])),
            $state->get('system.test_mail_collector', []),
        );
        break;

    case 'cron':
        $result = \Drupal::service('cron')->run();
        break;

    case 'errors':
        $rows = $connection->query(
            'SELECT type, message, variables FROM {watchdog} WHERE wid > :wid AND severity <= 3',
            [':wid' => (int) ($argv[3] ?? 0)],
        );
        $result = [];
        foreach ($rows as $row) {
            $variables = @unserialize($row->variables, ['allowed_classes' => false]) ?: [];
            $variables = array_filter($variables, 'is_scalar');
            $result[] = "$row->type: " . substr(strip_tags(strtr($row->message, $variables)), 0, 250);
        }
        break;

    default:
        fwrite(STDERR, "Unknown action '$action'\n");
        exit(2);
}
echo json_encode($result);
