/**
 * Store actions.
 */
import { apiFetch } from '@wordpress/data-controls';
import {
	dispatch as registryDispatch,
	select as registrySelect,
} from '@wordpress/data';
import { store as blockEditorStore } from '@wordpress/block-editor';
import { TYPES } from './reducer';
import { STAGE_ANALYZING, STAGE_ATTACHING } from './review-stages';
import {
	chunkBlocks,
	mergeChunkResponses,
	DEFAULT_CHUNK_SIZE,
} from '../utils/chunk-review';
import { refreshCoreNotes } from '../utils/refresh-core-notes';
import {
	getLinkedNoteIds,
	getRemovedStrengthLinks,
	getReviewLinks,
} from '../utils/strength-notes';
import {
	removeOrphanedSuggestions,
	suggestQuickFixes,
} from '../utils/suggestions';
import { recordCompletedReview } from '../tips';

/**
 * Fetch settings from the server.
 *
 * @return {Object} Settings object.
 */
export function* fetchSettings() {
	yield { type: TYPES.SET_LOADING_SETTINGS, isLoading: true };

	try {
		const settings = yield apiFetch({
			path: '/ai-feedback/v1/settings',
			method: 'GET',
		});

		return settings;
	} catch (error) {
		yield {
			type: TYPES.REVIEW_ERROR,
			error: {
				code: error.code || 'unknown_error',
				message: error.message || 'Failed to fetch settings',
				data: error.data || null,
			},
		};
		throw error;
	}
}

/**
 * Receive settings (called by resolver).
 *
 * @param {Object} settings Settings object.
 * @return {Object} Action object.
 */
export function receiveSettings(settings) {
	return {
		type: TYPES.SET_SETTINGS,
		settings,
	};
}

/**
 * Update settings on the server.
 *
 * @param {Object} settings Settings to update.
 * @return {Object} Action object.
 */
export function* updateSettings(settings) {
	try {
		const response = yield apiFetch({
			path: '/ai-feedback/v1/settings',
			method: 'POST',
			data: settings,
		});

		return {
			type: TYPES.SET_SETTINGS,
			settings: response,
		};
	} catch (error) {
		yield {
			type: TYPES.REVIEW_ERROR,
			error: {
				code: error.code || 'unknown_error',
				message: error.message || 'Failed to update settings',
				data: error.data || null,
			},
		};
		throw error;
	}
}

/**
 * Set the "Who is this for?" audience in the store without saving it.
 *
 * Keeps the next review in step with the field while the user types; the
 * field saves it when it loses focus.
 *
 * @param {string} audience Audience.
 * @return {Object} Action object.
 */
export function setReviewAudience(audience) {
	return {
		type: TYPES.UPDATE_SETTINGS,
		settings: { reviewAudience: audience },
	};
}

/**
 * Clear the link to each strength note a review removed, unless the block
 * gets a new note.
 *
 * @param {Array<number>|undefined} removedIds Removed strength note IDs.
 * @param {Object}                  links      Map of block client ID to its new note ID.
 * @return {Array<string>} Client IDs of the blocks unlinked.
 */
function unlinkRemovedStrengthNotes(removedIds, links) {
	if (!removedIds?.length) {
		return [];
	}

	try {
		const blockEditor = registrySelect(blockEditorStore);
		const unlinked = getRemovedStrengthLinks(
			blockEditor.getBlocks(),
			removedIds
		).filter((clientId) => !links[clientId]);
		unlinked.forEach((clientId) => {
			const { noteId, ...metadata } =
				blockEditor.getBlock(clientId)?.attributes?.metadata || {};
			const remaining = getLinkedNoteIds(noteId).filter(
				(id) => !removedIds.includes(id)
			);
			if (remaining.length) {
				metadata.noteId =
					remaining.length === 1 ? remaining[0] : remaining;
			}
			registryDispatch(blockEditorStore).updateBlockAttributes(clientId, {
				metadata,
			});
		});
		return unlinked;
	} catch (error) {
		// eslint-disable-next-line no-console
		console.warn('[AI-Feedback] Could not unlink strength notes:', error);
		return [];
	}
}

/**
 * Link blocks to their new notes and refresh the notes shown in the editor.
 *
 * @param {Object} response Review response with block_mapping and notes.
 * @param {number} postId   Post ID.
 */
