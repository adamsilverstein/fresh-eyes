/**
 * Tests for the offer to stop flagging a kind of note after repeated dismissals.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { speak } from '@wordpress/a11y';
import { useDispatch, useSelect } from '@wordpress/data';
import DismissalRuleOffer from '../DismissalRuleOffer';
import { resetHouseStyle } from '../../utils/house-style';

vi.mock('@wordpress/api-fetch', () => ({ default: vi.fn() }));
vi.mock('@wordpress/a11y', () => ({ speak: vi.fn() }));
vi.mock('@wordpress/data', async (importOriginal) => ({
	...(await importOriginal()),
	useSelect: vi.fn(),
	useDispatch: vi.fn(),
}));
vi.mock('../../store', () => ({ STORE_NAME: 'ai-feedback' }));

const OFFER = {
	kind: 'passive voice',
	text: "Don't flag passive voice.",
	count: 3,
};

const RULES = {
	site: [],
	user: [],
	can_manage_site: false,
	max_rules: 20,
	max_length: 150,
};

/**
 * Render with an offer in the store.
 *
 * @param {Object|null} offer Offer.
 * @return {Object} Spies and render result.
 */
function renderOffer(offer) {
	const clearRuleOffer = vi.fn();
	const markRuleOfferSaved = vi.fn();
	useSelect.mockImplementation((mapSelect) =>
		mapSelect(() => ({ getRuleOffer: () => offer }))
	);
	useDispatch.mockReturnValue({ clearRuleOffer, markRuleOfferSaved });
	return {
		clearRuleOffer,
		markRuleOfferSaved,
		...render(<DismissalRuleOffer />),
	};
}

/**
 * Show another offer in the store.
 *
 * @param {(ui: Element) => void} rerender Render result's rerender.
 * @param {Object|null}           offer    Offer.
 */
function showOffer(rerender, offer) {
	useSelect.mockImplementation((mapSelect) =>
		mapSelect(() => ({ getRuleOffer: () => offer }))
	);
	rerender(<DismissalRuleOffer />);
}

beforeEach(() => {
	resetHouseStyle();
	apiFetch.mockReset();
	apiFetch.mockImplementation(({ method }) =>
		Promise.resolve(method ? {} : RULES)
	);
	speak.mockClear();
});

describe('DismissalRuleOffer', () => {
	it('shows nothing without an offer', () => {
		const { container } = renderOffer(null);

		expect(container).toBeEmptyDOMElement();
		expect(speak).not.toHaveBeenCalled();
	});

	it('offers the proposed rule, says why, and announces it', () => {
		renderOffer(OFFER);

		expect(screen.getByText('Stop flagging this?')).toBeVisible();
		expect(
			screen.getByText('You dismissed 3 notes about “passive voice”.')
		).toBeVisible();
		expect(screen.getByLabelText('Rule for future reviews')).toHaveValue(
			"Don't flag passive voice."
		);
		expect(speak).toHaveBeenCalledWith(
			'Fresh Eyes can stop flagging passive voice.',
			expect.anything()
		);
		// Nothing is saved without a click.
		expect(apiFetch).not.toHaveBeenCalledWith(
			expect.objectContaining({ method: 'POST' })
		);
	});

	it('closes with Not now', async () => {
		const user = userEvent.setup();
		const { clearRuleOffer } = renderOffer(OFFER);

		await user.click(screen.getByRole('button', { name: 'Not now' }));

		expect(clearRuleOffer).toHaveBeenCalled();
		expect(apiFetch).toHaveBeenCalledWith(
			expect.objectContaining({
				path: '/ai-feedback/v1/house-style/dismissal-offers/dismiss',
			})
		);
	});

	it('marks the offer saved, and shows a later one afresh', async () => {
		const user = userEvent.setup();
		const { markRuleOfferSaved, rerender } = renderOffer({
			...OFFER,
			round: 0,
		});
		const field = screen.getByLabelText('Rule for future reviews');
		await user.clear(field);
		await user.type(field, "Don't flag passive voice in quotes.");

		await user.click(screen.getByRole('button', { name: 'Remember' }));

		expect(markRuleOfferSaved).toHaveBeenCalled();
		expect(await screen.findByText(/^Saved to house style/)).toBeVisible();

		// Same kind again after more dismissals, in the next round.
		showOffer(rerender, { ...OFFER, round: 1, isSaved: false });

		expect(screen.getByRole('button', { name: 'Remember' })).toBeVisible();
		expect(screen.getByLabelText('Rule for future reviews')).toHaveValue(
			"Don't flag passive voice."
		);
	});

	it('keeps the offer when saving fails', async () => {
		const user = userEvent.setup();
		apiFetch.mockImplementation(({ method }) =>
			method ? Promise.reject(new Error('Nope.')) : Promise.resolve(RULES)
		);
		const { markRuleOfferSaved } = renderOffer(OFFER);

		await user.click(screen.getByRole('button', { name: 'Remember' }));

		expect(await screen.findByRole('alert')).toHaveTextContent('Nope.');
		expect(markRuleOfferSaved).not.toHaveBeenCalled();
		expect(screen.getByRole('button', { name: 'Remember' })).toBeVisible();
	});
});
