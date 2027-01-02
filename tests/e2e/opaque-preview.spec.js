/**
 * Signal Studio through WordPress, including the host that actually renders each player.
 * The media provider is stubbed so CI never needs YouTube playback or a provider account.
 */
const { test, expect } = require('@playwright/test');
const login = require('./login');
const { execFileSync } = require('node:child_process');
const { createHash } = require('node:crypto');
const { existsSync, readFileSync, writeFileSync } = require('node:fs');
const { resolve } = require('node:path');

const source = 'https://raw.githubusercontent.com/ateeducacion/elpx-test-corpus/63578decd28e2dac6c231321f4cd5fbb53884125/corpus/valid/preview-isolation.elpx';
const digest = 'e43d1ae95d66b293f644d8e347b0355686e1a8c1f067e348fac5f28b75dc3233';
const fixture = resolve(__dirname, '../fixtures/preview-isolation.elpx');
const youtube = /^https:\/\/(?:[a-z0-9-]+\.)?youtube(?:-nocookie)?\.com\//i;
let studio;

function wp(...args) {
	return execFileSync('npx', ['wp-env', 'run', 'tests-cli', '--env-cwd=wp-content/plugins/exelearning', 'wp', ...args], { encoding: 'utf8' });
}

test.beforeAll(async () => {
	test.setTimeout(90000);
	// A checkout of the same corpus file also works offline.
	const cached = existsSync(fixture);
	const bytes = cached ? readFileSync(fixture) : Buffer.from(await (await fetch(source)).arrayBuffer());
	expect(createHash('sha256').update(bytes).digest('hex')).toBe(digest);
	if (!cached) writeFileSync(fixture, bytes);

	wp('theme', 'activate', 'twentytwentyone');
	const output = wp('eval-file', 'tests/e2e/seed-signal-studio.php');
	studio = JSON.parse(output.match(/EXE_SIGNAL:(.+)/)[1]);
});

test.afterAll(() => {
	if (studio) {
		wp('post', 'delete', ...Object.values(studio.pages).map(String), String(studio.id), '--force');
	}
});

async function checkPackage(frame) {
	await expect(frame.locator('#text-status')).toHaveText('Text script active');
	await expect(frame.locator('#theme-status')).toHaveText('Theme script active');
	await expect(frame.locator('.studio h2')).toHaveCSS('color', 'rgb(187, 247, 119)');
	expect(await frame.locator('html').evaluate(() => window.origin)).toBe('null');
}

