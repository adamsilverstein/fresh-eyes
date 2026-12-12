/**
 * DismissalRuleOffer component.
 *
 * After the author dismisses several notes of the same kind, offers to
 * stop flagging it with a proposed house style rule. Nothing is saved
 * until they click Remember; Not now starts the count again.
 */
import { Notice } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { __, _n, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../store';
import RememberRule from './RememberRule';

/**
 * @return {Element|null} The offer, or null when there is none.
 */
export default function DismissalRuleOffer() {
	const offer = useSelect((select) => select(STORE_NAME).getRuleOffer(), []);
	const { clearRuleOffer, markRuleOfferSaved } = useDispatch(STORE_NAME);

	const kind = offer?.kind;

	if (!offer?.text || !kind) {
		return null;
	}

	return (
		<Notice
			className="ai-feedback-dismissal-offer"
			status="info"
			isDismissible={false}
			// Notice would otherwise render its children to a string to
			// announce them, and the rule field inside can't render that way.
			spokenMessage={sprintf(
				/* translators: %s: what the dismissed notes flag, for example "passive voice". */
				__('Fresh Eyes can stop flagging %s.', 'fresh-eyes'),
				kind
			)}
		>
			<p className="ai-feedback-dismissal-offer-title">
				<strong>{__('Stop flagging this?', 'fresh-eyes')}</strong>
			</p>
			<p className="ai-feedback-dismissal-offer-reason">
				{sprintf(
					/* translators: 1: number of notes, 2: what the notes flag, for example "passive voice". */
					_n(
						'You dismissed %1$d note about “%2$s”.',
						'You dismissed %1$d notes about “%2$s”.',
						offer.count,
						'fresh-eyes'
					),
					offer.count,
					kind
				)}
			</p>
			<RememberRule
				// A new offer, or one after a save, starts with its own text.
				key={`${kind}:${offer.round || 0}`}
				kind={kind}
				proposal={{ text: offer.text, status: '' }}
				label={__('Rule for future reviews', 'fresh-eyes')}
				help={__(
					'Saved as a house style rule. You can edit it first.',
					'fresh-eyes'
				)}
				onSaved={markRuleOfferSaved}
				onDismiss={clearRuleOffer}
			/>
		</Notice>
	);
}
