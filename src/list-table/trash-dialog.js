/**
 * Dialog displayed before pages with subpages are trashed.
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
import {
	bulkFallbackSentence,
	deniedSentence,
	dialogTitle,
	previewError,
	specialSentence,
} from '../common/copy';
import Url from '../common/url';
import {
	confirmButton,
	dialogSentence,
	exampleOf,
	frontPlace,
	offersPolicies,
	openingPolicy,
	optionView,
	policyOptions,
	showsDenied,
	showsSpecial,
	singlePage,
} from './trash-choice';

/**
 * Description of an option, with example URLs in place of the placeholders.
 *
 * @param {Object}      props        Props.
 * @param {string}      props.text   Description.
 * @param {string}      props.policy Trash policy.
 * @param {Object|null} props.page   The only selected page, or null for several.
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
 * Radio button for a trash policy, with its label and description.
 *
 * @param {Object}                   props          Props.
 * @param {string}                   props.value    Trash policy.
 * @param {string}                   props.policy   Selected policy.
 * @param {Object|null}              props.single   The only selected page, or null for several.
 * @param {Object}                   props.preview  Trash preview.
 * @param {boolean}                  props.busy     Whether the pages are being trashed.
 * @param {(policy: string) => void} props.onChoose Selects the policy.
 * @return {Element} Option.
 */
function Option( { value, policy, single, preview, busy, onChoose } ) {
	const option = optionView(
		value,
		single,
		config.cap,
		frontPlace( preview, value )
	);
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
 * Toggle and list of trash policies.
 *
 * @param {Object}                   props          Props.
 * @param {string}                   props.policy   Selected policy.
 * @param {Object|null}              props.single   The only selected page, or null for several.
 * @param {Object}                   props.preview  Trash preview.
 * @param {boolean}                  props.busy     Whether the pages are being trashed.
 * @param {(policy: string) => void} props.onChoose Selects a policy.
 * @return {Element} Options.
 */
function Options( { policy, single, preview, busy, onChoose } ) {
	const [ expanded, setExpanded ] = useState( false );
	return (
		<>
			<Button
				variant="link"
				className="kiln-hierarchy-guard-dialog__toggle"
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
						preview={ preview }
						busy={ busy }
						onChoose={ onChoose }
					/>
				) ) }
			</fieldset>
		</>
	);
}

/**
 * Spinner while the subpages are being checked, or a warning when that failed.
 *
 * @param {Object}      props         Props.
 * @param {Object|null} props.preview Trash preview, or null.
 * @param {boolean}     props.failed  Whether the preview failed.
 * @param {string}      props.policy  Selected policy.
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
 * Loads the trash preview once.
 *
 * @param {number[]}                  ids      IDs of the selected pages with subpages.
 * @param {number[]}                  selected IDs of all selected pages.
 * @param {(preview: Object) => void} onArrive Receives the preview.
 * @param {() => void}                onGone   Called when none of the pages has a subpage that isn't selected.
 * @return {{preview: (Object|null), failed: boolean}} Preview, and whether it failed.
 */
function usePreview( ids, selected, onArrive, onGone ) {
	const [ preview, setPreview ] = useState( null );
	const [ failed, setFailed ] = useState( false );
	useEffect( () => {
		let live = true;
		trashPreview( ids, selected )
			.then( ( result ) => {
				if ( ! live ) {
					return;
				}
				if ( result.pages.length || result.total.count ) {
					onArrive( result );
					setPreview( result );
				}
				if ( ! result.total.count ) {
					onGone();
				}
			} )
			.catch( () => {
				if ( live ) {
					setFailed( true );
				}
			} );
		return () => {
			live = false;
		};
		// Load the preview only when the dialog opens.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );
	return { preview, failed };
}

/**
 * Trash dialog.
 *
 * @param {Object}                   props              Props.
 * @param {number[]}                 props.ids          IDs of the selected pages with subpages.
 * @param {number[]}                 props.selectedIds  IDs of all selected pages.
 * @param {number}                   props.selected     Number of selected pages.
 * @param {number}                   props.withChildren Number of selected pages with subpages.
 * @param {string}                   props.title        Page title, for a single page.
 * @param {number}                   props.children     Number of direct subpages up to the cap, for a single page.
 * @param {boolean}                  props.capped       Whether there are more direct subpages than the cap.
 * @param {boolean}                  props.front        Whether the front page is below the page, for a single page.
 * @param {string}                   props.policy       Policy that is selected until the preview is loaded.
 * @param {() => void}               props.onCancel     Closes the dialog.
 * @param {(policy: string) => void} props.onConfirm    Trashes the pages with the selected policy.
 * @return {Element} Dialog.
 */
export default function TrashDialog( {
	ids,
	selectedIds,
	selected,
	withChildren,
	title,
	children,
	capped,
	front,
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
			front,
		} );
	const confirm = ( chosen ) => {
		// The button isn't disabled while busy, so ignore clicks.
		if ( busy ) {
			return;
		}
		setBusy( true );
		onConfirm( chosen );
	};
	const notesOf = ( result, chosen ) =>
		[
			showsSpecial( result, chosen, selected ) && specialSentence(),
			showsDenied( result, chosen ) && deniedSentence( chosen ),
		].filter( Boolean );
	const { preview, failed } = usePreview(
		ids,
		selectedIds,
		( result ) => {
			const own = openingPolicy( result, selected );
			setPolicy( own );
			speak(
				[ sentenceOf( result, own ), ...notesOf( result, own ) ].join(
					' '
				),
				'polite'
			);
		},
		// Trash the pages without asking when all their subpages are selected too.
		() => confirm( stated )
	);
	const sentence = sentenceOf( preview, policy );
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
				{ notesOf( preview, policy ).map( ( note ) => (
					<p key={ note }>{ note }</p>
				) ) }
			</div>
			<Status
				preview={ preview }
				failed={ failed }
				policy={ policy }
				capped={ capped }
			/>
			{ offersPolicies() && preview && preview.total.count > 0 && (
				<Options
					policy={ policy }
					single={ singlePage( preview, selected ) }
					preview={ preview }
					busy={ busy }
					onChoose={ ( chosen ) => {
						setPolicy( chosen );
						// Screen readers already read the option's label and description.
						const notes = [
							! singlePage( preview, selected ) &&
								bulkFallbackSentence(
									preview,
									chosen,
									config.cap
								),
							...notesOf( preview, chosen ),
						].filter( Boolean );
						if ( notes.length ) {
							speak( notes.join( ' ' ), 'polite' );
						}
					} }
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