for (const surface of ['shortcode', 'block', 'viewer']) {
	test('isolates Signal Studio and plays in place in the ' + surface, async ({ page }) => {
		let requested = false;
		await page.route(youtube, route => {
			requested = true;
			return route.fulfill({ contentType: 'text/html', body: 'Test provider' });
		});
		const url = surface === 'viewer' ? '/wp-json/exelearning/v1/viewer/' + studio.hash : '/?page_id=' + studio.pages[surface];
		await page.goto(url);
		const iframe = page.locator('[data-exe-player] > iframe').first();
		const sandbox = await iframe.getAttribute('sandbox');
		expect(sandbox).toContain('allow-scripts');
		expect(sandbox).not.toMatch(/allow-same-origin|allow-popups|allow-top-navigation/);
		// A game inside the package can go fullscreen from its opaque document.
		expect(await iframe.getAttribute('allow')).toBe('fullscreen *');
		const doc = iframe.contentFrame();
		await checkPackage(doc);
		expect(await iframe.evaluate(el => el.contentDocument)).toBeNull();
		expect(await page.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--preview-accent'))).toBe('');
		await expect(doc.locator('video').first()).toHaveAttribute('src', /clip\.mp4/);
		await doc.locator('#siteNav a').last().click();
		const slot = doc.locator('[data-exe-embed-facade]').first();
		const play = slot.locator('button').first();
		await expect(play).toBeVisible();
		expect(requested).toBe(false);
		await play.click();
		const player = page.locator('.exe-media-inline');
		await expect(player.locator('iframe')).toHaveAttribute('src', /^https:\/\/www\.youtube-nocookie\.com\/embed\/aqz-KE-bpKQ/);
		if (surface !== 'viewer') {
			await page.locator('.exelearning-fullscreen-btn').first().click();
			await expect.poll(() => player.evaluate(el => document.fullscreenElement?.contains(el))).toBe(true);
			await expect.poll(() => iframe.evaluate(el => Math.abs(el.clientHeight - innerHeight))).toBeLessThan(3);
		}
		for (const position of ['center', 'start']) {
			await slot.evaluate((el, block) => el.scrollIntoView({ block, behavior: 'instant' }), position);
			await expect.poll(async () => {
				const a = await slot.boundingBox();
				const b = await player.locator('iframe').boundingBox();
				return a && b && Object.keys(a).every(k => Math.abs(a[k] - b[k]) < 2);
			}).toBe(true);
		}
		if (surface !== 'viewer') await page.evaluate(() => document.exitFullscreen());
		await slot.evaluate(el => el.scrollIntoView({block: 'center', behavior: 'instant'}));
		// Exercise the real provider event bridge. Only an unavailable video gets the fallback links.
		const provider = player.locator('iframe').contentFrame().locator('body');
		await expect(provider).toHaveText('Test provider');
		const report = (event, info) => provider.evaluate((_, data) => {
			parent.postMessage(JSON.stringify(data.message), data.origin);
		}, { message: { event, info }, origin: new URL(page.url()).origin });
		const bar = player.locator('.exe-media-panel__bar');
		await expect(bar).toHaveCount(0);
		await report('onError', 150);
		await expect(bar.locator('a')).toHaveAttribute('href', 'https://www.youtube.com/watch?v=aqz-KE-bpKQ');
		await report('onStateChange', 1);
		await expect(bar).toHaveCount(0);
		await player.locator('.exe-media-panel').press('Escape');
		await expect(player).toHaveCount(0);
		await expect(play).toBeEnabled();
	});
}

test('the block editor hosts playback inside its own canvas', async ({ page }) => {
	await login(page);
	await page.route(youtube, route => route.fulfill({ contentType: 'text/html', body: 'Test provider' }));
	await page.goto('/wp-admin/post.php?post=' + studio.pages.block + '&action=edit');
	await page.waitForFunction(() => window.wp?.data?.select('core/block-editor')?.getBlocks()?.length);
	await page.evaluate(() => {
		wp.data.dispatch('core/preferences').set('core/edit-post', 'welcomeGuide', false);
		const block = wp.data.select('core/block-editor').getBlocks().find(b => b.name === 'exelearning/elp-upload');
		wp.data.dispatch('core/block-editor').selectBlock(block.clientId);
	});
	const canvas = page.locator('iframe[name="editor-canvas"]');
	const editor = await canvas.count() ? canvas.contentFrame() : page;
	const doc = editor.frameLocator('.exelearning-block-preview iframe');
	await checkPackage(doc);
	await doc.locator('#siteNav a').last().click();
	const play = doc.locator('[data-exe-embed-facade] button').first();
	// The editor canvas and package scroll independently when the block is below the fold.
	await play.scrollIntoViewIfNeeded();
	await expect(play).toBeInViewport();
	await play.click();
	const player = editor.locator('.exe-media-inline iframe');
	await expect(player).toHaveAttribute('src', /youtube-nocookie\.com\/embed\/aqz-KE-bpKQ/);
	await expect(player.contentFrame().locator('body')).toHaveText('Test provider');
});

test('the Media Library opens an independent viewer tab', async ({ page }) => {
	await login(page);
	await page.goto('/wp-admin/post.php?post=' + studio.id + '&action=edit');
	await checkPackage(page.frameLocator('[data-exe-player] > iframe'));
	// WordPress normally refreshes the REST nonce on authenticated requests.
	// The package response must strip credentials even for a signed-in teacher.
	const nonce = await page.evaluate(() => window.exelearningEditorVars.nonce);
	const doc = await page.request.get('/wp-json/exelearning/v1/content/' + studio.hash + '/index.html', {
		headers: { 'X-WP-Nonce': nonce },
	});
	expect(doc.status()).toBe(200);
	expect(doc.headers()['x-wp-nonce']).toBeUndefined();
	expect(doc.headers()['access-control-allow-credentials']).toBeUndefined();
	const link = page.locator('a[href*="exelearning/v1/viewer/"]').first();
	await expect(link).toHaveAttribute('rel', 'noopener noreferrer');
	const [tab] = await Promise.all([page.waitForEvent('popup'), link.click()]);
	await page.close();
	await checkPackage(tab.frameLocator('body[data-exe-player] > iframe[sandbox]'));
	expect(await tab.evaluate(() => [window.opener === null, document.referrer])).toEqual([true, '']);
	await tab.close();
});

test('direct package pages keep the sandbox and the media proxy supports seeking', async ({ page, request }) => {
	const raw = await request.get('/wp-content/uploads/exelearning/' + studio.hash + '/index.html');
	expect([403, 404]).toContain(raw.status());
	const response = await page.goto(studio.preview);
	expect(response.headers()['content-security-policy']).toMatch(/^sandbox allow-scripts/);
	expect(response.headers()['content-security-policy']).not.toContain('allow-same-origin');
	const packageRoot = new URL('./', studio.preview);
	expect(response.headers()['content-security-policy'].split('; ')).toContain("connect-src 'self' " + packageRoot.href);
	expect(response.headers()['referrer-policy']).toBe('no-referrer');
	expect(response.headers()['content-security-policy']).toContain("frame-src 'self';");
	await checkPackage(page);
	const url = new URL('content/resources/clip.mp4', studio.preview).href;
	// PHP output compression must leave the original bytes and range boundaries intact.
	const full = await request.get(url, {headers: {'Accept-Encoding': 'gzip'}});
	expect(full.status()).toBe(200);
	const bytes = await full.body();
	expect(createHash('sha256').update(bytes).digest('hex')).toBe('a5dc55e665147ddc768ce7dd7dcac4823cdb1732f1d14ef62e0f8408d253a9c9');
	const part = await request.get(url, {headers: {Range: 'bytes=125000-125127', 'If-Range': full.headers().etag}});
	expect(part.status()).toBe(206);
	expect(await part.body()).toEqual(bytes.subarray(125000, 125128));
	expect(part.headers()['content-range']).toMatch(/^bytes 125000-125127\//);
	expect(part.headers()['access-control-allow-origin']).toBe('*');
	expect(part.headers()['access-control-allow-credentials']).toBeUndefined();

	const suffix = await request.get(url, {headers: {Range: 'bytes=-512'}});
	expect(suffix.status()).toBe(206);
	expect(await suffix.body()).toEqual(bytes.subarray(-512));
	const outside = await request.get(url, {headers: {Range: 'bytes=' + bytes.length + '-'}});
	expect(outside.status()).toBe(416);
	expect(outside.headers()['content-range']).toBe('bytes */' + bytes.length);
	const head = await request.head(url, {headers: {Range: 'bytes=0-9'}});
	expect(head.status()).toBe(200);
	expect(head.headers()['content-length']).toBe(String(bytes.length));
	expect(await head.body()).toHaveLength(0);

	const etag = full.headers().etag;
	expect(etag).toMatch(/^"[^"]+"$/);
	for (const tag of [etag, 'W/' + etag, '"old", ' + etag, '*']) {
		const cached = await request.get(url, {headers: {'If-None-Match': tag}});
		expect(cached.status()).toBe(304);
		expect(await cached.body()).toHaveLength(0);
	}
	const stale = await request.get(url, {headers: {Range: 'bytes=0-9', 'If-Range': '"old"'}});
	expect(stale.status()).toBe(200);
	expect(await stale.body()).toEqual(bytes);
});

// A source checkout has no editor. The paired build test requires "make check-editor-viewer".
const paired = existsSync(resolve(__dirname, '../../dist/static/app/preview.html'));
if (paired) {
	test('blocks saving when the editor cannot import an existing attachment', async ({ page }) => {
		test.setTimeout(60000);
		await login(page);
		await page.goto('/wp-admin/post.php?post=' + studio.id + '&action=edit');
		let imports = 0;
		await page.route(/\/uploads\/.*\.elpx(?:\?|$)/, route => {
			imports++;
			return route.fulfill({ status: 404, body: '' });
		});
		await page.locator('.exelearning-edit-page-button[data-attachment-id]').first().click();
		await expect(page.locator('.exelearning-loading-modal__error-text')).toHaveText(
			await page.evaluate(() => window.exelearningEditorVars.i18n.loadFailed), { timeout: 30000 }
		);
		expect(imports).toBeGreaterThan(0);
		await expect(page.locator('#exelearning-editor-save')).toBeDisabled();
	});

	test('keeps the packaged theme in a background HTML export', async ({ page }) => {
		test.setTimeout(90000);
		await login(page);
		await page.goto('/wp-admin/post.php?post=' + studio.pages.block + '&action=edit');
		await page.waitForFunction(() => window.wpExeDownload);
		const [download] = await Promise.all([
			page.waitForEvent('download', { timeout: 60000 }),
			page.evaluate(attachmentId => window.wpExeDownload.downloadFormat({
				attachmentId, format: 'html5', slug: 'signal', suffix: '.zip',
			}), studio.id),
		]);
		const file = await download.path();
		expect(execFileSync('unzip', ['-p', file, 'index.html'], { encoding: 'utf8' })).toContain('Signal Studio');
		expect(execFileSync('unzip', ['-p', file, 'theme/style.js'], { encoding: 'utf8' })).toContain('Theme script active');
	});
}

test(paired ? 'previews unsaved edits locally' : 'refuses a missing or legacy editor', async ({ page, context }) => {
	test.setTimeout(90000);
	await login(page);
	await page.goto('/wp-admin/post.php?post=' + studio.id + '&action=edit');
	const edit = page.locator('.exelearning-edit-page-button[data-attachment-id]').first();
	if (!paired) {
		const result = await page.request.get(await edit.getAttribute('href'), { maxRedirects: 0 });
		expect(result.status()).toBe(302);
		expect(result.headers().location).toContain('editor-missing=1');
		return;
	}

	const origin = new URL(page.url()).origin;
	const unexpected = [];
	context.on('request', request => {
		const url = new URL(request.url());
		if (url.origin !== origin) return;
		const path = url.searchParams.get('rest_route') || url.pathname;
		if (path.endsWith('/admin-ajax.php') && new URLSearchParams(request.postData()).get('action') === 'heartbeat') return;
		if (!['GET', 'HEAD', 'OPTIONS'].includes(request.method()) || /\/exelearning\/v1\/preview/.test(path)) {
			unexpected.push(request.method() + ' ' + path);
		}
	});

	await edit.click();
	const editor = page.frameLocator('#exelearning-editor-iframe');
	await expect(editor.locator('body')).toContainText('Signal Studio', { timeout: 30000 });
	// The interactive editor asks before installing Signal Studio's packaged theme.
	const prompt = editor.locator('#modalConfirm');
	const title = await editor.locator('html').evaluate(() => window._('Import style'));
	await expect(prompt.locator('.modal-title')).toHaveText(title, { timeout: 15000 });
	await prompt.locator('.confirm').click();
	await expect(page.locator('#exelearning-editor-save')).toBeEnabled({ timeout: 15000 });
	expect(await editor.locator('html').evaluate(() => window.eXeLearning.app.project.embeddedProjectLoaded)).toBe(true);
	const addText = text => editor.locator('html').evaluate(async (_, text) => {
		await window.eXeLearning.documentReady;
		const bridge = window.eXeLearning.app.project._yjsBridge;
		const id = bridge.documentManager.getNavigation().get(0).get('id');
		const block = bridge.structureBinding.createBlock(id, 'Draft');
		bridge.structureBinding.createComponent(id, block, 'text', { htmlContent: '<p>' + text + '</p>' });
	}, text);

	await addText('Unsaved first edit');
	await editor.locator('#head-bottom-preview').click();
	const preview = editor.frameLocator('#preview-iframe');
	await expect(preview.locator('body')).toContainText('Unsaved first edit', { timeout: 15000 });
	expect(await preview.locator('html').evaluate(() => window.origin)).toBe('null');
	await expect(preview.locator('#text-status')).toHaveText('Text script active');

	await addText('Unsaved second edit');
	await editor.locator('#preview-refresh-button').click();
	await expect(preview.locator('body')).toContainText('Unsaved second edit', { timeout: 15000 });
	const [tab] = await Promise.all([context.waitForEvent('page'), editor.locator('#preview-extract-button').click()]);
	const detached = tab.frameLocator('body > iframe[sandbox]');
	await expect(detached.locator('body')).toContainText('Unsaved second edit', { timeout: 15000 });
	expect(await detached.locator('html').evaluate(() => window.origin)).toBe('null');
	expect(await tab.evaluate(() => window.opener === null)).toBe(true);
	await tab.close();
	await editor.locator('#previewsidenavclose').click();
	expect(unexpected).toEqual([]);

	// A save shortcut can leave the caret behind an overlay that closes on success.
	const save = page.locator('#exelearning-editor-save');
	const overlay = page.locator('#exelearning-loading-modal');
	const downloads = [];
	page.on('download', file => downloads.push(file.suggestedFilename()));
	const pending = page.waitForRequest(request => request.url().includes('/save/' + studio.id));
	let release;
	const held = new Promise(resolve => { release = resolve; });
	await page.route('**/save/' + studio.id + '*', async route => {
		await held;
		await route.fulfill({ status: 503, json: { message: 'Storage unavailable' } });
	}, { times: 1 });
	try {
		await editor.locator('#head-bottom-preview').press('ControlOrMeta+s');
		await pending;
		await expect(overlay).toBeFocused();
		await expect(page.locator('#exelearning-editor-iframe')).toHaveJSProperty('inert', true);
	} finally {
		release();
	}
	await expect(overlay).toContainText('Storage unavailable');
	expect(downloads).toEqual([]);
	await expect(overlay.locator('button')).toBeFocused();
	await overlay.locator('button').click();
	await expect(save).toBeEnabled();

	const [saved] = await Promise.all([
		page.waitForResponse(r => r.request().method() === 'POST' && r.url().includes('/save/' + studio.id)),
		save.click(),
	]);
	expect(saved.ok()).toBe(true);
	await expect(page.locator('#exelearning-editor-modal')).toBeHidden();
});
