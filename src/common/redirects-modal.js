/**
 * Modal that lists a change's redirects.
 */
import { speak } from '@wordpress/a11y';
import {
	Button,
	ExternalLink,
	Modal,
	Notice,
	Spinner,
} from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _x, sprintf } from '@wordpress/i18n';
import { fetchPairs } from './api';
import config from './config';
import { loadingText, useSpokenLoading, waiting } from './loading';
import {
	copiedSentence,
	csvLabel,
	formatCount,
	pairsText,
	shownImportNotes,
	unresolvedSentence,
} from './copy';
import Url from './url';

const PER_PAGE = 20;

/**
 * Returns the displayed range, such as "Showing 1–20 of 45".
 *
 * @param {Object} data Page of redirects.
 * @return {string} Range.
 */
function rangeLabel( data ) {
	const first = ( data.page - 1 ) * PER_PAGE + 1;
	return sprintf(
		/* translators: 1: first pair shown, 2: last pair shown, 3: pairs in all. */
		__( 'Showing %1$s–%2$s of %3$s', 'kiln-hierarchy-guard' ),
		formatCount( first ),
		formatCount( first + data.pairs.length - 1 ),
		formatCount( data.total, data.capped )
	);
}

/**
 * Returns the text above the table.
 *
 * @param {boolean}     served   Whether old URLs are redirected.
 * @param {Object|null} provider Detected redirect plugin.
 * @return {string} Sentence.
 */
function introSentence( served, provider ) {
	if ( served ) {
		return __(
			'These old URLs redirect to their new pages.',
			'kiln-hierarchy-guard'
		);
	}
	if ( provider && provider.name ) {
		return sprintf(
			/* translators: %s: name of the redirect plugin. */
			__( 'Add these in %s.', 'kiln-hierarchy-guard' ),
			provider.name
		);
	}
	return provider
		? __( 'Add these in your redirect plugin.', 'kiln-hierarchy-guard' )
		: __(
				'No redirect plugin was found, so these old URLs may not redirect yet.',
				'kiln-hierarchy-guard'
			);
}

/**
 * Returns the text that is displayed when there are no redirects.
 *
 * @return {string} Sentence.
 */
function emptyText() {
	return __( 'No old URL needs a redirect.', 'kiln-hierarchy-guard' );
}

/**
 * Returns the text that is displayed while a background job moves subpages.
 *
 * @return {string} Text.
 */
function movingText() {
	return (
		__( 'Subpages are still being moved.', 'kiln-hierarchy-guard' ) +
		' ' +
		/* translators: "that" is moving the subpages. */
		__( 'Open this list again when that is done.', 'kiln-hierarchy-guard' )
	);
}

/**
 * Loads a page of redirects, and announces the displayed range to screen
 * readers.
 *
 * @param {Object} source Object with the change ID.
 * @param {number} page   Page number.
 * @return {{data: Object|null, loading: boolean, error: string, setError: function(string): void}} The page of redirects and its loading state.
 */
function usePairsPage( source, page ) {
	const [ data, setData ] = useState( null );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		let live = true;
		setLoading( true );
		setError( '' );
		fetchPairs( source, page, PER_PAGE )
			.then( ( result ) => {
				if ( ! live ) {
					return;
				}
				setData( result );
				setLoading( false );
				const range =
					result.total > 0 ? rangeLabel( result ) : emptyText();
				speak(
					result.moving ? movingText() + ' ' + range : range,
					'polite'
				);
			} )
			.catch( ( failure ) => {
				if ( ! live ) {
					return;
				}
				setLoading( false );
				setError(
					failure.message ||
						__(
							'The redirects couldn’t be loaded.',
							'kiln-hierarchy-guard'
						)
				);
			} );
		return () => {
			live = false;
		};
	}, [ source, page ] );

	return { data, loading, error, setError };
}

/**
 * Copies all redirects to the clipboard, or displays them in a text field when
 * the clipboard isn't available.
 *
 * @param {Object}                 source   Object with the change ID.
 * @param {function(string): void} setError Displays an error.
 * @return {{copy: Object, copyAll: function(): void, fallback: Object}} The state, the copy function and the ref of the text field.
 */
