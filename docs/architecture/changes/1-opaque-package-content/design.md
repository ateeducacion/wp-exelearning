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
editor dependencies, upgrade steps and provider behavior.

## Affected areas

The upload service streams entries to validated paths. WordPress resolves published files and
sets headers. The shared PHP class plans and streams byte ranges. The Media Library, block and
shortcode use the same sandbox permissions. The shared player attaches to the frames selected
by the plugin, releasing each player when its frame leaves the document.

## Data model or storage impact

No database migration. Public hashes and attachment metadata keep their existing meaning.
Unsaved edits stay in the local preview. The plugin needs no temporary draft tree or cleanup task.

## WordPress hooks/filters impact

The [upload limits](../../../HOOKS.md#filters), content origin and optional asset proxy
settings still apply to published packages. The two experimental draft ZIP filters are retired.

## REST API impact

A viewer route wraps the public document. The editor uses the REST nonce and attachment
permissions to save changes. Opening, refreshing and detaching a draft need no WordPress endpoint.

## Shortcode/block impact

Existing saved markup needs no migration. Teacher mode travels in the package URL.
Fullscreen expands the frame and player together.

## Security considerations

Verify the response CSP on direct links and deny raw document requests. Keep the REST nonce
in the trusted editor. If the editor lacks the isolated viewer, disable editing and client-side
exports. Published playback and the original ELPX download stay available.

## Privacy considerations

The managed player waits for a click before contacting a provider. Course scripts can make
other network requests. Remove any remaining private temporary files from test deployments.

## Accessibility considerations

The provider placeholder and close control are buttons. The inline player maintains the
lesson position on scroll and returns focus on close. A standalone viewer retains an iframe title.

## Internationalization considerations

Existing strings and the ten locale catalogs are unchanged. Rebuild translations with the
repository toolchain and run `make check-translations`.

## Backward compatibility

The published viewer works independently of the editor. The existing `v4.0.6` pin lacks
opaque preview. Pair this plugin with a matching editor before rollout. Browser-local previews
work with both permalink formats. Packages that expect persistent storage or unrestricted
external frames require review.

## Migration/rollout

Release the editor first. Update the plugin pin and Playground blueprint together. Check the
server guard, replace the whole plugin directory and purge cached viewer pages and scripts.
Keep the previous version available for rollback. Rolling back restores the older trust model,
so remove untrusted embeds first.

## Testing strategy

Run `make lint`, `make phpmd`, `make test-coverage`, `npm run test:js` and `make test-e2e`.
CI checks the shared media build hash. Signal Studio exercises both public renderers, Gutenberg
and the standalone tab. Run `make test-editor-preview` with the paired editor to cover unsaved
changes in the browser and detect draft uploads. Local playback checks supplement the stub provider.

## ADRs required or referenced

[ADR-1-01](../../adr/ADR-1-01-keep-package-scripts-in-an-opaque-origin.md) proposes the origin
boundary. ADR-72-01 covers editor bundling. ADR-156-01 records the package worker requirement.
