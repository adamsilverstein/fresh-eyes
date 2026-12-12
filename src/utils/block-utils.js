/**
 * Utility functions for block content extraction.
 */
import {
	getBlockType,
	getBlockTypes,
	getSaveContent,
	getSaveElement,
} from '@wordpress/blocks';
import { create } from '@wordpress/rich-text';
import { debugLog } from './debug';
import { getLinkedNoteIds } from './strength-notes';

/**
 * Extract text content from a block's innerHTML.
 *
 * @param {string} innerHTML The block's innerHTML.
 * @return {string} Plain text content.
 */
export function extractTextContent(innerHTML) {
	if (!innerHTML) {
		return '';
	}
	// Create a temporary element to strip HTML tags
	const temp = document.createElement('div');
	temp.innerHTML = innerHTML;
	return temp.textContent || temp.innerText || '';
}

/**
 * Extract a block's text as the editor's rich text reads it.
 *
 * A quick fix's `find` is matched against this text on the server and
 * against `create( { html } ).text` in the editor, so a line break is "\n",
 * whitespace is kept as written and a footnote, an inline image or a
 * comment is U+FFFC. Block delimiters mark blocks, not text, so they are
 * dropped. Shares its cases with Reply_Service::editor_text() through
 * tests/fixtures/editor-text.json.
 *
 * @param {string} innerHTML The block's HTML.
 * @return {string} Plain text content.
 */
export function extractEditorText(innerHTML) {
	if (!innerHTML) {
		return '';
	}
	return create({ html: innerHTML.replace(/<!--\s+\/?wp:[\s\S]*?-->/g, '') })
		.text;
}

/**
 * Text of a block a review's quick fixes are matched against.
 *
 * A block with inner blocks and its own rich text, like a list item with
 * a nested list, is edited in its `content` alone, so that is its text.
 *
 * @param {Object} block      Block.
 * @param {string} rawContent The block's own HTML, without its inner blocks.
 * @return {string} Text.
 */
function getReviewText(block, rawContent) {
	const own = block.attributes?.content;
	if (block.innerBlocks?.length && own !== undefined && own !== null) {
		return extractEditorText(
			typeof own === 'string' ? own : own.toHTMLString()
		);
	}
	// An image block's <img> is the block, not an inline image in its text.
	return block.name === 'core/image'
		? extractTextContent(rawContent)
		: extractEditorText(rawContent);
}

/**
 * Fingerprint a block's text so a note can find the block again after a
 * reload, when its clientId has changed.
 *
 * @param {string} name    Block name.
 * @param {string} content Block text content.
 * @return {string} FNV-1a hash of the name and content, in base 36.
 */
/* eslint-disable no-bitwise -- FNV-1a needs 32-bit integer math. */
export function getBlockAnchor(name, content) {
	const text = `${name}\n${content}`;
	let hash = 0x811c9dc5;
	for (let index = 0; index < text.length; index++) {
		hash ^= text.charCodeAt(index);
		hash = Math.imul(hash, 0x01000193);
	}
	return (hash >>> 0).toString(36);
}
/* eslint-enable no-bitwise */

/**
 * The attributes formatting fixes depend on, for the server to check them
 * against (see Block_Change::get_block_attributes()).
 *
 * @param {Object} block Block.
 * @return {Object|null} Attributes, or null for other block types.
 */
export function getFormattingAttributes(block) {
	const attributes = block.attributes || {};
	switch (block.name) {
		case 'core/heading':
			return { level: attributes.level ?? 2 };
		case 'core/list':
			return { ordered: !!attributes.ordered };
		case 'core/image':
			return {
				alt: typeof attributes.alt === 'string' ? attributes.alt : '',
				...(Number.isInteger(attributes.id) && attributes.id > 0
					? { id: attributes.id }
					: {}),
				...(typeof attributes.url === 'string' &&
				!attributes.url.startsWith('blob:')
					? { url: attributes.url }
					: {}),
			};
		default:
			return null;
	}
}

