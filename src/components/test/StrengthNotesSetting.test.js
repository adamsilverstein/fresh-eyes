/**
 * Tests for the preference that leaves strengths as notes on their blocks.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useSelect, useDispatch } from '@wordpress/data';
import StrengthNotesSetting from '../StrengthNotesSetting';

// The real CheckboxControl is rendered, and its packages need the rest of
// @wordpress/data.
vi.mock('@wordpress/data', async (importOriginal) => ({
	...(await importOriginal()),
	useSelect: vi.fn(),
	useDispatch: vi.fn(),
}));

vi.mock('../../store', () => ({
	STORE_NAME: 'ai-feedback/store',
}));

const LABEL = 'Leave strengths as notes on their blocks';

const mockUpdateSettings = vi.fn();

/**
 * Set what the store holds.
 *
 * @param {boolean} strengthNotes Whether strength notes are on.
 */
function setupMocks(strengthNotes = false) {
	useSelect.mockImplementation((selector) =>
		selector(() => ({
			getStrengthNotes: () => strengthNotes,
		}))
	);
	useDispatch.mockReturnValue({ updateSettings: mockUpdateSettings });
}

beforeEach(() => {
	vi.clearAllMocks();
	mockUpdateSettings.mockResolvedValue({});
});

describe('StrengthNotesSetting', () => {
	it('is unchecked by default', () => {
		setupMocks();
		render(<StrengthNotesSetting />);

		expect(screen.getByLabelText(LABEL)).not.toBeChecked();
	});

	it('saves the preference on when checked', async () => {
		const user = userEvent.setup();
		setupMocks();
		render(<StrengthNotesSetting />);

		await user.click(screen.getByLabelText(LABEL));

		expect(mockUpdateSettings).toHaveBeenCalledWith({
			strength_notes: true,
		});
		expect(screen.getByLabelText(LABEL)).toBeChecked();
	});

	it('saves the preference off when unchecked', async () => {
		const user = userEvent.setup();
		setupMocks(true);
		render(<StrengthNotesSetting />);

		await user.click(screen.getByLabelText(LABEL));

		expect(mockUpdateSettings).toHaveBeenCalledWith({
			strength_notes: false,
		});
	});

	it('goes back to the saved value when saving fails', async () => {
		const user = userEvent.setup();
		setupMocks();
		mockUpdateSettings.mockRejectedValue(new Error('Forbidden'));
		render(<StrengthNotesSetting />);

		await user.click(screen.getByLabelText(LABEL));

		await waitFor(() =>
			expect(screen.getByLabelText(LABEL)).not.toBeChecked()
		);
	});

	it('keeps the latest choice when an earlier save fails', async () => {
		const user = userEvent.setup();
		setupMocks();
		let rejectFirst;
		let resolveLast;
		mockUpdateSettings
			.mockImplementationOnce(
				() =>
					new Promise((resolve, reject) => {
						rejectFirst = reject;
					})
			)
			.mockImplementationOnce(() => Promise.resolve())
			.mockImplementationOnce(
				() =>
					new Promise((resolve) => {
						resolveLast = resolve;
					})
			);
		render(<StrengthNotesSetting />);
		const checkbox = screen.getByLabelText(LABEL);

		// Check, uncheck and check again before the first save fails.
		await user.click(checkbox);
		await user.click(checkbox);
		await user.click(checkbox);
		rejectFirst(new Error('Forbidden'));
		await waitFor(() =>
			expect(mockUpdateSettings).toHaveBeenCalledTimes(3)
		);
		await new Promise((resolve) => setTimeout(resolve, 0));

		expect(screen.getByLabelText(LABEL)).toBeChecked();

		resolveLast({});
		await waitFor(() => expect(screen.getByLabelText(LABEL)).toBeChecked());
	});
});
