/**
 * Internal dependencies
 */
import { describe, it, expect, vi } from 'vitest';
import reducer, { initialState, TYPES } from '../reducer';
import { getRuleOffer, getUnresolvedNotesCount } from '../selectors';
import {
	clearRuleOffer,
	markRuleOfferSaved,
	setNoteResolved,
} from '../actions';
import { refreshCoreNotes } from '../../utils/refresh-core-notes';

vi.mock('@wordpress/block-editor', () => ({ store: 'core/block-editor' }));

vi.mock('../../utils/refresh-core-notes', () => ({
	refreshCoreNotes: vi.fn(),
}));

const stateWithNotes = {
	...initialState,
	lastReview: {
		notes: [
			{ id: 1, is_resolved: false },
			{ id: 2, is_resolved: false },
		],
	},
};

describe('SET_NOTE_RESOLVED', () => {
	it('flags only the matching note', () => {
		const state = reducer(stateWithNotes, {
			type: TYPES.SET_NOTE_RESOLVED,
			noteId: 2,
			isResolved: true,
		});

		expect(state.lastReview.notes).toEqual([
			{ id: 1, is_resolved: false },
			{ id: 2, is_resolved: true },
		]);
		expect(getUnresolvedNotesCount(state)).toBe(1);
	});

	it('ignores the action without a review', () => {
		const state = reducer(initialState, {
			type: TYPES.SET_NOTE_RESOLVED,
			noteId: 1,
			isResolved: true,
		});

		expect(state).toBe(initialState);
	});
});

describe('setNoteResolved', () => {
	it.each([
		[true, 'resolve'],
		[false, 'unresolve'],
	])('with %s calls the %s endpoint', (isResolved, endpoint) => {
		const generator = setNoteResolved(5, isResolved);

		expect(generator.next().value.request).toEqual({
			path: `/ai-feedback/v1/notes/5/${endpoint}`,
			method: 'POST',
		});
		expect(generator.next({ success: true }).value).toEqual({
			type: TYPES.SET_NOTE_RESOLVED,
			noteId: 5,
			isResolved,
			threadId: null,
			threadResolved: false,
		});
	});

	it('refreshes core notes when the thread status changed', () => {
		refreshCoreNotes.mockClear();
		const generator = setNoteResolved(5, true);
		generator.next();

		expect(
			generator.next({
				success: true,
				thread_id: 3,
				thread_resolved: true,
				thread_changed: true,
			}).value
		).toEqual({
			type: TYPES.SET_NOTE_RESOLVED,
			noteId: 5,
			isResolved: true,
			threadId: 3,
			threadResolved: true,
		});
		expect(refreshCoreNotes).toHaveBeenCalled();
	});

	it('leaves core notes alone when the thread is unchanged', () => {
		refreshCoreNotes.mockClear();
		const generator = setNoteResolved(5, true);
		generator.next();
		generator.next({ success: true, thread_id: 3, thread_changed: false });

		expect(refreshCoreNotes).not.toHaveBeenCalled();
	});
});

describe('SET_NOTE_RESOLVED thread status', () => {
	it.each([
		[true, 'approved'],
		[false, 'hold'],
	])(
		'mirrors a %s thread status on the top-level note',
		(threadResolved, status) => {
			const state = reducer(stateWithNotes, {
				type: TYPES.SET_NOTE_RESOLVED,
				noteId: 2,
				isResolved: threadResolved,
				threadId: 1,
				threadResolved,
			});

			expect(state.lastReview.notes[0].status).toBe(status);
			expect(state.lastReview.notes[1].status).toBeUndefined();
		}
	);
});

describe('dismissal rule offer', () => {
	const offer = {
		kind: 'passive voice',
		text: "Don't flag passive voice.",
		count: 3,
	};

	it('sends dismissed and passes on the offer', () => {
		const generator = setNoteResolved(5, true, { dismissed: true });

		expect(generator.next().value.request).toEqual({
			path: '/ai-feedback/v1/notes/5/resolve',
			method: 'POST',
			data: { dismissed: true },
		});
		expect(
			generator.next({ success: true, rule_offer: offer }).value
		).toEqual({
			type: TYPES.RECEIVE_RULE_OFFER,
			ruleOffer: offer,
			kind: '',
		});
		expect(generator.next().value.type).toBe(TYPES.SET_NOTE_RESOLVED);
	});

	it('stores an offer and keeps it when a later dismissal has none', () => {
		let state = reducer(initialState, {
			type: TYPES.RECEIVE_RULE_OFFER,
			ruleOffer: offer,
			kind: '',
		});
		expect(getRuleOffer(state)).toEqual({ ...offer, round: 0 });

		state = reducer(state, {
			type: TYPES.RECEIVE_RULE_OFFER,
			ruleOffer: null,
			kind: 'jargon',
		});
		expect(getRuleOffer(state)).toEqual({ ...offer, round: 0 });
	});

	it('keeps the round until the offer is saved, then starts a new one', () => {
		const receive = (state) =>
			reducer(state, {
				type: TYPES.RECEIVE_RULE_OFFER,
				ruleOffer: { ...offer, count: 4 },
				kind: '',
			});
		let state = receive({
			...initialState,
			ruleOffer: { ...offer, round: 0 },
		});
		expect(getRuleOffer(state).round).toBe(0);

		state = reducer(state, markRuleOfferSaved());
		expect(getRuleOffer(state).isSaved).toBe(true);

		state = receive(state);
		expect(getRuleOffer(state)).toEqual({ ...offer, count: 4, round: 1 });
	});

	it('keeps a saved offer when a restore of its kind follows', () => {
		const saved = { ...offer, round: 0, isSaved: true };
		const state = reducer(
			{ ...initialState, ruleOffer: saved },
			{
				type: TYPES.RECEIVE_RULE_OFFER,
				ruleOffer: null,
				kind: offer.kind,
			}
		);
		expect(getRuleOffer(state)).toBe(saved);
	});

	it('takes the offer back when a restore leaves too few dismissals', () => {
		const state = reducer(
			{ ...initialState, ruleOffer: offer },
			{
				type: TYPES.RECEIVE_RULE_OFFER,
				ruleOffer: null,
				kind: 'Passive  Voice',
			}
		);
		expect(getRuleOffer(state)).toBeNull();
	});

	it('closes the offer, and a new review closes it too', () => {
		const withOffer = { ...initialState, ruleOffer: offer };

		expect(getRuleOffer(reducer(withOffer, clearRuleOffer()))).toBeNull();
		expect(
			getRuleOffer(reducer(withOffer, { type: TYPES.START_REVIEW }))
		).toBeNull();
	});
});