/**
 * Get a block's own HTML as it is now, without its inner blocks.
 *
 * `originalContent` is the markup the block was parsed from and is not
 * updated when the block is edited, so it is only used for blocks that
 * failed validation, as core's serializer does, or cannot be saved here.
 *
 * @param {Object} block Block from the editor.
 * @return {string} Block HTML.
 */
export function getBlockOwnHTML(block) {
	// The Custom HTML block keeps its markup in `innerContent`, which is
	// updated as it is edited, and saves nothing. Its string fragments are
	// its own markup, the `null` ones mark inner blocks. Only that block:
	// the serializer ignores `innerContent` on any other.
	if (block.name === 'core/html' && Array.isArray(block.innerContent)) {
		return block.innerContent
			.filter((part) => typeof part === 'string')
			.join('');
	}

	const saved = block.originalContent || '';
	if (block.isValid === false || !getBlockType(block.name)) {
		return saved;
	}
	const attributes = block.attributes ?? {};
	try {
		const html = getSaveContent(block.name, attributes, []);
		// A save that renders nothing, like a table with its rows deleted or
		// an embed without a URL, has no text now. Its loaded markup would
		// bring deleted text back. A Custom HTML block made with its markup
		// in the deprecated `content` attribute, not yet moved to
		// `innerContent`, saves nothing but still has that markup.
		if (!html && getSaveElement(block.name, attributes, []) === null) {
			return block.name === 'core/html' &&
				typeof attributes.content === 'string'
				? attributes.content
				: '';
		}
		return html;
	} catch (error) {
		debugLog(
			`Could not save ${block.name}, using its loaded markup.`,
			error
		);
		return saved;
	}
}

/**
 * Name of the synced pattern block, which shows a pattern stored on its own
 * and shared by every post that uses it.
 */
export const SYNCED_PATTERN = 'core/block';

/**
 * Binding source of a pattern block's overrides.
 */
const PATTERN_OVERRIDES = 'core/pattern-overrides';

/**
 * A block in a synced pattern, with the post's overrides applied.
 *
 * A pattern's blocks hold the pattern's own attributes. Text overridden in
 * this post is in the pattern block's `content` attribute, keyed by the
 * block's `metadata.name`, as Gutenberg's pattern overrides source reads it.
 *
 * @param {Object} block     Block in the pattern.
 * @param {Object} overrides The pattern block's `content` attribute.
 * @return {Object} The block as it shows in the post.
 */
function withOverrides(block, overrides) {
	const { name, bindings } = block.attributes?.metadata ?? {};
	const values = name ? overrides?.[name] : undefined;
	if (!values || !bindings) {
		return block;
	}
	const isBound = (attribute) =>
		(bindings[attribute] ?? bindings.__default)?.source ===
		PATTERN_OVERRIDES;
	const attributes = { ...block.attributes };
	let changed = false;
	for (const [attribute, value] of Object.entries(values)) {
		if (isBound(attribute)) {
			// An empty string stands for an attribute cleared in the post.
			attributes[attribute] = value === '' ? undefined : value;
			changed = true;
		}
	}
	return changed ? { ...block, attributes } : block;
}

/**
 * Text of a synced pattern's blocks, as they show in the post.
 *
 * The pattern's blocks are not its inner blocks in the post's tree: they are
 * held apart as the pattern block's controlled inner blocks, read with the
 * block editor's `getBlocks( clientId )`.
 *
 * @param {Object}                          pattern   Pattern block.
 * @param {(clientId?: string) => Object[]} getBlocks The block editor's `getBlocks` selector.
 * @param {number}                          [limit]   Stop after this many texts.
 * @param {Set<number>}                     [seen]    Refs of the patterns being read, so a cycle ends.
 * @return {string[]} Text of each block with text, in order.
 */