function applyReviewResponse(response, postId) {
	const links = getReviewLinks(response);
	const removedIds = (response.removed_strength_notes || []).map(Number);

	// Unlink strength notes the review replaced, before linking new notes.
	const unlinked = unlinkRemovedStrengthNotes(removedIds, links);
	const needsRemovalRefresh = removedIds.length > 0 || unlinked.length > 0;

	if (Object.keys(links).length === 0) {
		// eslint-disable-next-line no-console
		console.log('[AI-Feedback] No block_mapping in response or empty');
		if (needsRemovalRefresh) {
			refreshCoreNotes();
		}
		return;
	}

	// eslint-disable-next-line no-console
	console.log('[AI-Feedback] Processing block_mapping:', links);

	// Directly update block metadata using registry dispatch
	// This stores the noteId in each block's metadata so WordPress can link blocks to notes
	let updatedCount = 0;
	let errorCount = 0;

	Object.entries(links).forEach(([clientId, noteId]) => {
		try {
			// Get the current block to access existing metadata
			const block = registrySelect(blockEditorStore).getBlock(clientId);

			if (!block) {
				// eslint-disable-next-line no-console
				console.warn(
					`[AI-Feedback] Block ${clientId} not found in editor`
				);
				errorCount++;
				return;
			}

			// Get existing metadata or empty object
			const existingMetadata = block.attributes?.metadata || {};
			const existingIds = getLinkedNoteIds(
				existingMetadata.noteId
			).filter((id) => !removedIds.includes(id));
			const noteIds = [...new Set([...existingIds, noteId])];

			// eslint-disable-next-line no-console
			console.log(
				`[AI-Feedback] Updating block ${clientId} with noteId ${noteId}`,
				{
					existingMetadata,
					blockName: block.name,
				}
			);

			// Update block attributes with the noteId in metadata
			registryDispatch(blockEditorStore).updateBlockAttributes(clientId, {
				metadata: {
					...existingMetadata,
					noteId: noteIds.length === 1 ? noteIds[0] : noteIds,
				},
			});

			// eslint-disable-next-line no-console
			console.log(
				`[AI-Feedback] Successfully updated block ${clientId} with noteId ${noteId}`
			);
			updatedCount++;
		} catch (error) {
			// eslint-disable-next-line no-console
			console.error(
				`[AI-Feedback] Could not update block ${clientId}:`,
				error.message,
				error
			);
			errorCount++;
		}
	});

	// eslint-disable-next-line no-console
	console.log(
		`[AI-Feedback] Block metadata update complete: ${updatedCount} updated, ${errorCount} errors`
	);

	// Strength notes are not in `notes`, so the Notes panel refetches.
	if (
		Object.keys(getReviewLinks({ strength_notes: response.strength_notes }))
			.length > 0 ||
		needsRemovalRefresh
	) {
		refreshCoreNotes();
	}

	// Invalidate core notes/comments resolution to force a refresh in the UI.
	// This ensures the toolbar icon appears immediately without a page refresh.
	try {
		// Inject the notes directly into the core data store.
		// We use 'root' kind and exact query params used by Gutenberg's useBlockComments.
		if (response.notes && response.notes.length > 0) {
			const queryArgs = {
				post: postId,
				type: 'note',
				status: 'all',
				per_page: -1,
			};

			registryDispatch('core').receiveEntityRecords(
				'root',
				'comment',
				response.notes,
				queryArgs,
				true // invalidateCaches
			);

			// Also explicitly invalidate to be sure.
			registryDispatch('core').invalidateResolution('getEntityRecords', [
				'root',
				'comment',
				queryArgs,
			]);
		}

		// Also try to invalidate core/notes if it exists.
		registryDispatch('core/notes')?.invalidateResolution('getNotes', [
			postId,
		]);
	} catch {
		// Fallback to core comments invalidation if specific store isn't available.
		try {
			const queryArgs = {
				post: postId,
				type: 'note',
				status: 'all',
				per_page: -1,
			};
			registryDispatch('core')?.invalidateResolution('getComments', {
				post: postId,
			});
			registryDispatch('core')?.invalidateResolution('getEntityRecords', [
				'root',
				'comment',
				queryArgs,
			]);
		} catch {
			// Ignore errors if stores aren't initialized yet.
		}
	}
}

