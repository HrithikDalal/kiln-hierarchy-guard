/**
 * The trash dialog: one sentence under the page's policy, and the other two
 * policies behind "Other options".
 */
import { speak } from '@wordpress/a11y';
import { Button, Modal, Notice, Spinner } from '@wordpress/components';
import {
	createInterpolateElement,
	useEffect,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { chevronDown, chevronUp } from '@wordpress/icons';
import { trashPreview } from '../common/api';
import config from '../common/config';
import { deniedSentence, dialogTitle, previewError } from '../common/copy';
import Url from '../common/url';
import {
	confirmButton,
	dialogSentence,
	exampleOf,
	openingPolicy,
	optionView,
	policyOptions,
	showsDenied,
	singlePage,
} from './trash-choice';

/**
 * An option's description, with any example URLs in code.
 *
 * @param {Object}      props        Props.
 * @param {string}      props.text   The description or its template.
 * @param {string}      props.policy Policy.
 * @param {Object|null} props.page   The only page with subpages, or null.
 * @return {Element} Description.
 */
function Description( { text, policy, page } ) {
	if ( ! page || ! page.example || ! text.includes( '<from />' ) ) {
		return text;
	}
	const urls = exampleOf( policy, page );
	return createInterpolateElement( text, {
		from: <Url value={ urls.from } />,
		to: <Url value={ urls.to } />,
	} );
}

/**
 * One policy, as a radio with its label and, when it has one, its description.
 *
 * @param {Object}                   props          Props.
 * @param {string}                   props.value    Policy.
 * @param {string}                   props.policy   The policy chosen.
 * @param {Object|null}              props.single   The only page with subpages, or null.
 * @param {boolean}                  props.busy     Whether the trash is on its way.
 * @param {(policy: string) => void} props.onChoose Chooses the policy.
 * @return {Element} Option.
 */
function Option( { value, policy, single, busy, onChoose } ) {
	const option = optionView( value, single, config.cap );
	return (
		<div className="kiln-hierarchy-guard-dialog__option">
			<input
				type="radio"
				id={ option.id }
				name="kiln-hierarchy-guard-policy"
				value={ value }
				checked={ policy === value }
				disabled={ option.unavailable || busy }
				aria-describedby={ option.describedBy }
				onChange={ () => onChoose( value ) }
			/>
			<label htmlFor={ option.id }>{ option.label }</label>
			{ option.describedBy && (
				<p id={ option.describedBy } className="description">
					<Description
						text={ option.description }
						policy={ value }
						page={ single }
					/>
				</p>
			) }
		</div>
	);
}

/**
 * "Change what happens to the subpages" and the policies it reveals.
 *
 * @param {Object}                   props          Props.
 * @param {string}                   props.policy   The policy chosen.
 * @param {Object|null}              props.single   The only page with subpages, or null.
 * @param {boolean}                  props.busy     Whether the trash is on its way.
 * @param {(policy: string) => void} props.onChoose Chooses a policy.
 * @return {Element} Options.
 */
function Options( { policy, single, busy, onChoose } ) {
	const [ expanded, setExpanded ] = useState( false );
	return (
		<>
			<Button
				variant="link"
				icon={ expanded ? chevronUp : chevronDown }
				iconPosition="right"
				aria-expanded={ expanded }
				aria-controls="kiln-hierarchy-guard-options"
				onClick={ () => setExpanded( ! expanded ) }
			>
				{ __(
					'Change what happens to the subpages',
					'kiln-hierarchy-guard'
				) }
			</Button>
			<fieldset
				id="kiln-hierarchy-guard-options"
				className="kiln-hierarchy-guard-dialog__options"
				hidden={ ! expanded }
			>
				<legend className="screen-reader-text">
					{ __(
						'What happens to the subpages',
						'kiln-hierarchy-guard'
					) }
				</legend>
				{ policyOptions().map( ( value ) => (
					<Option
						key={ value }
						value={ value }
						policy={ policy }
						single={ single }
						busy={ busy }
						onChoose={ onChoose }
					/>
				) ) }
			</fieldset>
		</>
	);
}

/**
 * While the subpages are checked, a spinner; when they couldn't be, what
 * continuing does.
 *
 * @param {Object}      props         Props.
 * @param {Object|null} props.preview The trash preview, or null.
 * @param {boolean}     props.failed  Whether the preview failed.
 * @param {string}      props.policy  The policy stated.
 * @param {boolean}     props.capped  Whether the row has more direct subpages than the cap.
 * @return {Element|null} Status.
 */
function Status( { preview, failed, policy, capped } ) {
	if ( failed ) {
		return (
			<Notice status="warning" isDismissible={ false }>
				{ previewError( policy, capped, config.cap ) }
			</Notice>
		);
	}
	return preview ? null : (
		<p className="kiln-hierarchy-guard-dialog__loading">
			<Spinner />
			{ __( 'Checking the subpages…', 'kiln-hierarchy-guard' ) }
		</p>
	);
}

/**
 * The preview of the pages the dialog opened with, asked for once.
 *
 * @param {number[]}                  ids      Selected pages with subpages.
 * @param {(preview: Object) => void} onArrive Called with the preview.
 * @param {() => void}                onGone   Called when no page has subpages any more.
 * @return {{preview: (Object|null), failed: boolean}} The preview and whether it failed.
 */
function usePreview( ids, onArrive, onGone ) {
	const [ preview, setPreview ] = useState( null );
	const [ failed, setFailed ] = useState( false );
	useEffect( () => {
		let live = true;
		trashPreview( ids )
			.then( ( result ) => {
				if ( ! live ) {
					return;
				}
				if ( ! result.pages.length ) {
					onGone();
					return;
				}
				onArrive( result );
				setPreview( result );
			} )
			.catch( () => {
				if ( live ) {
					setFailed( true );
				}
			} );
		return () => {
			live = false;
		};
		// The dialog asks once, for the pages it opened with.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );
	return { preview, failed };
}

/**
 * The dialog. It states one policy at a time and sends the one it states.
 *
 * @param {Object}                   props              Props.
 * @param {number[]}                 props.ids          Selected pages with subpages, every one.
 * @param {number}                   props.selected     Pages selected in all.
 * @param {number}                   props.withChildren Selected pages with subpages, counted on the screen.
 * @param {string}                   props.title        The row's title, for a single page.
 * @param {number}                   props.children     The row's direct subpages, for a single page, at most the cap.
 * @param {boolean}                  props.capped       Whether the row has more than the cap.
 * @param {string}                   props.policy       The policy stated until the preview arrives: one row's own, or the site's for several.
 * @param {() => void}               props.onCancel     Closes the dialog.
 * @param {(policy: string) => void} props.onConfirm    Trashes with the policy stated.
 * @return {Element} Modal.
 */
export default function TrashDialog( {
	ids,
	selected,
	withChildren,
	title,
	children,
	capped,
	policy: stated,
	onCancel,
	onConfirm,
} ) {
	const [ policy, setPolicy ] = useState( stated );
	const [ busy, setBusy ] = useState( false );
	const sentenceOf = ( preview, chosen ) =>
		dialogSentence( {
			preview,
			policy: chosen,
			selected,
			withChildren,
			title,
			children,
			capped,
		} );
	const confirm = ( chosen ) => {
		// The button stays focusable while busy, so a press then does nothing.
		if ( busy ) {
			return;
		}
		setBusy( true );
		onConfirm( chosen );
	};
	const { preview, failed } = usePreview(
		ids,
		( result ) => {
			const own = openingPolicy( result, selected );
			setPolicy( own );
			// Said once, when the preview arrives; each option reads its own description.
			speak(
				[
					sentenceOf( result, own ),
					showsDenied( result, own ) ? deniedSentence( own ) : '',
				]
					.filter( Boolean )
					.join( ' ' ),
				'polite'
			);
		},
		// The subpages are gone since the list loaded: nothing to ask.
		() => confirm( stated )
	);
	const sentence = sentenceOf( preview, policy );
	const denied = showsDenied( preview, policy );
	const closable = ! busy;

	return (
		<Modal
			title={ dialogTitle( selected ) }
			onRequestClose={ () => closable && onCancel() }
			isDismissible={ closable }
			shouldCloseOnEsc={ closable }
			shouldCloseOnClickOutside={ closable }
			className="kiln-hierarchy-guard-dialog"
			size="medium"
			aria={ { describedby: 'kiln-hierarchy-guard-trash-sentence' } }
		>
			<div id="kiln-hierarchy-guard-trash-sentence">
				{ sentence && <p>{ sentence }</p> }
				{ denied && <p>{ deniedSentence( policy ) }</p> }
			</div>
			<Status
				preview={ preview }
				failed={ failed }
				policy={ policy }
				capped={ capped }
			/>
			{ preview && (
				<Options
					policy={ policy }
					single={ singlePage( preview, selected ) }
					busy={ busy }
					onChoose={ setPolicy }
				/>
			) }
			<div className="kiln-hierarchy-guard-modal__actions">
				<Button
					variant="tertiary"
					onClick={ onCancel }
					disabled={ busy }
				>
					{ __( 'Cancel', 'kiln-hierarchy-guard' ) }
				</Button>
				<Button
					variant="primary"
					isDestructive
					{ ...confirmButton( preview, failed, busy ) }
					onClick={ () => confirm( policy ) }
				>
					{ __( 'Move to Trash', 'kiln-hierarchy-guard' ) }
				</Button>
			</div>
		</Modal>
	);
}
