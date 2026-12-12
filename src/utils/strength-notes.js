/**
 * Helpers for the strength notes a review leaves on blocks.
 */

/**
 * Read all valid IDs from a block's scalar or array note link.
 *
 * @param {number|string|Array<number|string>|undefined} linked The block's metadata.noteId.
 * @return {Array<number>} Linked note IDs.
 */
export function getLinkedNoteIds(linked) {
	return []
		.concat(linked)
		.map(Number)
		.filter((id) => Number.isInteger(id) && id > 0);
}

/**
 * Client IDs of the blocks linking a strength note the review removed.
 *
 * @param {Array}         blocks     Editor blocks.
 * @param {Array<number>} removedIds IDs of the removed strength notes.
 * @return {Array<string>} Client IDs, inner blocks included.
 */
export function getRemovedStrengthLinks(blocks, removedIds) {
	const removed = new Set((removedIds || []).map(Number));
	if (removed.size === 0) {
		return [];
	}

	const found = [];
	const visit = (list) => {
		for (const block of list || []) {
			const linked = block.attributes?.metadata?.noteId;
			if (getLinkedNoteIds(linked).some((id) => removed.has(id))) {
				found.push(block.clientId);
			}
			visit(block.innerBlocks);
		}
	};
	visit(blocks);

	return found;
}

/**
 * Every block a review links to a note: its feedback threads and its
 * strength notes.
 *
 * @param {Object} response Review response.
 * @return {Object} Map of block client ID to note ID.
 */
export function getReviewLinks(response) {
	const asMap = (value) =>
		value && typeof value === 'object' && !Array.isArray(value)
			? value
			: {};

	return {
		...asMap(response?.block_mapping),
		...asMap(response?.strength_notes),
	};
}
