# Coding Standards

Aperture Core keeps its codebase small, readable, and native to WordPress, with no build step or third-party runtime packages. It depends only on the [platform requirements](ARCHITECTURE.md#platform-requirements).

## Core Principles

- **WordPress standards:** All development MUST follow the [WordPress Coding Standards](https://developer.wordpress.org/coding-standards/wordpress-coding-standards/) and the [Plugin Handbook](https://developer.wordpress.org/plugins/).
- **No runtime dependencies:** Use native PHP 8.4 features and built-in WordPress APIs. Composer packages are strictly for local linting and testing and do not ship inside the plugin.
- **Explicit file loading:** Name class files `class-*.php` and load them explicitly from the plugin entry point rather than bundling an autoloader.
- **Strict typing:** Include `declare(strict_types=1);` and explicit parameter and return types in PHP files.

## Simplicity and reuse

- Check existing classes, functions, constants and variables first. Reuse them
  when the meaning, lifetime and responsibility match.
- Keep one implementation of each business rule. Extract a helper only when
  it clarifies a responsibility or removes real duplication.
- Prefer early returns and guard clauses. Avoid placeholder files, unused
  arguments and wrappers for hypothetical future features.
- Aim for two levels of nesting. Keep sequential guards together when they
  express one operation. See [engineering limits](ENGINEERING.md#development-and-checks).
- Aim for focused functions of about 40 lines and three parameters or fewer.
  Review longer signatures or bodies for clarity before splitting them.

## Naming & Identifiers

- **Plugin Name:** `Aperture Core`
- **Slug & Text Domain:** `aperture`
- **Namespace:** `Aperture` (and `Aperture\Integrations` for optional adapters)
- **Database & Option Prefix:** `aperture_`

## Templates, Escaping & Input Handling

- Unslash and sanitize request inputs (`$_GET`, `$_POST`, `$_SERVER`) immediately upon reading them.
- Escape every dynamic value at the point of output (`esc_html()`, `esc_attr()`, `esc_url()`, `esc_textarea()`).
- Prepare all SQL queries with `$wpdb->prepare()`.

## Frontend Assets

- Write plain, modern CSS and vanilla JavaScript with zero external UI frameworks or bundler requirements.
- Design mobile-first so gallery grids, cover focal points, sticky selection bars, and swipeable lightboxes work smoothly on phones as well as desktops.
- Keep galleries usable when JavaScript is unavailable by using standard links and form submissions as progressive foundations.

## Where Explanations Belong

Code and standing documents state what is true now. They MUST NOT narrate how it got there.

| Content | Location |
| --- | --- |
| Technical reasoning, alternatives, trade-offs, design decisions | `docs/adr/NNNN-title.md` |
| Summaries of changes, investigations, spikes, host findings, addenda | `docs/notes/YYYY-MM-DD-topic.md` or `docs/notes/<topic>.md` |
| User-visible release changes | `CHANGELOG.md` |

- Do not put reasoning or change summaries in code comments, `README.md`, `AGENTS.md` or `docs/*.md`.
- A code comment may state a constraint the code cannot show, in one or two lines.
- Keep tool references in `docs/tools/` and practical guides in `docs/wiki/`.
- Keep the root README centered on the product, with a centered heading,
  Shields.io technology badges, documentation links, explicit license and no emoji.
- Keep the changelog brief. Keep only upcoming work in the roadmap.
- Do not create other summary or report files.
- Supersede an accepted ADR with a new one; do not rewrite it.
