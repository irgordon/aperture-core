# Testing tools

Follow [owner review](../ENGINEERING.md#owner-review) for scope and acceptance.

- `php tests/test-router.php` checks route matching without loading WordPress.
- `composer check` runs PHP coding standards, static analysis, the route test
  and repository consistency checks.
- Playwright can automate browser interactions when the owner approves a
  specific workflow. It is optional.

The route check does not exercise plugin activation, HTTP responses or DNS.
