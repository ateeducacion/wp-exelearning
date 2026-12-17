---
tracking_issue: 1
title: "Isolate published packages and editor previews"
authors: ["https://github.com/ateeducacion/wp-exelearning/pull/1"]
status: draft
date: 2026-12-17
implementation_prs: [1]
related_adrs: ["ADR-1-01", "ADR-72-01", "ADR-156-01"]
related_changes: ["68-stale-content-url-redirects", "89-block-api-version-3"]
external_refs:
  - "https://github.com/exelearning/wp-exelearning/pull/56"
  - "https://github.com/ateeducacion/exelearning/pull/55"
  - "https://github.com/ateeducacion/moodle-mod_exelearning/pull/1"
  - "https://github.com/ateeducacion/elpx-test-corpus/pull/7"
supersedes: []
superseded_by: []
ai_assistance:
  tool: "OpenAI Codex"
  model: "GPT-6"
---

# Isolate published packages and editor previews

## Current behavior

At `c3e1c85`, the shortcode and block gave package scripts same-origin access. The block
editor reached into the child document. The extraction loop in `includes/class-elp-file-service.php`
materialized each entry in PHP, which exhausted a 128 MiB memory limit on a 200 MiB clip.

## Proposed design

At `3f622f0`, the content proxy inserts a shared child script before the package scripts.
The nearest trusted parent hosts the player. It can be a WordPress page, Gutenberg canvas
or viewer tab. The [serving contract](../../../preview-serving-contract.md) lists the routes,
editor dependencies, ZIP limits and provider behavior.

## Affected areas

The upload service streams entries to validated paths. The content proxy and temporary preview
share MIME mapping and HTTP byte-range handling. The Media Library, block and shortcode use the
same sandbox permissions. The editor bootstrap advertises the hosted preview transport when available.

## Data model or storage impact

No database migration. Public hashes and attachment metadata keep their existing meaning.
Private snapshots are staged outside uploads. A full ZIP replaces the previous tree after
validation. Expiration is checked on access and idle directories are collected on writes.

## WordPress hooks/filters impact

Two [preview limits](../../../HOOKS.md#filters) bound file count and expanded size. The
existing content origin and optional asset proxy settings still apply to public packages.

## REST API impact

A viewer route wraps the public document. Separate snapshot management and read routes
keep credentials off asset requests. The editor uses the REST nonce for writes.
Permission checks use the matched attachment ID.

## Shortcode/block impact

Existing saved markup needs no migration. Teacher mode travels in the package URL.
Fullscreen expands the frame and player together.

## Security considerations

Verify the response CSP on direct links and deny raw document requests. Snapshot IDs use
`random_bytes()` because [WordPress 6.1](https://github.com/WordPress/WordPress/blob/6.1/wp-includes/functions.php#L7096-L7111)
used `mt_rand()` for UUID generation. The owner and attachment must both match for a replacement
or deletion. A private read still requires the exact URL.

## Privacy considerations

The managed player waits for a click before contacting a provider. Course scripts can make
other network requests. Exclude preview URLs from public caches and analytics.

## Accessibility considerations

The provider placeholder and close control are buttons. The inline player maintains the
lesson position on scroll and returns focus on close. A standalone viewer retains an iframe title.

## Internationalization considerations

Existing strings and the ten locale catalogs are unchanged. Rebuild translations with the
repository toolchain and run `make check-translations`.

## Backward compatibility

The viewer works with the pinned editor distribution. The editor's own preview depends on
its build. Plain permalinks omit the hosted snapshot configuration. Packages that expect
persistent storage or unrestricted external frames require review.

## Migration/rollout

Verify the web server guard before deployment, update the plugin and purge cached embed HTML.
Keep the previous version available for rollback. Rolling back restores the older trust model,
so remove untrusted embeds first. Replace the temporary media source patch with the upstream tag
when available.

## Testing strategy

Run `make lint`, `make phpmd`, `make test-coverage`, `npm run test:js` and `make test-e2e`.
CI checks the shared media build hash. Signal Studio exercises both public renderers, Gutenberg,
the standalone tab and the draft lifecycle. Local playback checks supplement the stub provider.

## ADRs required or referenced

[ADR-1-01](../../adr/ADR-1-01-keep-package-scripts-in-an-opaque-origin.md) proposes the origin
boundary. ADR-72-01 covers editor bundling. ADR-156-01 records the package worker requirement.
