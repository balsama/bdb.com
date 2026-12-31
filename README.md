# Big Day Birding Boston
Drupal codebase for https://bigdayboston.com

@see https://twitter.com/bigdayboston
## Quickstart
Prequisites:
1. PHP 8.5

The following will install a development version of the site with no content using sqlite.
1. `git clone git@github.com:balsama/bdb.com.git && cd bdb.com`
2. `composer install`
3. `composer quickstart`
4. `drush run:server`

## Smoke tests
Two sets of checks in `scripts/smoke`, neither of which depends on Drush or a particular Drupal version:

* **Read-only checks** of any running site, safe for production:
  `php scripts/smoke/site.php https://bigdayboston.com`. Add `--compare=http://bdb.test` to also check that a second
  site shows the same content, e.g. an upgraded local copy of the production database.
* **Sign-up, registration and event report flows**, which create content: `composer quickstart && composer smoke`.
  These only run on a throwaway database (SQLite, or a MySQL database whose name ends in `_smoke`). CI runs them too.
  To go back to your normal local database afterwards, delete `web/sites/default/settings.emptydb.php`.

## Secrets
A script (`./scrips/create-keys-files.php`) is called on `composer install` which will create dummy keys files in the
`./keys` directory for all the secrets required by the site. You will need to add actual values to those files. The Key
module  and the required configuration to use the values contained in those files is automatically included. You may
optionally store the values in environment variables. The names of the environment variables should match the name of the file.

Files in the `./keys` directory are automatically excluded from Git.

Production also needs a `HASH_SALT` environment variable, which Drupal uses to secure one-time login links and form tokens.
Use a long random value, e.g. from `openssl rand -base64 55 | tr -d '\n'`. Local sites don't need one.
Unlike the secrets above, `HASH_SALT` is read directly by `settings.php`, so it doesn't use a file in `./keys`.

![Big Day Boston](web/themes/icons/logo-circle.png)
