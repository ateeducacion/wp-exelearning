/**
 * Signal Studio through WordPress, including the host that actually renders each player.
 * The media provider is stubbed so CI never needs YouTube playback or a provider account.
 */
const { test, expect } = require('@playwright/test');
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

async function login(page) {
	await page.goto('/wp-login.php');
	// WordPress moves focus to the login field after the page loads.
	await expect(page.locator('#user_login')).toBeFocused();
	await page.fill('#user_login', 'admin');
	await page.fill('#user_pass', 'password');
	await page.press('#user_pass', 'Enter');
	await page.waitForURL('**/wp-admin/**');
}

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
});

test('only an authorized editor can create and revoke a preview', async ({ page, request }) => {
	const endpoint = '/wp-json/exelearning/v1/preview-session/' + studio.id;
	expect((await request.post(endpoint)).status()).toBe(401);
	await login(page);
	await page.goto('/wp-admin/post.php?post=' + studio.id + '&action=edit');
	const headers = { 'X-WP-Nonce': await page.evaluate(() => window.exelearningEditorVars.nonce) };
	expect((await page.request.post(endpoint)).status()).toBe(401);
	expect((await page.request.post(endpoint, {headers: {'X-WP-Nonce': 'invalid'}})).status()).toBe(403);
	const snapshot = { name: 'snapshot.zip', mimeType: 'application/zip', buffer: readFileSync(fixture) };
	const upload = await page.request.post(endpoint, {headers, multipart: {snapshot}});
	expect(upload.status()).toBe(200);
	const {previewId, previewUrl} = await upload.json();
	const management = endpoint + '/' + previewId;
	try {
		const doc = await request.get(previewUrl);
		expect(doc.status()).toBe(200);
		expect(doc.headers()['content-security-policy']).toMatch(/^sandbox allow-scripts/);
		expect(doc.headers()['content-security-policy']).not.toContain('allow-same-origin');
		expect(doc.headers()['content-security-policy']).toContain("frame-src 'self';");
		expect(doc.headers()['cache-control']).toContain('no-store');
		expect(doc.headers()['x-wp-nonce']).toBeUndefined();
		const asset = new URL('content/resources/clip.mp4', previewUrl).href;
		const part = await request.get(asset, {headers: {Range: 'bytes=-512'}});
		expect(part.status()).toBe(206);
		expect((await part.body()).length).toBe(512);
		expect((await request.delete(management)).status()).toBe(401);
		const refresh = await page.request.post(endpoint, {headers, multipart: {previewId, snapshot}});
		expect(refresh.status()).toBe(200);
		expect((await refresh.json()).previewUrl).toBe(previewUrl);
	} finally {
		expect((await page.request.delete(management, {headers})).status()).toBe(204);
	}
	expect((await request.get(previewUrl)).status()).toBe(404);
	const expired = await page.request.post(endpoint, {headers, multipart: {previewId, snapshot}});
	expect(expired.status()).toBe(404);
});
