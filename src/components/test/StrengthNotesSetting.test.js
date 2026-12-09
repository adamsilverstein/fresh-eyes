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
});