function getPatternTexts(
	pattern,
	getBlocks,
	limit = Infinity,
	seen = new Set()
) {
	const { ref, content: overrides } = pattern.attributes ?? {};
	if (seen.has(ref)) {
		return [];
	}
	// A pattern with no ref yet can't hold itself, and isn't one to skip.
	const inside = typeof ref === 'number' ? new Set(seen).add(ref) : seen;
	const texts = [];
	const read = (blocks) => {
		for (const block of blocks) {
			if (texts.length >= limit) {
				return;
			}
			if (block.name === SYNCED_PATTERN) {
				texts.push(
					...getPatternTexts(
						block,
						getBlocks,
						limit - texts.length,
						inside
					)
				);
				continue;
			}
			const shown = withOverrides(block, overrides);
			const text = getReviewText(shown, getBlockOwnHTML(shown)).trim();
			if (text.replace(/[\uFFFC\s]/g, '') !== '') {
				texts.push(text);
			}
			read(block.innerBlocks ?? []);
		}
	};
	read(getBlocks?.(pattern.clientId) ?? []);
	return texts;
}

/**
 * Recursively extract blocks with their clientIds and content.
 *
 * Inner blocks carry their parent's client ID, so the server can tell a
 * block from the blocks inside it.
 *
 * A synced pattern is sent as one block, named `core/block`, with the text
 * of all of its blocks. Its text belongs to the pattern, not the post, so
 * the server reviews it without proposing edits, and a note on it is kept on
 * the pattern block in this post. Without `getBlocks` it is left out.
 *
 * @param {Array}                           blocks      Array of blocks from the editor.
 * @param {(clientId?: string) => Object[]} [getBlocks] The block editor's `getBlocks` selector, to read synced patterns.
 * @return {Array} Simplified block data for API.
 */
export function extractBlockData(blocks, getBlocks) {
	return extractBlocks(blocks, getBlocks, '');
}

/**
 * Extract blocks' data for extractBlockData().
 *
 * @param {Array}                           blocks    Array of blocks from the editor.
 * @param {(clientId?: string) => Object[]} getBlocks The block editor's `getBlocks` selector.
 * @param {string}                          parent    Client ID of the blocks' parent, '' at the top level.
 * @return {Array} Simplified block data for API.
 */
function extractBlocks(blocks, getBlocks, parent) {
	const result = [];

	for (const block of blocks) {
		if (block.name === SYNCED_PATTERN) {
			const content = getPatternTexts(block, getBlocks).join('\n\n');
			if (content) {
				result.push({
					clientId: block.clientId,
					name: block.name,
					content,
					anchor: getBlockAnchor(block.name, content),
					...(parent ? { parent } : {}),
				});
			}
			continue;
		}

		const rawContent = getBlockOwnHTML(block);
		const content = getReviewText(block, rawContent);
		// Objects alone, like a cover's image (U+FFFC), are no text to review.
		const hasText = content.replace(/[\uFFFC\s]/g, '') !== '';

		// Only include blocks with actual content, and images, whose alt
		// text is reviewed even without a caption.
		const attributes = getFormattingAttributes(block);
		const isImage = block.name === 'core/image' && !!attributes?.url;
		const noteIds = getLinkedNoteIds(block.attributes?.metadata?.noteId);
		if (hasText || isImage) {
			result.push({
				clientId: block.clientId,
				name: block.name,
				content: content.trim(),
				// A captionless image is told apart by its URL. Anchors hash
				// the text read without line breaks, as for notes saved before.
				anchor: getBlockAnchor(
					block.name,
					extractTextContent(rawContent).trim() ||
						(isImage ? attributes.url : '')
				),
				...(parent ? { parent } : {}),
				...(attributes ? { attributes } : {}),
				// So a strength note never replaces the block's thread.
				...(noteIds.length
					? { note_id: noteIds.length === 1 ? noteIds[0] : noteIds }
					: {}),
			});
		}

		// Recursively process inner blocks
		if (block.innerBlocks && block.innerBlocks.length > 0) {
			result.push(
				...extractBlocks(block.innerBlocks, getBlocks, block.clientId)
			);
		}
	}

	return result;
}

