/**
 * E2E tests for strengths left as notes on their blocks.
 *
 * Runs on the server with the mock AI provider from
 * tests/mu-plugins/ai-feedback-e2e.php, which leaves a note on each of the
 * first three blocks and, for a post opening with "Strength notes fixture",
 * says what works in the first and fourth.
 */
const { test, expect } = require('../fixtures');

const CONTENT = [
	'<!-- wp:paragraph --><p>Strength notes fixture: the opening states the problem.</p><!-- /wp:paragraph -->',
	'<!-- wp:paragraph --><p>Getting started takes three clear steps.</p><!-- /wp:paragraph -->',
	'<!-- wp:paragraph --><p>A middle paragraph with more detail.</p><!-- /wp:paragraph -->',
	'<!-- wp:paragraph --><p>The closing ties every step back to the goal.</p><!-- /wp:paragraph -->',
].join('');

/**
 * Turn strength notes on or off for the test user.
 *
 * @param {Object}  requestUtils Request utilities.
 * @param {boolean} enabled      Whether to leave strength notes.
 */
async function setStrengthNotes(requestUtils, enabled) {
	await requestUtils.rest({
		path: '/ai-feedback/v1/settings',
		method: 'POST',
		data: { strength_notes: enabled },
	});
}

/**
 * The post's notes, from the core REST API.
 *
 * @param {Object} requestUtils Request utilities.
 * @param {number} postId       Post ID.
 * @return {Promise<Array>} Notes.
 */
function getNotes(requestUtils, postId) {
	return requestUtils.rest({
		path: '/wp/v2/comments',
		params: { post: postId, type: 'note', status: 'all', per_page: 100 },
	});
}

/**
 * The note ID a block links, by block index.
 *
 * @param {import('@playwright/test').Page} page  Page.
 * @param {number}                          index Block index.
 * @return {Promise<number|null>} Note ID.
 */
function getLinkedNote(page, index) {
	return page.evaluate(
		(i) =>
			window.wp.data.select('core/block-editor').getBlocks()[i]
				?.attributes?.metadata?.noteId ?? null,
		index
	);
}

test.describe('Strength notes', () => {
	test.afterEach(async ({ requestUtils }) => {
		await setStrengthNotes(requestUtils, false);
	});

	test('leaves no strength notes unless turned on', async ({
		editor,
		admin,
		requestUtils,
		aiFeedback,
	}) => {
		const post = await requestUtils.createPost({
			title: 'Strength notes off',
			content: CONTENT,
			status: 'draft',
		});
		await admin.editPost(post.id);
		await expect
			.poll(() => editor.getBlocks().then((blocks) => blocks.length))
			.toBe(4);
		await aiFeedback.openSidebar();

		const review = await (await aiFeedback.runReview()).json();

		expect(review.strengths).toHaveLength(2);
		expect(review.strength_notes).toEqual([]);
		expect(await getNotes(requestUtils, post.id)).toHaveLength(3);
	});

	test('praises a block without feedback, outside every count, and the next review replaces it', async ({
		page,
		editor,
		admin,
		requestUtils,
		aiFeedback,
	}) => {
		await setStrengthNotes(requestUtils, true);
		const post = await requestUtils.createPost({
			title: 'Strength notes on',
			content: CONTENT,
			status: 'draft',
		});
		await admin.editPost(post.id);
		await expect
			.poll(() => editor.getBlocks().then((blocks) => blocks.length))
			.toBe(4);
		await aiFeedback.openSidebar();

		const review = await (await aiFeedback.runReview()).json();

		// Only the fourth block, which has no feedback, gets a strength note.
		expect(review.note_count).toBe(3);
		expect(review.note_ids).toHaveLength(3);
		const strengthIds = Object.values(review.strength_notes);
		expect(strengthIds).toHaveLength(1);
		const strengthId = strengthIds[0];
		expect(review.note_ids).not.toContain(strengthId);
		await expect.poll(() => getLinkedNote(page, 3)).toBe(strengthId);

		// It is a note of its own, labeled as a strength in the Notes panel.
		const notes = await getNotes(requestUtils, post.id);
		expect(notes).toHaveLength(4);
		const strengthNote = notes.find((note) => note.id === strengthId);
		expect(strengthNote.parent).toBe(0);
		expect(strengthNote.content.rendered).toContain(
			'The closing ties every step back to the goal.'
		);
		expect(strengthNote.content.rendered).toContain(
			'ai-feedback-category-strength'
		);

		// Progress and the done state ignore it.
		const progress = page.locator('.ai-feedback-progress-text');
		await expect(progress).toHaveText('0 of 3 notes addressed');
		await expect(page.locator('.summary-headline')).toHaveText(
			'3 feedback items'
		);
		// One at a time, as each dismissal moves the list.
		for (let addressed = 1; addressed <= 3; addressed++) {
			await page
				.locator('.ai-feedback-list')
				.getByRole('button', { name: /^Dismiss feedback/ })
				.first()
				.click();
			if (addressed < 3) {
				await expect(progress).toHaveText(
					`${addressed} of 3 notes addressed`
				);
			}
		}
		await expect(page.locator('.ai-feedback-done')).toContainText(
			'All 3 notes from this review are addressed.'
		);

		// The next review removes it and leaves a new one in its place.
		const second = await (await aiFeedback.runReview()).json();
		expect(second.removed_strength_notes).toEqual([strengthId]);
		const newIds = Object.values(second.strength_notes);
		expect(newIds).toHaveLength(1);
		expect(newIds[0]).not.toBe(strengthId);
		expect(second.progress).toEqual({ addressed: 3, still_open: 0 });
		await expect.poll(() => getLinkedNote(page, 3)).toBe(newIds[0]);
		const after = await getNotes(requestUtils, post.id);
		expect(after.map((note) => note.id)).not.toContain(strengthId);
	});
});
