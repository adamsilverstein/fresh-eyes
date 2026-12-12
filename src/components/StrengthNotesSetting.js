/**
 * Strength Notes Setting Component
 */
import { CheckboxControl } from '@wordpress/components';
import { useSelect, useDispatch } from '@wordpress/data';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { STORE_NAME } from '../store';

/**
 * The user's choice to have reviews leave what is working as notes on the
 * blocks, besides listing it in the sidebar.
 *
 * @return {Element} The setting.
 */
export default function StrengthNotesSetting() {
	const strengthNotes = useSelect(
		(select) => select(STORE_NAME).getStrengthNotes(),
		[]
	);

	const { updateSettings } = useDispatch(STORE_NAME);
	const [draft, setDraft] = useState(strengthNotes);
	// Saves can overlap; only the latest one may settle the checkbox.
	const latestRequest = useRef(0);
	const settledRequest = useRef(0);
	const saved = useRef(strengthNotes);
	saved.current = strengthNotes;

	useEffect(() => {
		if (settledRequest.current === latestRequest.current) {
			setDraft(strengthNotes);
		}
	}, [strengthNotes]);

	const handleChange = (checked) => {
		const request = ++latestRequest.current;
		setDraft(checked);
		// Go back to the saved value if saving fails; the store surfaces
		// the error notice.
		Promise.resolve(updateSettings({ strength_notes: checked })).then(
			() => {
				if (request === latestRequest.current) {
					settledRequest.current = request;
					setDraft(checked);
				}
			},
			() => {
				if (request === latestRequest.current) {
					settledRequest.current = request;
					setDraft(saved.current);
				}
			}
		);
	};

	return (
		<fieldset className="ai-feedback-focus-areas ai-feedback-strength-notes">
			<legend>{__('Encouragement', 'fresh-eyes')}</legend>
			<CheckboxControl
				label={__(
					'Leave strengths as notes on their blocks',
					'fresh-eyes'
				)}
				checked={draft}
				onChange={handleChange}
				help={__(
					'Adds a Strength note to blocks that work well. These notes are not feedback: they never count toward progress. The next review of the post, by anyone and even with this off, deletes them unless someone replied.',
					'fresh-eyes'
				)}
			/>
		</fieldset>
	);
}
