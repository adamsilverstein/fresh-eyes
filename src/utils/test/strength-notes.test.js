/**
 * External dependencies
 */
import { describe, expect, it } from 'vitest';

/**
 * Internal dependencies
 */
import { getRemovedStrengthLinks, getReviewLinks } from '../strength-notes';

const block = (clientId, noteId, innerBlocks = []) => ({
	clientId,
	attributes: noteId ? { metadata: { noteId } } : {},
	innerBlocks,
});

describe('getRemovedStrengthLinks', () => {
	it('finds blocks, inner blocks included, linking a removed note', () => {
		const blocks = [
			block('a', 5),
			block('group', null, [block('inner', 6), block('kept', 7)]),
			block('plain'),
		];

		expect(getRemovedStrengthLinks(blocks, [5, 6])).toEqual(['a', 'inner']);
	});

	it('finds nothing when no note was removed', () => {
		expect(getRemovedStrengthLinks([block('a', 5)], [])).toEqual([]);
		expect(getRemovedStrengthLinks([block('a', 5)], undefined)).toEqual([]);
	});
});

describe('getReviewLinks', () => {
	it('links feedback threads and strength notes', () => {
		expect(
			getReviewLinks({
				block_mapping: { a: 1 },
				strength_notes: { b: 2 },
			})
		).toEqual({ a: 1, b: 2 });
	});

	it('reads an empty PHP map, sent as a list, as no links', () => {
		expect(
			getReviewLinks({ block_mapping: [], strength_notes: [] })
		).toEqual({});
		expect(getReviewLinks({})).toEqual({});
	});
});