/**
 * Start a document review.
 *
 * Documents with more blocks than `chunkSize` are reviewed in several
 * requests. Notes from each part are added to the editor as soon as that
 * part finishes, and progress is tracked in the store.
 *
 * @param {Object}  options            Review options.
 * @param {number}  options.postId     Post ID to review.
 * @param {string}  options.title      Post title from editor.
 * @param {Array}   options.blocks     Blocks with clientIds and content.
 * @param {string}  options.model      AI model to use.
 * @param {Array}   options.focusAreas Focus areas.
 * @param {string}  options.targetTone Target tone.
 * @param {string}  options.locale     Feedback locale.
 * @param {string}  options.persona    Reader persona ID.
 * @param {string}  options.audience   Who the document is for.
 * @param {number}  options.chunkSize  Blocks per review request.
 * @param {boolean} options.isRetry    Whether this retries a review that failed because the AI service was unavailable.
 * @return {Object} Action object.
 */
export function* startReview({
	postId,
	title,
	blocks,
	model,
	focusAreas,
	targetTone,
	locale,
	persona,
	audience,
	chunkSize = DEFAULT_CHUNK_SIZE,
	isRetry = false,
}) {
	const chunks = chunkBlocks(blocks, chunkSize);
	const total = chunks.length;

	// eslint-disable-next-line no-console
	console.log('[AI-Feedback] Starting review', {
		postId,
		title,
		blocksCount: blocks.length,
		chunks: total,
		model,
		focusAreas,
		targetTone,
		locale,
	});

	yield { type: TYPES.START_REVIEW, isRetry };

	const responses = [];

	try {
		// Fetch existing feedback history for continuation reviews.
		// This will include unresolved notes with their user replies.
		const feedbackHistory = yield* fetchFeedbackHistory(postId);
		const existingFeedback = feedbackHistory.has_history
			? feedbackHistory.notes
			: [];

		let reviewId = '';

		for (let index = 0; index < total; index++) {
			if (total > 1) {
				yield {
					type: TYPES.SET_REVIEW_PROGRESS,
					progress: { current: index + 1, total },
				};
			}

			const data = {
				post_id: postId,
				title,
				blocks: chunks[index],
				model,
				focus_areas: focusAreas,
				target_tone: targetTone,
				locale,
				existing_feedback: existingFeedback,
			};

			// Optional: the server falls back to the copy editor and no audience.
			if (persona) {
				data.persona = persona;
			}
			if (audience) {
				data.audience = audience;
			}

			if (total > 1) {
				data.chunk_index = index;
				data.chunk_total = total;
				if (reviewId) {
					data.review_id = reviewId;
				}
				if (index === total - 1) {
					data.previous_summaries = responses
						.map((response) => response.summary_text)
						.filter(Boolean);
				}
			}

			yield setReviewStage(STAGE_ANALYZING);

			const response = yield apiFetch({
				path: '/ai-feedback/v1/review',
				method: 'POST',
				data,
			});

			// eslint-disable-next-line no-console
			console.log('[AI-Feedback] Review API response received:', {
				chunk: `${index + 1}/${total}`,
				reviewId: response.review_id,
				noteCount: response.note_count,
			});

			reviewId = response.review_id;
			responses.push(response);

			yield setReviewStage(STAGE_ATTACHING);

			// Show this part's notes right away instead of waiting for
			// the whole document.
			applyReviewResponse(response, postId);
			if (
				response.block_mapping &&
				Object.keys(response.block_mapping).length > 0
			) {
				yield {
					type: TYPES.UPDATE_BLOCK_NOTES,
					blockMapping: response.block_mapping,
				};
			}

			// Keep the sidebar in step with the notes in the editor. The
			// last part is stored by REVIEW_SUCCESS below.
			if (index < total - 1) {
				yield receivePartialReview(mergeChunkResponses(responses));
			}
		}

		// Runs after REVIEW_SUCCESS is stored, since it awaits a request first.
		suggestReviewQuickFixes(responses);

		// Only count once every chunk has finished.
		recordCompletedReview();

		return {
			type: TYPES.REVIEW_SUCCESS,
			review: total > 1 ? mergeChunkResponses(responses) : responses[0],
		};
	} catch (error) {
		// eslint-disable-next-line no-console
		console.error('[AI-Feedback] Review failed:', error);

		// Keep the notes from parts that finished before the failure.
		if (responses.length > 0) {
			suggestReviewQuickFixes(responses);
			yield {
				type: TYPES.REVIEW_SUCCESS,
				review: {
					...mergeChunkResponses(responses),
					is_partial: true,
				},
			};
		}

		return {
			type: TYPES.REVIEW_ERROR,
			error: {
				code: error.code || 'unknown_error',
				message: error.message || 'Review failed',
				data: error.data || null,
			},
		};
	}
}

