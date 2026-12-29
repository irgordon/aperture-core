# WordPress Coding Style & Architecture Guidelines

## 1. Standards, Structure & Naming

Follow [ADR 0005](../adr/0005-source-and-documentation.md). Write self-explanatory names. Update the [PHP reference](../wiki/SYMBOLS.md) with the code.

Use lowercase words separated by underscores for variables, functions and methods. Use capitalized words separated by underscores for class names and uppercase words separated by underscores for constants. Keep PSR-4 filenames consistent with their class names.

- **WordPress Coding Standards (WPCS):** Format all PHP, JS, and CSS according to official WPCS (tabs for indentation, Yoda conditions in PHP, proper spacing inside parentheses). PHPCS checks PHP; `@wordpress/scripts` checks JS and CSS.
- **Avoid Global Collisions:** Always use PHP namespaces or the `ApertureCore` namespace (PSR-4) or the `aperture_` prefix for all functions, classes, constants, hooks, option keys, and database tables.
- **Internationalization (i18n):** Wrap all user-facing strings in WordPress translation functions (`esc_html__()`, `esc_html_e()`, `__()`, etc.) using the `aperture-core` text domain.
- **Prefer Simplicity:** Choose straightforward, readable solutions over over-engineered abstractions.

### Minimal PHPDoc

Use the same rule for plugin files, unit tests and fixtures.

- **Files.** Start each PHP file with a short purpose line and `@package ApertureCore`. In the plugin entry point, keep the WordPress metadata and package tag in one header.
- **Classes, functions and methods.** Use one short sentence. Prefer a single line when no tags are needed, such as `/** Render Projects. */`.
- **Tags.** Keep required `@param` and `@return` tags concise. Preserve precise types that static analysis needs, including array shapes.

Keep required translator hints. Leave implementation narratives, revision history and test explanations out of the code. Record decisions in ADRs and expected outcomes in the [unit test summaries](../wiki/UNIT-TESTS.md).

## 2. Security (Non-Negotiable)

Apply the [security invariants](../governance/SECURITY.md#mandatory-security-invariants) at the request, service, database and output boundaries.

- **Validate before transformation.** Check presence, scalar type, length and shape. Remove WordPress slashes once from slashed form values with `wp_unslash()`. REST parameters are already unslashed. Retain original bytes for signed or binary input. Validate each field against its own contract before lossy cleanup. Reject invalid structured values.
- **Identifiers and machine fields.** For positive form IDs and versions require canonical decimal digits, no leading zero, a positive value and an exact in-range integer round trip. Reject whitespace, signs, fractions and overflow. Do not repair them with trimming, `absint()`, string sanitization or a cast. Require actual integers for JSON integer fields. Apply each field’s bounds, including zero where explicitly valid for chunk indices or attempt counts. Check actions against a strict allowlist and opaque references against their exact format.
- **Text and stored values.** Validate permitted characters, encoding and lengths. Normalize display text only where the field permits it, then check the result. Validate email addresses before cleanup can change the recipient. Recheck stored values and provider responses before use. Never deserialize untrusted PHP objects.
- **Escape at output.** Use `esc_html()`, `esc_attr()` and `esc_url()` for their respective contexts. Use an explicit HTML allowlist for permitted rich text. Keep untrusted strings out of executable JavaScript. Use safe structured data and text rendering. Follow a local `wp_safe_redirect()` with `exit`.
- **Authorization and request integrity.** Check capabilities with `current_user_can()` and resolve the actual stored object and relationship. Use owner identity or assignment as required. Check the method and an action-specific nonce for browser form and AJAX mutations. Give every REST route a `permission_callback`. Document intentionally public routes and compensating controls in the relevant decision. Cookie-authenticated WordPress REST calls use `wp_rest` through `X-WP-Nonce`. Use the approved authentication mechanism for other callers. Protect client writes with a session-bound token. Check sensitive retries separately.
- **Database access.** Use appropriate native query APIs or `$wpdb->prepare()` for every variable part of custom SQL. Use typed placeholders and `%i` for approved identifiers. Keep structural SQL in code-owned definitions. Allow only mapped sort fields and `ASC` or `DESC`. Apply `esc_like()` before preparing a LIKE value. Fixed statements without parameters may remain literal. Enforce scope before counts and pagination, bound work, check affected rows and keep raw errors private. Commit related state and required receipts together.

## 3. Core APIs & Plugin Architecture
- **Use Native APIs:** Do not reinvent what WordPress core provides. Use the HTTP API (`wp_remote_get()` / `wp_remote_post()`) instead of cURL, the Settings/Options API, the Filesystem API, and `wp_enqueue_script()` / `wp_enqueue_style()` instead of hardcoded `<script>` or `<link>` tags.
- **Never Bootstrap WordPress Manually:** Do not `require` or `include` `wp-load.php` or `wp-config.php`. Loading a specific admin include is allowed when its API requires it (e.g., `require_once ABSPATH . 'wp-admin/includes/upgrade.php';` before `dbDelta()`).
- **Verify All Hooks:** Only use actions and filters that are documented and verified to exist in WordPress core (or explicitly defined by this project). Do not invent, guess, or assume hook names.

## 4. Modern WordPress Practices
WordPress has decades of legacy patterns; prefer current, maintained approaches:
- **Endpoints:** Use the **REST API** (`register_rest_route()`) instead of `admin-ajax.php` for new asynchronous requests.
- **UI & Content:** Prefer **Block Editor** patterns (`block.json`, `theme.json`, Interactivity API) over legacy shortcodes, metaboxes, or classic widgets where appropriate.
- **HTML Manipulation:** Use `WP_HTML_Tag_Processor` instead of regex for modifying HTML attributes and tags.
- **Modern PHP:** The minimum PHP version for Studio is 8.4. Use clean, modern PHP (typed properties, match expressions, nullsafe operators, typed class constants) and nothing that requires a newer version than the supported floor unless explicitly gated. Analyze new code at PHPStan maximum level; do not introduce new unresolved findings or weaken the ruleset.

## 5. Performance & Caching
- **Bound Your Queries:** Never use `'posts_per_page' => -1` on unbounded datasets. Set reasonable limits, and use performance flags like `'no_found_rows' => true` and `'fields' => 'ids'` when pagination or full post objects aren't needed.
- **Cache Expensive Operations:** Use the Object Cache (`wp_cache_get()` / `wp_cache_set()`) and Transients (`get_transient()` / `set_transient()`) for heavy queries or external API calls, with clear invalidation strategies.
- **Load Assets Conditionally:** Only enqueue scripts and styles on the specific front-end pages or admin screens where they are actually used.

## 6. Think the WordPress Way
- WordPress does not always follow uniform naming conventions or strict OOP patterns (e.g., `get_the_ID()` vs. `the_title()`, `wp_insert_post()` vs. `wp_update_post()`). Do not assume symmetry—verify exact function signatures, parameter orders, and return types against core behavior.

## 7. Plugin Lifecycle & Data
- **Direct Access:** PHP files that execute code on load start with `defined( 'ABSPATH' ) || exit;`.
- **Separate Paths:** Handle activation, deactivation, upgrade, and uninstall separately. Deactivation never deletes user data.
- **Schema Upgrades:** Version every schema change and make it safe to run twice. Activation hooks do not run on plugin updates, so check the stored version on load.
- **Multisite:** Network activation is not supported.
- **Privacy:** Personal data requires exporter and eraser support.

## 8. Testing
- Add or update tests for behavior changes, including denied-permission and invalid-input cases.
- A clean PHPCS run does not prove that authorization, caching, or query bounds are correct. Review them directly.
