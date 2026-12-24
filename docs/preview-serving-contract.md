# Serving eXeLearning content in WordPress

## Published packages

**Anyone with a published package URL can open it.** WordPress can restrict the
page, attachment metadata and editing separately. Marking a page private does
not restrict the viewer or content URL. Publish only material intended for
anyone with the link.

Both the shortcode and block load a document from `exelearning/v1/content/{hash}/index.html`.
The Media Library's new-tab link opens `exelearning/v1/viewer/{hash}`. This small WordPress page
hosts the same frame and player. A direct visit to the content URL still gets a
[response sandbox](https://developer.mozilla.org/en-US/docs/Web/HTTP/Reference/Headers/Content-Security-Policy/sandbox).
The raw document has no trusted parent to play external video.

Theme and author scripts run in the package. They cannot read the WordPress DOM, cookies or
persistent storage through browser APIs. The child passes temporary course storage along local page links.
Reloading can lose progress. The sandbox permits forms and downloads. It blocks package pop-ups.
The host can open an HTTP(S) link in a new tab without an opener after checking the focused frame,
recent user activation and the destination. These checks cannot establish author intent or block all
network requests.

Course pages keep their framing policy. HTML under `content/resources/` can
be an embedded website. Only those documents omit `X-Frame-Options` and
`frame-ancestors` because their course parent has an opaque origin.
Other sites can also frame them if they have access to the URL. The
response sandbox and file access checks still apply.

The shared player offers the original file only when this viewer has an enabled
ELPX download button. It verifies the active frame and a recent user gesture.
The course supplies no URL. A standalone course keeps its own download function.

WebKit can reject local requests from opaque documents under `connect-src 'self'`. With path-based
REST URLs, the policy also names the current package directory on the serving origin. This lets
the course load templates, 3D models and assessment data. Use pretty permalinks for these features.
With plain permalinks a query parameter cannot restrict a CSP source to that package.

Local module scripts and module preloads use the proxy for anonymous CORS, including modules
whose filenames end in `.js`. Classic scripts still use direct uploads by default.

The Interactive Video iDevice reads the video from a link and treats an absolute HTTP(S) link as
an external provider. Local video links use a root-relative proxy path so they stay local on both
permalink formats. Ordinary media sources keep their existing delivery path.

Package responses use `frame-src 'self'` so parsing an iframe cannot start
a second provider request. External sites must go through the trusted viewer or a link.
The shared player handles supported embeds after a click. It reconstructs the provider URL from
validated data and positions the player inside the visible package. An ordinary embed plays in its
own box. A video that an activity drives, in Interactive Video and the question games, plays inside
that activity's video area. Unrecognized embeds have a link fallback. Author code can make requests
of its own.

WordPress registers `[data-exe-player] > iframe[sandbox]` with
`window.exeExternalMediaHost.observe()`. The shared host handles attachment and teardown
as frames enter and leave the page. Gutenberg uses its canvas window and releases its player
when the component unmounts. WordPress owns the frame markup, poster and fullscreen controls.
The host draws the player over the frame, as a child of the frame's parent element.
The shortcode, block, block editor, viewer and attachment preview frames carry
`allow="fullscreen *"`, so a game's own fullscreen button works. A bare `fullscreen` names the
origin of the frame's address, which the sandboxed package never has. The two Media Library
modal thumbnails take no pointer and carry no `allow`.

**Deployment check.** A server must deny direct requests for package documents under
`wp-content/uploads/exelearning/`. The upload handler writes the Apache rules. Servers that ignore
`.htaccess` need an equivalent rule. A simple alternative for nginx is to enable **Content delivery**
asset proxying in the plugin and deny the entire extraction directory, adjusting the prefix for the
site's actual uploads URL.

```nginx
location ^~ /wp-content/uploads/exelearning/ {
    deny all;
}
```

Check a raw `{hash}/index.html` URL for HTTP 403 or 404 and the content route for HTTP 200 with a
sandbox CSP. Do not cache away those headers. If using a dedicated content origin, also serve the
child bundle at the plugin asset path on that origin. The proxy uses anonymous CORS for package
assets, including fonts referenced by CSS. Images and large media can still use the server's
static file path. The proxy supports single byte ranges, validators and streaming.
The HTTP adapter releases removable PHP output buffers before sending file bytes.
Even a 4 KiB output buffer can copy an entire memory-mapped video into PHP memory.
Keep non-removable output filters and compression off these routes.

WordPress validates [ordinary uploads](HOOKS.md#filters), resolves package paths, rewrites HTML
and CSS, and sets response headers. For other files `AssetResponse` plans the HTTP response and
streams the selected bytes. If delivery fails before headers go out, the proxy returns
a non-cacheable 500. A truncated transfer ends without an error body. The helper ships with its license under `includes/vendor/content-delivery`.
To verify those files, check out
[Content Delivery bbf35dbbe](https://github.com/ateeducacion/exelearning-content-delivery/tree/bbf35dbbeb66c4834ebbae8dcf414d0d56bfbe1f)
and set `PLUGIN` to the absolute plugin directory. Omit `--check` to refresh both files.

```sh
php tools/embed.php ExeLearningWP "$PLUGIN/includes/vendor/content-delivery" --check
```

## Embedded editor

The trusted editor reads the selected attachment. It builds previews from the current document
and local assets in the browser, including unsaved edits. Refresh and detached preview use the
same approach with plain and pretty permalinks. Opening a preview never uploads a draft ZIP.
Saving still uses the WordPress REST nonce and requires permission to edit the attachment.
The editor and WordPress retain those credentials outside the package.

The first editor revision with local opaque preview was
[e71f09c37](https://github.com/ateeducacion/exelearning/commit/e71f09c37d44b4652c11e39424a84b22b7606af0).
For this branch use complete eXeLearning [5a3156e9d](https://github.com/ateeducacion/exelearning/commit/5a3156e9d388f277a70261aeef7b05c5f9afe04f)
or a release containing those changes and the identical player. With the Save button hidden,
Ctrl/Cmd+S must reach WordPress without downloading a local copy. The player revision alone
does not identify the editor. The existing `v4.0.6` pin predates isolation.
It used a service worker or blob URL and allowed same-origin access. No numbered compatible
release is pinned yet. Before rollout, publish the matching editor first and update
`.editor-version` and the Playground blueprint together.

To test this draft with the same page preparation as the standalone reader,
build the editor from the reviewed commit and verify the paired player.

```sh
EXELEARNING_EDITOR_REPO_URL=https://github.com/ateeducacion/exelearning.git \
EXELEARNING_EDITOR_REF=5a3156e9d388f277a70261aeef7b05c5f9afe04f \
EXELEARNING_EDITOR_REF_TYPE=branch make build-editor
make check-editor-viewer
```

The editor bootstrap resolves the attachment URL once. The modal and hidden export
frame wait for `DOCUMENT_LOADED` with `projectImported: true` before requesting an
export. `DOCUMENT_LOAD_ERROR` leaves the attachment unchanged. Only the hidden frame
sets `usePackageTheme` so a download can keep the packaged style without installing
it in the editor. A raw ELPX download still uses the original attachment.

The host waits up to 60 seconds for the editor to export the project.
A timeout releases the controls and invalidates that request ID before
any upload starts. Once a write has started, that deadline no longer
applies. A missing or ambiguous response leaves the editor open. Check
the Media Library before retrying, especially when creating a file.

At runtime the plugin requires both `dist/static/index.html` and `dist/static/app/preview.html`
for editing and editor-based exports. A legacy or missing bundle leaves published packages
and ELPX downloads available. `make package` also runs `make check-editor-viewer` to compare
the embedded manifest and both player bundles byte for byte. Replace the whole plugin directory
on upgrade so files from different builds cannot mix. Purge cached viewer pages and scripts.

Sites that tested an earlier draft of this PR lose access to its temporary preview URLs on
upgrade. Remove any remaining private files for that test site from the system temporary
directory using the site's maintenance process. The former directory was named
`exelearning-preview-` followed by `wp_hash( ABSPATH . '|' . get_current_blog_id() )`.
Check the site and directory owner first. Published packages and uploads need no migration.

## Reproducing the player

The library under `assets/js/exe_external_media/` is the same distribution used by the
[Moodle plugin](https://github.com/ateeducacion/moodle-mod_exelearning/pull/1) development build.
The source is dual licensed under AGPL-3.0-or-later or GPL-3.0-or-later.
The bundles come from [eXeLearning 5a3156e9d](https://github.com/ateeducacion/exelearning/tree/5a3156e9d388f277a70261aeef7b05c5f9afe04f).
In a clean checkout of that revision, with the plugin directory in `$PLUGIN`, run

```sh
bun install --frozen-lockfile
bun run bundle:external-media
diff -r public/app/common/exe_external_media/dist "$PLUGIN/assets/js/exe_external_media"
```

Run `make verify-player` with Node to check both bundles against the build hash pinned
in the Makefile. CI runs this check on source checkouts. When updating the player,
review the upstream build hash and update the pin and generated files together.
`make package VERSION=x.y.z` runs this check and compares the embedded player before
creating the release ZIP. The release workflows record the selected editor ref in
`.editor-version` before packaging. For a local release build, set that marker to the
editor ref you built. `npm run package` exports tracked sources without the editor.

`make test-e2e ARGS=opaque-preview.spec.js` verifies the user flows in Chromium and Firefox.
It checks the SHA-256 of [Signal Studio](https://raw.githubusercontent.com/ateeducacion/elpx-test-corpus/63578decd28e2dac6c231321f4cd5fbb53884125/corpus/valid/preview-isolation.elpx) before import and stubs the
media provider. For offline runs, put the same file at `tests/fixtures/preview-isolation.elpx`.

Run `make test-editor-preview` with the paired editor built. It opens Signal Studio from the
Media Library, edits the document twice, checks the preview and detached tab for an opaque
origin and watches for unexpected requests to WordPress. In a source checkout without the
editor, the normal E2E suite checks the missing-editor redirect instead.