/**
 * Store the merged review of the parts finished so far.
 *
 * Unlike REVIEW_SUCCESS, this leaves the review running.
 *
 * @param {Object} review Merged review.
 * @return {Object} Action object.
 */
export function receivePartialReview(review) {
	return {
		type: TYPES.RECEIVE_PARTIAL_REVIEW,
		review,
	};
}

/**
 * Turns the quick fixes from a review's responses into suggestions.
 *
 * Not awaited, so the review finishes without waiting on the note writes.
 *
 * @param {Object[]} responses Review responses.
 */
function suggestReviewQuickFixes(responses) {
	suggestQuickFixes(
		responses.flatMap((response) => response.notes || [])
	).catch((error) => {
		// The quick fixes stay available in the sidebar.
		// eslint-disable-next-line no-console
		console.warn('[AI-Feedback] Could not add suggestions:', error);
	});
}

/**
 * Set the current review stage.
 *
 * @param {string} stage Stage key from review-stages.js.
 * @return {Object} Action object.
 */
export function setReviewStage(stage) {
	return {
		type: TYPES.SET_REVIEW_STAGE,
		stage,
	};
}

/**
 * Mark a feedback note as dismissed (resolved) or restore it.
 *
 * The server resolves the note's thread in the Notes panel once its last AI
 * feedback item is dismissed, and reopens it when an item is restored. When
 * that happens, refetch notes so the Notes panel shows the new state.
 *
 * Only the sidebar's Dismiss, its Undo and Restore pass `dismissed`, which
 * counts the dismissal (or takes it back) toward offering to stop flagging
 * that kind of note. A note resolved by applying its fix is not counted.
 *
 * @param {number}  noteId              Note ID.
 * @param {boolean} isResolved          Whether the note should be resolved.
 * @param {Object}  [options]
 * @param {boolean} [options.dismissed] Whether the user dismissed or restored the note by hand.
 * @return {Object} Action object.
 */
export function* setNoteResolved(noteId, isResolved, { dismissed } = {}) {
	const request = {
		path: `/ai-feedback/v1/notes/${noteId}/${
			isResolved ? 'resolve' : 'unresolve'
		}`,
		method: 'POST',
	};
	if (dismissed) {
		request.data = { dismissed: true };
	}
	const response = yield apiFetch(request);

	if (response?.thread_changed) {
		refreshCoreNotes();
	}

	if (dismissed) {
		yield {
			type: TYPES.RECEIVE_RULE_OFFER,
			ruleOffer: response?.rule_offer || null,
			kind: response?.kind || '',
		};
	}

	return {
		type: TYPES.SET_NOTE_RESOLVED,
		noteId,
		isResolved,
		threadId: response?.thread_id || null,
		threadResolved: !!response?.thread_resolved,
	};
}

/**
 * Close the offer to stop flagging a kind of note.
 *
 * @return {Object} Action object.
 */
export function clearRuleOffer() {
	return { type: TYPES.CLEAR_RULE_OFFER };
}

/**
 * Note that the author saved the offered rule, so a later offer of the
 * same kind is shown afresh rather than as saved.
 *
 * @return {Object} Action object.
 */
export function markRuleOfferSaved() {
	return { type: TYPES.MARK_RULE_OFFER_SAVED };
}

/**
 * Record whether a note's quick fix has been applied.
 *
 * @param {number}  noteId    Note ID.
 * @param {boolean} isApplied Whether the fix is applied.
 * @return {Object} Action object.
 */
export function setFixApplied(noteId, isApplied) {
	return {
		type: TYPES.SET_FIX_APPLIED,
		noteId,
		isApplied,
	};
}

/**
 * Record a note's Gutenberg suggestion status.
 *
 * @param {number}      noteId Note ID.
 * @param {string|null} status Suggestion status, or null when the note is not a suggestion.
 * @return {Object} Action object.
 */
export function setSuggestionStatus(noteId, status) {
	return {
		type: TYPES.SET_SUGGESTION_STATUS,
		noteId,
		status,
	};
}

