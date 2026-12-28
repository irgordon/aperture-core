# 0001 · One studio on one WordPress site

**Date** 2026-12-26  
**Status** The owner set the single-studio scope and distribution channels. The permission defaults and technical details below are proposed for implementation.

## Context

The photographer owns the website, handles client work and maintains the plugin. Some shoots need help. Creating a project must work on the first day with only the owner's account. An assistant who helps with a shoot needs no visibility into the rest of the studio.

## Decision

- Ship one WordPress plugin, using the site's database, users, scheduled jobs and email. Keep project decisions in PHP functions and classes that can be tested without loading WordPress.
- Store one set of studio settings. A project can override relevant terms. Omit studio registration, studio switching, cross-site synchronization, subscriptions and tenant identifiers.
- Let the owner run every workflow. Give staff individual WordPress accounts and explicit project assignments. Require separate permission to release files. Keep client access separate from staff accounts.
- Configure one storage destination for new files and one payment method per obligation. Preserve the provider on existing records. Support the alternatives in the [PRD](../product/PRD.md) within this plugin.
- Distribute one built ZIP per release from GitHub Releases or the owner's website. The owner decides when to install it. Keep release files separate from client media.
- Keep documentation under `docs/`, except for the root README and changelog. Load the nested [agent instructions](../governance/AGENTS.md) and PHP rules explicitly.

## Consequences

The owner can operate a local-storage studio without cloud credentials or an online payment account. The site is the point of failure for the portal, so recovery must include the database, private media and encryption key. WordPress account security and prompt patching are essential. Signed links already issued can work until expiry. Use a plugin-mediated transfer where immediate revocation is required.

## Rollback and migration

This revision is documentation only. The original files contain no database or deployed code to migrate. Before implementation, amend this decision if the operating model changes. Once deployed, restore the matching database, plugin, settings and media together after a failed schema upgrade. Disable outbound mail and payment processing during restore checks. Never infer new staff assignments from old role names.

Future multi-studio support would require a separate decision and data isolation design. It is outside this project.