function useCopyAll( source, setError ) {
	const [ copy, setCopy ] = useState( { busy: false, done: '', text: '' } );
	const fallback = useRef();

	useEffect( () => {
		if ( copy.text ) {
			fallback.current?.focus();
			// The footer would cover part of the field.
			fallback.current?.scrollIntoView();
		}
	}, [ copy.text ] );

	const copied = ( done ) => {
		setCopy( { busy: false, done, text: '' } );
		speak( done, 'polite' );
		window.setTimeout(
			() => setCopy( ( state ) => ( { ...state, done: '' } ) ),
			3000
		);
	};

	const copyAll = () => {
		// The button isn't disabled while copying, so ignore clicks.
		if ( copy.busy ) {
			return;
		}
		setCopy( { busy: true, done: '', text: '' } );
		fetchPairs( source, 1, config.cap )
			.then( ( all ) => {
				const lines = pairsText( all.pairs );
				const manual = () => {
					setCopy( { busy: false, done: '', text: lines } );
					speak(
						__(
							'Select the text and copy it.',
							'kiln-hierarchy-guard'
						),
						'polite'
					);
				};
				if (
					! window.navigator.clipboard ||
					! window.isSecureContext
				) {
					manual();
					return;
				}
				window.navigator.clipboard
					.writeText( lines )
					.then( () =>
						copied( copiedSentence( all.pairs.length, all.capped ) )
					)
					.catch( manual );
			} )
			.catch( () => {
				setCopy( { busy: false, done: '', text: '' } );
				setError(
					__( 'The list couldn’t be copied.', 'kiln-hierarchy-guard' )
				);
			} );
	};

	return { copy, copyAll, fallback };
}

/**
 * Table of redirects.
 *
 * @param {Object}  props         Props.
 * @param {Object}  props.data    Page of redirects.
 * @param {boolean} props.loading Whether another page is loading.
 * @return {Element} Table or message.
 */
function PairsTable( { data, loading } ) {
	if ( ! data.total ) {
		return <p>{ emptyText() }</p>;
	}
	return (
		<table
			className="widefat striped kiln-hierarchy-guard-pairs"
			aria-busy={ loading }
		>
			<caption className="screen-reader-text">
				{ __( 'Old URLs and their new URLs', 'kiln-hierarchy-guard' ) }
			</caption>
			<thead>
				<tr>
					<th scope="col">
						{ __( 'Old URL', 'kiln-hierarchy-guard' ) }
					</th>
					<th scope="col">
						{ __( 'New URL', 'kiln-hierarchy-guard' ) }
					</th>
				</tr>
			</thead>
			<tbody>
				{ data.pairs.map( ( pair ) => (
					<tr key={ pair.old }>
						<td>
							<Url value={ pair.old } />
						</td>
						<td>
							<Url value={ pair.new } />
						</td>
					</tr>
				) ) }
			</tbody>
		</table>
	);
}

/**
 * Pagination. Moves the focus to the other button when the pressed one becomes
 * disabled, so that the focus stays in the modal.
 *
 * @param {Object}                 props         Props.
 * @param {Object}                 props.data    Page of redirects.
 * @param {number}                 props.page    Requested page number.
 * @param {boolean}                props.loading Whether a page is loading.
 * @param {function(number): void} props.setPage Sets the page number.
 * @return {Element} Pagination.
 */
function Pager( { data, page, loading, setPage } ) {
	const previous = useRef();
	const next = useRef();
	const pressed = useRef( '' );

	useEffect( () => {
		if ( loading || ! pressed.current ) {
			return;
		}
		if ( 'next' === pressed.current && data.page >= data.pages ) {
			previous.current?.focus();
		} else if ( 'previous' === pressed.current && data.page <= 1 ) {
			next.current?.focus();
		}
		pressed.current = '';
	}, [ data, loading ] );

	const turn = ( direction ) => {
		if ( loading ) {
			return;
		}
		pressed.current = direction;
		setPage( data.page + ( 'next' === direction ? 1 : -1 ) );
	};

	return (
		<div className="kiln-hierarchy-guard-modal__pager">
			<span>{ rangeLabel( data ) }</span>
			<Button
				ref={ previous }
				variant="secondary"
				size="compact"
				disabled={ data.page <= 1 }
				isBusy={ loading && page < data.page }
				onClick={ () => turn( 'previous' ) }
			>
				{ __( 'Previous', 'kiln-hierarchy-guard' ) }
			</Button>
			<Button
				ref={ next }
				variant="secondary"
				size="compact"
				disabled={ data.page >= data.pages }
				isBusy={ loading && page > data.page }
				onClick={ () => turn( 'next' ) }
			>
				{ __( 'Next', 'kiln-hierarchy-guard' ) }
			</Button>
		</div>
	);
}

/**
 * Link to the redirect plugin's screen.
 *
 * @param {Object} props          Props.
 * @param {Object} props.provider Detected redirect plugin.
 * @return {Element} Link.
 */
function OpenPlugin( { provider } ) {
	return (
		<ExternalLink href={ provider.url }>
			{ provider.name
				? sprintf(
						/* translators: %s: name of the redirect plugin. */
						__( 'Open %s', 'kiln-hierarchy-guard' ),
						provider.name
					)
				: __( 'Open the redirect plugin', 'kiln-hierarchy-guard' ) }
		</ExternalLink>
	);
}

/**
 * Buttons of the modal.
 *
 * @param {Object}      props          Props.
 * @param {Object}      props.data     Page of redirects.
 * @param {boolean}     props.served   Whether old URLs are redirected.
 * @param {Object|null} props.provider Detected redirect plugin.
 * @param {Object}      props.copy     State from useCopyAll().
 * @param {() => void}  props.copyAll  Copies all redirects.
 * @return {Element} Buttons.
 */
