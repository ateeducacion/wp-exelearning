---
id: ADR-1-01
title: "Keep package scripts in an opaque origin"
status: Proposed
date: 2026-12-17
tracking_issue: 1
deciders: ["https://github.com/ateeducacion/wp-exelearning/pull/1"]
related:
  prs: [1]
  changes: ["1-opaque-package-content"]
  adrs: ["ADR-72-01", "ADR-156-01"]
external_refs:
  - "https://github.com/exelearning/wp-exelearning/pull/56"
  - "https://github.com/ateeducacion/exelearning/pull/55"
  - "https://github.com/ateeducacion/moodle-mod_exelearning/pull/1"
supersedes: []
superseded_by: []
ai_assistance:
  tool: "OpenAI Codex"
  model: "GPT-6"
---

# ADR-1-01: Keep package scripts in an opaque origin

## Context

Styles, iDevices and authored HTML can all supply executable code. At `c3e1c85`,
`public/class-shortcodes.php` and `includes/class-elp-upload-block.php` allowed both
scripts and same-origin access. The same document can also be opened from the Media Library.

## Problem

How can a course run its own JavaScript without giving it access to the WordPress page or
breaking video playback when the teacher opens the viewer in a tab?

## Decision drivers

Protect admin and visitor sessions, retain custom styles, keep the same behavior in Gutenberg
and on the front end, and support large media within ordinary PHP memory limits.

## Alternatives considered

### Filter course code

Removing scripts also removes interactions expected by the author. A filter would have to
cover all document and style entry points.

### Require a dedicated domain

A separate origin is useful additional isolation but requires a second serving configuration
for every site. Keep the existing origin filter optional.

### Use the browser sandbox at both boundaries

The [HTML sandbox flags](https://html.spec.whatwg.org/multipage/browsers.html#sandboxing)
also apply to child frames. A provider that needs its own origin can run in a frame created
by the trusted host after it validates the request.

## Evidence

At `3f622f0`, `tests/e2e/opaque-preview.spec.js` checks the origin, script output, new tab,
range responses and player position using [Signal Studio](https://github.com/ateeducacion/elpx-test-corpus/blob/63578decd28e2dac6c231321f4cd5fbb53884125/corpus/valid/preview-isolation.elpx).
`tests/unit/ElpFileServiceTest.php` exercises streaming extraction with a bounded PHP heap.
In browser tests the released `v4.0.6` editor used a worker or blob URL and allowed
same-origin scripts. The paired static editor previews unsaved text locally with an
opaque origin. Neither editor submitted a temporary archive.

## Decision

Use an iframe sandbox without `allow-same-origin` and a
[response sandbox](https://developer.mozilla.org/en-US/docs/Web/HTTP/Reference/Headers/Content-Security-Policy/sandbox)
on package documents. Use the same rule for a direct visit. Keep player creation and the
editor's REST credentials outside the package. A new viewer tab owns its own host.
Build unsaved previews in the embedded editor. Remove the draft upload, storage and
serving routes. Require a compatible editor and a matching player at packaging time.

## Consequences

### Positive

A course can run its theme and authored scripts while the parent controls the provider,
player bounds and document navigation policy.

### Negative

The package loses persistent browser storage. Loading a provider may require a second click.
Opening the raw document has no media host.

### Neutral

The ELPX format, shortcode parameters, block attributes and WordPress save flow stay unchanged.

## Risks

A server that exposes raw extracted documents bypasses the response policy. Verify the deployment
rules in the [serving contract](../../preview-serving-contract.md). A course may still send network
requests. Mixing files from incompatible plugin builds can bypass the missing-editor check.

## Validation

Run `make test-coverage`, `npm run test:js`, `make test-e2e` and the bundle verifier.
Use `make test-editor-preview` with a matching build to exercise unsaved changes, refresh
and detachment. In a real browser also check provider playback and seeking with a large local video.

## Follow-up work

Release the compatible editor first and update the release pin and Playground blueprint together.
Check Playground separately because delivery through a service worker depends on the frame's origin.

## References

- [WordPress implementation and discussion](https://github.com/ateeducacion/wp-exelearning/pull/1)
- [Design and rollout](../changes/1-opaque-package-content/design.md)
- [Shared Moodle approach](https://github.com/ateeducacion/moodle-mod_exelearning/pull/1)