/**
 * Whether each block, inner blocks included, has text, by block object.
 *
 * The editor replaces a block's object, and its parents', only when it
 * changes, so typing in one block re-reads just that block and its parents.
 * A block is read by its type's save, so the results are dropped when the
 * registered block types change.
 */
let hasTextCache = new WeakMap();

/**
 * The registered block types `hasTextCache` was filled under.
 */
let hasTextCacheTypes;

/**
 * Whether each synced pattern has text, by its blocks' array: see
 * patternHasText(). Dropped with `hasTextCache`.
 */
let patternTextCache = new WeakMap();

/**
 * Check if blocks array contains any text content.
 *
 * @param {Array}                           blocks      Array of blocks from the editor.
 * @param {(clientId?: string) => Object[]} [getBlocks] The block editor's `getBlocks` selector, to read synced patterns.
 * @return {boolean} True if blocks contain text content.
 */
export function hasTextContent(blocks, getBlocks) {
	// The same array until a type is registered or unregistered.
	const types = getBlockTypes();
	if (types !== hasTextCacheTypes) {
		hasTextCache = new WeakMap();
		patternTextCache = new WeakMap();
		hasTextCacheTypes = types;
	}
	return someHaveText(blocks, getBlocks);
}

/**
 * Whether any of the blocks, inner blocks included, has text.
 *
 * @param {Array}                           blocks    Array of blocks from the editor.
 * @param {(clientId?: string) => Object[]} getBlocks The block editor's `getBlocks` selector.
 * @return {boolean} True if blocks contain text content.
 */
function someHaveText(blocks, getBlocks) {
	return blocks.some((block) => {
		if (!block.name) {
			return false;
		}
		if (block.name === SYNCED_PATTERN) {
			return patternHasText(block, getBlocks);
		}
		if (!hasTextCache.has(block)) {
			const text = extractTextContent(getBlockOwnHTML(block));
			const inner = block.innerBlocks ?? [];
			// A block with no text of its own that holds a pattern stays the
			// same object when the pattern's blocks change, so only its lack
			// of own text is kept, as null, and its inner blocks are read
			// again each time.
			hasTextCache.set(
				block,
				text.trim().length > 0 ||
					(hasPattern(inner) ? null : someHaveText(inner, getBlocks))
			);
		}
		const hasText = hasTextCache.get(block);
		return hasText ?? someHaveText(block.innerBlocks ?? [], getBlocks);
	});
}

/**
 * Whether a synced pattern has text, kept by its blocks' array.
 *
 * The pattern block stays the same object when its pattern's blocks load or
 * change, but `getBlocks( clientId )` returns a new array then. A result is
 * kept for the pattern block it was read for, as its overrides may change,
 * and not when the pattern holds another, whose blocks may change apart.
 *
 * @param {Object}                          pattern   Pattern block.
 * @param {(clientId?: string) => Object[]} getBlocks The block editor's `getBlocks` selector.
 * @return {boolean} True if the pattern has text.
 */
function patternHasText(pattern, getBlocks) {
	const blocks = getBlocks?.(pattern.clientId);
	const kept = blocks && patternTextCache.get(blocks);
	if (kept?.pattern === pattern) {
		return kept.hasText;
	}
	const hasText = getPatternTexts(pattern, getBlocks, 1).length > 0;
	if (blocks && !hasPattern(blocks)) {
		patternTextCache.set(blocks, { pattern, hasText });
	}
	return hasText;
}

/**
 * Whether any of the blocks, inner blocks included, is a synced pattern.
 *
 * @param {Array} blocks Array of blocks from the editor.
 * @return {boolean} True if a block is a synced pattern.
 */
function hasPattern(blocks) {
	return blocks.some(
		(block) =>
			block.name === SYNCED_PATTERN || hasPattern(block.innerBlocks ?? [])
	);
}