function Actions( { data, served, provider, copy, copyAll } ) {
	const opens = ! served && !! provider && !! provider.url;
	return (
		<div className="kiln-hierarchy-guard-modal__actions">
			{ opens && <OpenPlugin provider={ provider } /> }
			{ data.total > 0 && (
				<>
					<Button
						variant="tertiary"
						onClick={ copyAll }
						isBusy={ copy.busy }
						// A disabled button would lose the focus.
						aria-disabled={ copy.busy || undefined }
					>
						{ copy.done ||
							__( 'Copy as text', 'kiln-hierarchy-guard' ) }
					</Button>
					<Button variant="secondary" href={ data.csv } download>
						{ csvLabel( provider ) }
					</Button>
				</>
			) }
			{ config.setupUrl && (
				<Button variant="primary" href={ config.setupUrl }>
					{ __( 'Set up redirects', 'kiln-hierarchy-guard' ) }
				</Button>
			) }
		</div>
	);
}

/**
 * Content of the modal after the redirects are loaded.
 *
 * @param {Object}                 props          Props.
 * @param {Object}                 props.data     Page of redirects.
 * @param {number}                 props.page     Requested page number.
 * @param {boolean}                props.loading  Whether a page is loading.
 * @param {function(number): void} props.setPage  Sets the page number.
 * @param {boolean}                props.served   Whether old URLs are redirected.
 * @param {Object|null}            props.provider Detected redirect plugin.
 * @param {boolean}                props.editor   Whether the modal is opened in the block editor.
 * @param {Object}                 props.copying  Result of useCopyAll().
 * @return {Element} Content.
 */
function ModalBody( {
	data,
	page,
	loading,
	setPage,
	served,
	provider,
	editor,
	copying,
} ) {
	const { copy, copyAll, fallback } = copying;
	const footer = useRef();

	// Display each page of redirects from its first row.
	useEffect( () => {
		const content = footer.current.closest( '[role="document"]' );
		if ( content ) {
			content.scrollTop = 0;
		}
	}, [ data.page ] );

	return (
		<>
			{ data.moving && <p>{ movingText() }</p> }
			{ data.total > 0 && <p>{ introSentence( served, provider ) }</p> }
			{ data.notice?.back && <p>{ data.notice.back }</p> }
			<PairsTable data={ data } loading={ loading } />
			{ data.unresolved.map( ( row ) => (
				<p key={ row.old } className="description">
					{ unresolvedSentence( row, editor ) }
				</p>
			) ) }
			{ copy.text && (
				<textarea
					ref={ fallback }
					className="large-text code"
					rows={ 6 }
					readOnly
					value={ copy.text }
					aria-label={ __(
						'Redirects as text',
						'kiln-hierarchy-guard'
					) }
					onFocus={ ( event ) => event.target.select() }
				/>
			) }
			<div ref={ footer } className="kiln-hierarchy-guard-modal__footer">
				{ data.pages > 1 && (
					<Pager
						data={ data }
						page={ page }
						loading={ loading }
						setPage={ setPage }
					/>
				) }
				{ shownImportNotes( data, provider ).map( ( note ) => (
					<p key={ note } className="description">
						{ note }
					</p>
				) ) }
				<Actions
					data={ data }
					served={ served }
					provider={ provider }
					copy={ copy }
					copyAll={ copyAll }
				/>
			</div>
		</>
	);
}

/**
 * Modal that lists the redirects of a change.
 *
 * @param {Object}     props           Props.
 * @param {Object}     props.source    Object with the change ID.
 * @param {Object}     props.redirects Whether old URLs are redirected, and the detected redirect plugin.
 * @param {boolean}    props.editor    Whether the modal is opened in the block editor.
 * @param {() => void} props.onClose   Closes the modal.
 * @return {Element} Modal.
 */
export default function RedirectsModal( {
	source,
	redirects = { served: config.served, provider: config.provider },
	editor = false,
	onClose,
} ) {
	const [ page, setPage ] = useState( 1 );
	const { data, loading, error, setError } = usePairsPage( source, page );
	const copying = useCopyAll( source, setError );
	const served = Boolean( redirects.served );

	const spinning = waiting( loading, data, error );
	useSpokenLoading( spinning );

	return (
		<Modal
			title={
				served
					? _x( 'Redirects', 'modal title', 'kiln-hierarchy-guard' )
					: __( 'Redirects needed', 'kiln-hierarchy-guard' )
			}
			onRequestClose={ onClose }
			className="kiln-hierarchy-guard-modal"
			size="medium"
		>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ spinning && (
				<>
					<Spinner />
					<span className="screen-reader-text">
						{ loadingText() }
					</span>
				</>
			) }
			{ data && (
				<ModalBody
					data={ data }
					page={ page }
					loading={ loading }
					setPage={ setPage }
					served={ served }
					provider={ redirects.provider || null }
					editor={ editor }
					copying={ copying }
				/>
			) }
		</Modal>
	);
}