/**
 * Update block metadata with note IDs.
 * This is a control that dispatches to the block editor store.
 *
 * @param {Object} blockMapping Map of clientId to noteId.
 * @return {Object} Action object.
 */
export function updateBlockNotes(blockMapping) {
	return {
		type: TYPES.UPDATE_BLOCK_NOTES,
		blockMapping,
	};
}

/**
 * Clear error state.
 *
 * @return {Object} Action object.
 */
export function clearError() {
	return {
		type: TYPES.CLEAR_ERROR,
	};
}

/**
 * Set available models.
 *
 * @param {Array} models Available models.
 * @return {Object} Action object.
 */
export function setAvailableModels(models) {
	return {
		type: TYPES.SET_AVAILABLE_MODELS,
		models,
	};
}

/**
 * Set available focus areas.
 *
 * @param {Array} areas Available focus areas.
 * @return {Object} Action object.
 */
export function setAvailableFocusAreas(areas) {
	return {
		type: TYPES.SET_AVAILABLE_FOCUS_AREAS,
		areas,
	};
}

/**
 * Set available tones.
 *
 * @param {Array} tones Available tones.
 * @return {Object} Action object.
 */
export function setAvailableTones(tones) {
	return {
		type: TYPES.SET_AVAILABLE_TONES,
		tones,
	};
}

/**
 * Fetch previous review for a post.
 *
 * @param {number} postId Post ID.
 * @return {Object} Action object.
 */
export function* fetchPreviousReview(postId) {
	yield { type: TYPES.FETCHING_PREVIOUS_REVIEW };

	try {
		const response = yield apiFetch({
			path: `/ai-feedback/v1/notes/post/${postId}/latest-review`,
			method: 'GET',
		});

		// eslint-disable-next-line no-console
		console.log('[AI-Feedback] Previous review fetched:', {
			hasReview: response.has_review,
			reviewId: response.review?.review_id,
			noteCount: response.review?.note_count,
		});

		// Covers pending suggestions from every review, not only this one.
		removeOrphanedSuggestions(postId).catch(() => {
			// Suggestions without markers stay; the next load retries.
		});

		if (response.has_review && response.review) {
			return {
				type: TYPES.RECEIVE_PREVIOUS_REVIEW,
				review: response.review,
			};
		}

		return {
			type: TYPES.RECEIVE_PREVIOUS_REVIEW,
			review: null,
		};
	} catch (error) {
		// eslint-disable-next-line no-console
		console.error('[AI-Feedback] Failed to fetch previous review:', error);
		return {
			type: TYPES.RECEIVE_PREVIOUS_REVIEW,
			review: null,
		};
	}
}

/**
 * Receive previous review (called by resolver).
 *
 * @param {Object|null} review Review object or null.
 * @return {Object} Action object.
 */
export function receivePreviousReview(review) {
	return {
		type: TYPES.RECEIVE_PREVIOUS_REVIEW,
		review,
	};
}

/**
 * Fetch feedback history for continuation reviews.
 *
 * @param {number} postId Post ID.
 * @return {Object} Feedback history response.
 */
export function* fetchFeedbackHistory(postId) {
	try {
		const response = yield apiFetch({
			path: `/ai-feedback/v1/notes/post/${postId}/feedback-history`,
			method: 'GET',
		});

		// eslint-disable-next-line no-console
		console.log('[AI-Feedback] Feedback history fetched:', {
			hasHistory: response.has_history,
			noteCount: response.total,
		});

		return response;
	} catch (error) {
		// eslint-disable-next-line no-console
		console.error('[AI-Feedback] Failed to fetch feedback history:', error);
		return { notes: [], has_history: false, total: 0 };
	}
}

/**
 * Receive the review history for a post.
 *
 * @param {number} postId  Post ID.
 * @param {Array}  history History entries, newest first.
 * @return {Object} Action object.
 */
export function receiveReviewHistory(postId, history) {
	return {
		type: TYPES.RECEIVE_REVIEW_HISTORY,
		postId,
		history,
	};
}

/**
 * Receive a past review with its notes.
 *
 * @param {number}      postId   Post ID.
 * @param {string}      reviewId Review ID.
 * @param {Object|null} review   Review, or null if not found.
 * @return {Object} Action object.
 */
export function receiveHistoryReview(postId, reviewId, review) {
	return {
		type: TYPES.RECEIVE_HISTORY_REVIEW,
		postId,
		reviewId,
		review,
	};
}
