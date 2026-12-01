const { test, expect } = require('@playwright/test');
const { seedFixtures, loginAsAdmin, getRestNonce } = require('./helpers');

let fixtures;

// Core matches REST routes case-insensitively, so every casing reaches the taken controller.
const restUrls = (id) => [
	'/?rest_route=/wp/v2/taken',
	'/?rest_route=/wp/v2/Taken',
	'/?rest_route=/wp/v2/TAKEN',
	`/?rest_route=/wp/v2/taken/${id}`,
	`/?rest_route=/wp/v2/Taken/${id}`,
	`/?rest_route=/wp/v2/TaKeN/${id}`,
	'/wp-json/wp/v2/Taken',
	`/wp-json/wp/v2/taken/${id}`,
	`/wp-json/wp/v2/Taken/${id}`,
	`/wp-json/wp/v2/TAKEN/${id}`,
];

const oembedUrl = (target) =>
	`/?rest_route=/oembed/1.0/embed&url=${encodeURIComponent(target)}`;

test.beforeAll(() => {
	fixtures = seedFixtures();
});

test.describe('logged-out visitors', () => {
	test('get a 403 on the single taak page', async ({ page }) => {
		const response = await page.goto(fixtures.taakUrl);
		expect(response.status()).toBe(403);
		await expect(page.locator('body')).toContainText('only visible to members');
	});

	test('get a 403 on the taken archive', async ({ page }) => {
		const response = await page.goto('/?post_type=soli_taak');
		expect(response.status()).toBe(403);
	});

	test('see no taken in a query loop', async ({ page }) => {
		await page.goto(fixtures.pageUrl);
		await expect(page.locator('body')).toContainText('Taken overzicht');
		await expect(page.locator('body')).not.toContainText('Geheime taak voor leden');
	});

	test('get a 403 from the REST collection and single endpoints', async ({ page }) => {
		const collection = await page.request.get('/?rest_route=/wp/v2/taken');
		expect(collection.status()).toBe(403);

		const single = await page.request.get(
			`/?rest_route=/wp/v2/taken/${fixtures.taakId}`
		);
		expect(single.status()).toBe(403);
	});

	test('get a 403 from the REST endpoints in any casing', async ({ page }) => {
		for (const url of restUrls(fixtures.taakId)) {
			const response = await page.request.get(url);
			const body = await response.text();
			expect(response.status(), url).toBe(403);
			// The JSON error proves WordPress answered, not an Apache 404.
			expect(JSON.parse(body).code, url).toBe('rest_forbidden');
			expect(body, url).not.toContain('Geheime taak');
		}
	});

	test('get no oEmbed data for a taak', async ({ page, baseURL }) => {
		for (const target of [`${baseURL}/?p=${fixtures.taakId}`, fixtures.taakUrl]) {
			const response = await page.request.get(oembedUrl(target));
			expect(response.status(), target).toBe(404);
			expect(await response.text(), target).not.toContain('Geheime taak');
		}
	});

	test('get a 403 on the embed page', async ({ page }) => {
		const response = await page.request.get(`/?p=${fixtures.taakId}&embed=true`, {
			maxRedirects: 0,
		});
		expect(response.status()).toBe(403);
	});

	test('are not redirected from ?p=<id> to the taak slug', async ({ page }) => {
		const response = await page.request.get(`/?p=${fixtures.taakId}`, { maxRedirects: 0 });
		expect(response.status()).toBe(403);
		expect(response.headers().location).toBeUndefined();
		expect(await response.text()).not.toContain('geheime-taak');
	});

	test('do not find taken through site search', async ({ page }) => {
		await page.goto('/?s=Geheime+taak');
		await expect(page.locator('body')).not.toContainText('Geheime taak voor leden');
	});
});

test.describe('logged-in members', () => {
	test.beforeEach(async ({ page }) => {
		await loginAsAdmin(page);
	});

	test('can read the single taak page', async ({ page }) => {
		const response = await page.goto(fixtures.taakUrl);
		expect(response.status()).toBe(200);
		await expect(page.locator('body')).toContainText('Geheime taak voor leden');
		await expect(page.locator('body')).toContainText('Alleen voor ingelogde leden bedoeld.');
	});

	test('see taken in a query loop', async ({ page }) => {
		await page.goto(fixtures.pageUrl);
		await expect(
			page.getByRole('link', { name: 'Geheime taak voor leden' }).first()
		).toBeVisible();
	});

	test('can read the REST collection with a nonce, like the editor does', async ({ page }) => {
		const nonce = await getRestNonce(page);
		const collection = await page.request.get('/?rest_route=/wp/v2/taken', {
			headers: { 'X-WP-Nonce': nonce },
		});
		expect(collection.status()).toBe(200);
		const posts = await collection.json();
		expect(posts.some((p) => String(p.id) === String(fixtures.taakId))).toBe(true);
	});

	test('can read the REST endpoints in any casing', async ({ page }) => {
		const nonce = await getRestNonce(page);
		for (const url of restUrls(fixtures.taakId)) {
			const response = await page.request.get(url, { headers: { 'X-WP-Nonce': nonce } });
			expect(response.status(), url).toBe(200);
			expect(await response.text(), url).toContain('Geheime taak voor leden');
		}
	});

	test('get no oEmbed data either, because taken are not embeddable', async ({ page, baseURL }) => {
		const nonce = await getRestNonce(page);
		const response = await page.request.get(oembedUrl(`${baseURL}/?p=${fixtures.taakId}`), {
			headers: { 'X-WP-Nonce': nonce },
		});
		expect(response.status()).toBe(404);
	});

	test('are redirected from ?p=<id> to the taak', async ({ page }) => {
		const response = await page.request.get(`/?p=${fixtures.taakId}`, { maxRedirects: 0 });
		expect(response.status()).toBe(301);
		expect(response.headers().location).toBe(fixtures.taakUrl);
	});
});
