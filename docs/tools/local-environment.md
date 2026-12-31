# Local environment

The Mac setup can use Caddy for HTTPS, dnsmasq for local domain resolution,
PHP-FPM for WordPress, MariaDB for storage and Mailpit to capture test email.
Homebrew manages local packages. Use `brew services list` to inspect its services.

Point the site and client host at one installation. Confirm the active database
client with `mysql --version` when both MariaDB and MySQL are installed.
