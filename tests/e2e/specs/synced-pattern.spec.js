/**
 * E2E tests for reviewing a synced pattern's text.
 *
 * The plugin's mock AI response adds a quick fix to any block whose text
 * holds "in order to", so a pattern's feedback can be checked for one.
 */
const { test, expect } = require('../fixtures');

const PATTERN =
	'<!-- wp:paragraph {"metadata":{"name":"Intro","bindings":{"__default":{"source":"core/pattern-overrides"}}}} --><p>Pattern intro.</p><!-- /wp:paragraph -->' +
	'<!-- wp:paragraph --><p>Join the list in order to hear first.</p><!-- /wp:paragraph -->';

test.describe('Synced patterns', () => {
	let patternId;

	test.beforeAll(async ({ requestUtils }) => {
		const pattern = await requestUtils.rest({
			method: 'POST',
			path: '/wp/v2/blocks',
			data: {
				title: 'Newsletter sign-up',
				content: PATTERN,
				status: 'publish',
			},
		});
		patternId = pattern.id;
	});

	test.afterAll(async ({ requestUtils }) => {
		await requestUtils.rest({
			method: 'DELETE',
			path: `/wp/v2/blocks/${patternId}`,
			params: { force: true },
		});
	});

	/**
	 * Open a post holding a paragraph and the synced pattern, once the
	 * pattern's blocks have loaded.
	 *
	 * @param {Object} fixtures              Test fixtures.
	 * @param {Object} fixtures.page         Page.
	 * @param {Object} fixtures.admin        Admin utils.
	 * @param {Object} fixtures.requestUtils Request utils.
	 * @param {Object} [overrides]           The pattern block's overrides.
	 */
	async function openPost({ page, admin, requestUtils }, overrides) {
		const attributes = {
			ref: patternId,
			...(overrides ? { content: overrides } : {}),
		};
		const post = await requestUtils.createPost({
			title: 'Synced pattern',
			content: `<!-- wp:paragraph --><p>Post text, written in order to test.</p><!-- /wp:paragraph --><!-- wp:block ${JSON.stringify(
				attributes
			)} /-->`,
			status: 'draft',
		});
		await admin.editPost(post.id);
		await expect
			.poll(() =>
				page.evaluate(() => {
					const { getBlocks } =
						window.wp.data.select('core/block-editor');
					const pattern = getBlocks()[1];
					return pattern ? getBlocks(pattern.clientId).length : 0;
				})
			)
			.toBe(2);
	}

	test('reviews a synced pattern’s text without offering an edit', async ({
		page,
		admin,
		requestUtils,
		aiFeedback,
	}) => {
		await openPost({ page, admin, requestUtils });
		await aiFeedback.openSidebar();

		const response = await aiFeedback.runReview();
		const { blocks } = response.request().postDataJSON();
		expect(blocks).toEqual([
			expect.objectContaining({ name: 'core/paragraph' }),
			expect.objectContaining({
				name: 'core/block',
				content:
					'Pattern intro.\n\nJoin the list in order to hear first.',
			}),
		]);

		const { notes } = await response.json();
		const patternNote = notes.find(
			(note) => note.block_id === blocks[1].clientId
		);
		const postNote = notes.find(
			(note) => note.block_id === blocks[0].clientId
		);
		expect(postNote.quick_fix).toBeTruthy();
		expect(patternNote).toBeTruthy();
		expect(patternNote.quick_fix).toBeFalsy();

		// The note is kept on the pattern block in this post.
		await expect
			.poll(() =>
				page.evaluate(
					() =>
						window.wp.data
							.select('core/block-editor')
							.getBlocks()[1].attributes.metadata?.noteId
				)
			)
			.toBe(patternNote.id);
	});

	test('reviews a synced pattern’s overridden text', async ({
		page,
		admin,
		requestUtils,
		aiFeedback,
	}) => {
		await openPost(
			{ page, admin, requestUtils },
			{ Intro: { content: 'Intro for this post.' } }
		);
		await aiFeedback.openSidebar();

		const response = await aiFeedback.runReview();
		expect(response.request().postDataJSON().blocks[1]).toEqual(
			expect.objectContaining({
				name: 'core/block',
				content:
					'Intro for this post.\n\nJoin the list in order to hear first.',
			})
		);
	});
});
