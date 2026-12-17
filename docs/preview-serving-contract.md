# Serving eXeLearning content in WordPress

## Published packages

Both the shortcode and block load a document from `exelearning/v1/content/{hash}/index.html`.
The Media Library's new-tab link opens `exelearning/v1/viewer/{hash}`. This small WordPress page
hosts the same frame and player. A direct visit to the content URL still gets a
[response sandbox](https://developer.mozilla.org/en-US/docs/Web/HTTP/Reference/Headers/Content-Security-Policy/sandbox).
The raw document has no trusted parent to play external video.

Theme and author scripts run in the package. They cannot read the WordPress DOM, cookies or
persistent storage through browser APIs. The child supplies per-document storage for old scripts.
Reloading can lose progress. The sandbox permits forms and downloads. It blocks package pop-ups.
The host can open an HTTP(S) link in a new tab without an opener after checking the focused frame,
recent user activation and the destination. These checks cannot establish author intent or block all
network requests.

WebKit can reject local requests from opaque documents under `connect-src 'self'`. With path-based
REST URLs, the policy also names the current package directory on the serving origin. This lets
the course load templates, 3D models and assessment data. Use pretty permalinks for these features.
With plain permalinks a query parameter cannot restrict a CSP source to that package.

Local module scripts and module preloads use the proxy for anonymous CORS, including modules
whose filenames end in `.js`. Classic scripts still use direct uploads by default.

The Interactive Video iDevice reads the video from a link and treats an absolute HTTP(S) link as
an external provider. Local video links use a root-relative proxy path so they stay local on both
permalink formats. Ordinary media sources keep their existing delivery path.

Both package and snapshot responses use `frame-src 'self'` so parsing an iframe cannot start
a second provider request. External sites must go through the trusted viewer or a link.
The shared player handles supported embeds after a click. It reconstructs the provider URL from
validated data and positions the player inside the visible package. Interactive activities with
playback controls can use a separate panel to keep their questions visible. Unrecognized embeds
have a link fallback. Author code can make requests of its own.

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
The Content Delivery runtime validates preview ZIPs before publication, checks actual file
sizes and CRCs, and leaves WordPress in charge of forbidden paths and snapshot ownership.
The entry limit counts each file and directory once, including implicit parent directories.
New previews require portable names. A replacement ZIP containing `what?.txt` is refused and
the existing snapshot remains available. On Unix, `what%3F.txt` still reads a literal
`what?.txt` in an older snapshot, subject to the same access and containment checks.

The PHP files in `includes/vendor/content-delivery` come from
[Content Delivery 20816de47](https://github.com/ateeducacion/exelearning-content-delivery/tree/20816de47e93c0829cede02117f828d9fafc45d7).
From that checkout, set `PLUGIN` to the absolute plugin directory and run

```sh
php tools/embed.php ExeLearningWP "$PLUGIN/includes/vendor/content-delivery"
```

## Embedded editor

The version of the editor in `.editor-version` is unchanged. The published viewer ships its own
isolation. Editor previews require a compatible build of eXeLearning. A browser-only preview
can reuse the editor's existing files locally. A build using the hosted preview protocol gets
`previewSnapshot` from the bootstrap page when pretty permalinks are enabled.

| Route under `exelearning/v1` | Access and result |
| --- | --- |
| `POST preview-session/{attachmentId}` | Upload a complete ZIP in `snapshot`. Pass `previewId` to replace it. Returns `previewId` and `previewUrl`. |
| `DELETE preview-session/{attachmentId}/{previewId}` | Revoke the current user's preview of that attachment. |
| `GET preview/{previewId}/{path}` | Read a file using the private link. No login or nonce is needed for reads. |

Management requires upload permission and permission to edit the attachment. The browser sends
the REST nonce only with management requests. Only the same author and attachment can replace or
delete the snapshot. Treat the URL as a secret. Anyone with the URL can read the draft until
revocation or 30 minutes of inactivity. An expired read fails and the next upload collects expired
directories. Do not put draft URLs in analytics or public caches. Use a private system temporary
directory outside the web root. See [upload limits](HOOKS.md#filters). Server, proxy and PHP
upload limits still apply. New uploads can temporarily need space for two copies during replacement.

## Reproducing the player

The library under `assets/js/exe_external_media/` is the same distribution used by the
[Moodle plugin](https://github.com/ateeducacion/moodle-mod_exelearning/pull/1) development build.
The source is dual licensed under AGPL-3.0-or-later or GPL-3.0-or-later.
The bundles come from [eXeLearning f2cc20560](https://github.com/ateeducacion/exelearning/tree/f2cc2056055f855c91c9db584ccf16d7aa9b037a).
In a clean checkout of that revision, with the plugin directory in `$PLUGIN`, run

```sh
bun install --frozen-lockfile
bun run bundle:external-media
diff -r public/app/common/exe_external_media/dist "$PLUGIN/assets/js/exe_external_media"
```

The CI workflow verifies the two bundles against an independently pinned build hash.
`make test-e2e ARGS=opaque-preview.spec.js` verifies the user flows in Chromium and Firefox.
It checks the SHA-256 of [Signal Studio](https://raw.githubusercontent.com/ateeducacion/elpx-test-corpus/63578decd28e2dac6c231321f4cd5fbb53884125/corpus/valid/preview-isolation.elpx) before import and stubs the
media provider. For offline runs, put the same file at `tests/fixtures/preview-isolation.elpx`.
