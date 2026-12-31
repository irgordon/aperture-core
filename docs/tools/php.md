# PHP and Composer

Use `php -v` to identify the shell runtime and `php -m` to list extensions.
PHP-FPM handles web requests and may use a different PHP version.

Composer manages development dependencies. Once approved, `composer install`
prepares local tools under `vendor/`. Keep that directory out of the plugin ZIP.
