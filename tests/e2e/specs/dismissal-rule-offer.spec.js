/**
 * E2E tests for the offer to stop flagging a kind of note after repeated
 * dismissals.
 *
 * Runs with the mock AI provider from tests/mu-plugins/ai-feedback-e2e.php:
 * a review of a post opening with "Dismissal fixture" flags its first three
 * blocks, each a note of the kind "passive voice".
 */
const { test, expect } = require('../fixtures');

const HOUSE_STYLE = '/ai-feedback/v1/house-style';
const KIND = 'passive voice';
const RULE = "Don't flag passive voice.";

/**
 * Remove every personal house style rule and start the kind's count again.
 *
 * @param {Object} requestUtils Request utils fixture.
 */
async function reset(requestUtils) {
	const rules = await requestUtils.rest({ path: HOUSE_STYLE });
	for (const rule of rules.user) {
		await requestUtils.rest({
			method: 'DELETE',
			path: `${HOUSE_STYLE}/${rule.id}`,
			params: { scope: 'user' },
		});
	}
	await requestUtils.rest({
		method: 'POST',
		path: `${HOUSE_STYLE}/dismissal-offers/dismiss`,
		data: { kind: KIND },
	});
}

/**
 * Open a post with three paragraphs and review it.
 *
 * @param {Object} fixtures              Playwright fixtures.
 * @param {Object} fixtures.editor       Editor fixture.
 * @param {Object} fixtures.admin        Admin fixture.
 * @param {Object} fixtures.requestUtils Request utils fixture.
 * @param {Object} fixtures.aiFeedback   AI Feedback fixture.
 */
async function reviewPost({ editor, admin, requestUtils, aiFeedback }) {
	const post = await requestUtils.createPost({
		title: 'Dismissals',
		content: [
			'Dismissal fixture: the release was shipped.',
			'The bug was fixed.',
			'The docs were written.',
		]
			.map(
				(text) =>
					`<!-- wp:paragraph --><p>${text}</p><!-- /wp:paragraph -->`
			)
			.join(''),
		status: 'draft',
	});
	await admin.editPost(post.id);
	await expect
		.poll(() => editor.getBlocks().then((blocks) => blocks.length))
		.toBe(3);
	await aiFeedback.openSidebar();
	await aiFeedback.runReview();
}

/**
 * Dismiss the first note still showing in the sidebar.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function dismissNext(page) {
	const saved = page.waitForResponse(
		(response) =>
			response.url().includes('/resolve') &&
			response.request().method() === 'POST'
	);
	await page
		.locator('.ai-feedback-list')
		.getByRole('button', { name: /^Dismiss feedback/ })
		.first()
		.click();
	await saved;
}

test.describe('Offer after repeated dismissals', () => {
	test.beforeEach(async ({ requestUtils }) => {
		await reset(requestUtils);
	});

	test.afterEach(async ({ requestUtils }) => {
		await reset(requestUtils);
	});

	test('the third dismissal of a kind offers a rule, saved only on click', async ({
		page,
		editor,
		admin,
		requestUtils,
		aiFeedback,
	}) => {
		await reviewPost({ editor, admin, requestUtils, aiFeedback });

		const offer = page.locator('.ai-feedback-dismissal-offer');
		await dismissNext(page);
		await dismissNext(page);
		await expect(offer).toHaveCount(0);

		await dismissNext(page);
		await expect(offer.getByText('Stop flagging this?')).toBeVisible();
		await expect(offer).toContainText(
			'You dismissed 3 notes about “passive voice”.'
		);
		await expect(offer.getByLabel('Rule for future reviews')).toHaveValue(
			RULE
		);

		// Nothing is saved until the author confirms.
		expect(
			(await requestUtils.rest({ path: HOUSE_STYLE })).user
		).toHaveLength(0);

		const saved = page.waitForResponse(
			(response) =>
				response.url().includes('house-style') &&
				response.request().method() === 'POST'
		);
		await offer.getByRole('button', { name: 'Remember' }).click();
		expect((await saved).status()).toBe(201);
		await expect(
			offer.getByText(`Saved to house style: “${RULE}”`)
		).toBeVisible();
		expect(
			(await requestUtils.rest({ path: HOUSE_STYLE })).user.map(
				(rule) => rule.text
			)
		).toEqual([RULE]);
	});

	test('Not now saves nothing and closes the offer', async ({
		page,
		editor,
		admin,
		requestUtils,
		aiFeedback,
	}) => {
		await reviewPost({ editor, admin, requestUtils, aiFeedback });

		const offer = page.locator('.ai-feedback-dismissal-offer');
		await dismissNext(page);
		await dismissNext(page);
		await dismissNext(page);
		await expect(offer.getByText('Stop flagging this?')).toBeVisible();

		await offer.getByRole('button', { name: 'Not now' }).click();
		await expect(offer).toHaveCount(0);
		expect(
			(await requestUtils.rest({ path: HOUSE_STYLE })).user
		).toHaveLength(0);
	});
});
