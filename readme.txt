=== eXeLearning ===
Contributors: intef
Tags: elearning, education, elpx, exelearning, learning
Requires at least: 6.1
Tested up to: 7.2
Stable tag: 0.0.0
Requires PHP: 8.0
License: AGPLv3 or later
License URI: https://www.gnu.org/licenses/agpl-3.0.html

WordPress plugin for eXeLearning content management. Upload, manage and embed eXeLearning .elpx files.

== Description ==

eXeLearning is a WordPress plugin that allows you to upload, manage and embed eXeLearning .elpx files directly in your WordPress site.

For more information, see the [full documentation on GitHub](https://github.com/exelearning/wp-exelearning).

== Installation ==

1. Upload the plugin files to the `/wp-content/plugins/exelearning` directory, or install the plugin through the WordPress plugins screen directly.
2. Activate the plugin through the 'Plugins' screen in WordPress.

== Frequently Asked Questions ==

= How do I embed an eXeLearning file? =

Upload your `.elpx` file to the Media Library, then embed it either with the eXeLearning Gutenberg block or with the shortcode `[exelearning id="123"]`, replacing `123` with the attachment ID of your file. You can also find this help under Settings → eXeLearning.

= What attributes does the [exelearning] shortcode support? =

`id` (required), `width` and `height` (pixels or percentages), `teacher_mode`, `teacher_mode_visible`, `show_download`, `download_formats`, `screenshot` and `fullscreen`. See the full shortcode reference at https://github.com/exelearning/wp-exelearning/blob/main/docs/SHORTCODES.md.

= How do I reveal teacher-only content? =

eXeLearning packages hide teacher-only content by default, and the teacher layer selector is also hidden unless you enable it. Add `teacher_mode_visible="1"` to the shortcode, for example `[exelearning id="123" teacher_mode_visible="1"]`, to make that selector available; the viewer then turns it on. A bare embed keeps the selector hidden.

= How do I show the package screenshot? =

Use `screenshot="poster"` to show the screenshot as a clickable poster that loads the content on click, or `screenshot="only"` to show just the image. Packages built with eXeLearning 4.0.1 or newer ship a screenshot; older packages fall back to the normal embed.

= Are there developer hooks? =

Yes. The plugin exposes actions and filters (all prefixed with `exelearning_`) for ELPX extraction, metadata, REST saves, shortcode rendering and styles. See https://github.com/exelearning/wp-exelearning/blob/main/docs/HOOKS.md.

== External services ==

ELPX files are stored and served by your WordPress site, and the bundled editor runs in the browser. The services below are contacted only when an author adds content from them; the request then comes from the browser of whoever edits, previews or views that content, and the provider receives that visitor's IP address, the usual browser request headers and the identifier of the requested content, and may set or read its own cookies.

* **YouTube** (youtube.com, youtube-nocookie.com): plays YouTube videos an author embeds or uses in video-based iDevices, through the YouTube IFrame Player API. Terms: https://www.youtube.com/t/terms - Privacy: https://policies.google.com/privacy
* **Vimeo** (player.vimeo.com): plays Vimeo videos an author embeds. Terms: https://vimeo.com/terms - Privacy: https://vimeo.com/privacy
* **Dailymotion** (www.dailymotion.com, geo.dailymotion.com): plays Dailymotion videos an author embeds. Terms: https://legal.dailymotion.com/en/terms-of-use/ - Privacy: https://legal.dailymotion.com/en/privacy-policy/
* **GeoGebra** (geogebra.org, cdn.geogebra.org): the GeoGebra iDevice sends the material identifier the author enters to https://www.geogebra.org/api/json.php, then loads the GeoGebra applet and that material whenever the activity is shown. Terms: https://www.geogebra.org/tos - Privacy: https://www.geogebra.org/privacy
* **EducaMadrid Mediateca** (mediateca.educa.madrid.org): plays Mediateca audio and video an author selects; for interactive videos from Mediateca it also loads Mediateca's player script. Legal notice, privacy and cookies: https://mediateca.educa.madrid.org/aviso-legal

Any other iframe, image or media URL an author inserts (for example Google Drive, H5P or another site) is loaded from that site under its own terms.

== Source Code ==

The plugin ships its PHP and WordPress integration scripts as human-readable source.
The bundled byte-range helper and its license are in `includes/vendor/content-delivery`.

The compiled host and child scripts in `assets/js/exe_external_media` match the embedded
editor's player. Run `bun run bundle:external-media` in the editor checkout at the commit in
`dist/static/.build-commit`. The output is in `public/app/common/exe_external_media/dist`.

The bundled eXeLearning editor (the `dist/static` directory) is a compiled artifact: minified JavaScript bundles, compiled stylesheets, and compressed non-executable data files (curricular datasets and editor data shipped as `*.json.zst`/`*.json.gz`, decoded in the browser by the bundled `fzstd` library). Its complete, non-compiled source code and build tools are publicly maintained at:

https://github.com/exelearning/exelearning

Each plugin release records the bundled editor version in the `.editor-version` file and the exact source commit in `dist/static/.build-commit`. The editor is built reproducibly from that repository with `make build-static` (Bun; see `scripts/build-static-bundle.ts`).

The plugin itself is developed at https://github.com/exelearning/wp-exelearning. Build the editor with `make build-editor` first. Then `make package` checks the viewer and assembles the ZIP with `wp dist-archive`.

== Changelog ==

= 0.0.0 =
* Initial release
* Site Health: report whether the web server hands out the pages of unpacked packages on its own. The README has the rule for servers that ignore .htaccess.
* Fix: interactive video iDevices load again. The content proxy's Content-Security-Policy now allows the video player scripts eXeLearning's own iDevices use (YouTube, Vimeo, EducaMadrid Mediateca).
* Document the external services the bundled editor contacts, and when.
* Add developer lifecycle hooks (actions and filters) for ELPX extraction, metadata, REST saves, shortcode rendering, and styles. See docs/HOOKS.md.
* The embedded editor is bundled exclusively in release packages; the runtime editor installer/updater was removed (ADR-72-01).
* Shortcode viewer: add a `fullscreen` attribute to show/hide the fullscreen button, support percentage `height` values, and render the Download and Fullscreen toolbar controls consistently with accessible names and correctly enqueued frontend styles and Dashicons.
* readme: add a Source Code section documenting the public repositories and build tools for the bundled compiled editor and the plugin (WordPress.org human-readable-code guideline).
