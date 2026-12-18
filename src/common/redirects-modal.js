/**
 * The "Redirects needed" modal: old and new URLs, paged, with what to do next.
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
import { csvUrl, fetchPairs } from './api';
import config from './config';
import contract from './contract.json';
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
 * "Showing 1–20 of 45".
 *
 * @param {Object} data A page of pairs.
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
 * What the modal says above the pairs, by what handles their redirects.
 *
 * @param {boolean}     served   Whether the server serves the type.
 * @param {Object|null} provider The redirect plugin detected.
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
				'Nothing on this site redirects these old URLs to their new pages yet.',
				'kiln-hierarchy-guard'
			);
}

/**
 * One page of a change's pairs, loaded when the page asked for changes,
 * with the range said when there are several pages.
 *
 * @param {Object} source The change.
 * @param {number} page   The page asked for.
 * @return {{data: Object|null, loading: boolean, error: string, setError: function(string): void}} The page, whether it loads, and its error.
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
				if ( result.pages > 1 ) {
					speak( rangeLabel( result ), 'polite' );
				}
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
 * "Copy as text": every pair of the change, to the clipboard, or into a
 * field to copy from where the clipboard can't be written.
 *
 * @param {Object}                 source   The change.
 * @param {function(string): void} setError Shows an error.
 * @return {{copy: Object, copyAll: function(): void, fallback: Object}} The copy's state, the action, and the field's ref.
 */
function useCopyAll( source, setError ) {
	const [ copy, setCopy ] = useState( { busy: false, done: '', text: '' } );
	const fallback = useRef();

	useEffect( () => {
		if ( copy.text ) {
			fallback.current?.focus();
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
		// The button stays focusable while busy, so a press then does nothing.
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
 * The pairs as a table, or that none needs a redirect.
 *
 * @param {Object}  props         Props.
 * @param {Object}  props.data    A page of pairs.
 * @param {boolean} props.loading Whether another page loads.
 * @return {Element} Table or sentence.
 */
function PairsTable( { data, loading } ) {
	if ( ! data.total ) {
		return (
			<p>
				{ __( 'No old URL needs a redirect.', 'kiln-hierarchy-guard' ) }
			</p>
		);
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
 * The pager, with the range shown. A button that the new page disables
 * would drop focus out of the modal, so focus moves to the other one.
 *
 * @param {Object}                 props         Props.
 * @param {Object}                 props.data    A page of pairs.
 * @param {number}                 props.page    The page asked for.
 * @param {boolean}                props.loading Whether a page loads.
 * @param {function(number): void} props.setPage Asks for a page.
 * @return {Element} Pager.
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
 * The link that opens the detected redirect plugin's own screen.
 *
 * @param {Object} props          Props.
 * @param {Object} props.provider The redirect plugin detected, with its `url`.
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
 * The modal's buttons: open the redirect plugin while the server doesn't
 * serve the type, copy, download, and set redirects up where the server
 * offers it (config.setupUrl, Notices::setup_url()).
 *
 * @param {Object}      props          Props.
 * @param {Object}      props.source   The change.
 * @param {Object}      props.data     A page of pairs.
 * @param {boolean}     props.served   Whether the server serves the type.
 * @param {Object|null} props.provider The redirect plugin detected.
 * @param {Object}      props.copy     The copy's state.
 * @param {() => void}  props.copyAll  Copies every pair.
 * @return {Element} Buttons.
 */
function Actions( { source, data, served, provider, copy, copyAll } ) {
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
						// Not disabled: a disabled button would drop the keyboard out of the modal while it copies.
						aria-disabled={ copy.busy || undefined }
					>
						{ copy.done ||
							__( 'Copy as text', 'kiln-hierarchy-guard' ) }
					</Button>
					<Button
						variant="secondary"
						href={ csvUrl(
							source,
							provider ? provider.csv : contract.CSV_GENERIC
						) }
						download
					>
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
 * What the modal shows once a page of pairs is loaded.
 *
 * @param {Object}                 props          Props.
 * @param {Object}                 props.source   The change.
 * @param {Object}                 props.data     A page of pairs.
 * @param {number}                 props.page     The page asked for.
 * @param {boolean}                props.loading  Whether a page loads.
 * @param {function(number): void} props.setPage  Asks for a page.
 * @param {boolean}                props.served   Whether the server serves the type.
 * @param {Object|null}            props.provider The redirect plugin detected.
 * @param {boolean}                props.editor   Whether the block editor shows it.
 * @param {Object}                 props.copying  From useCopyAll().
 * @return {Element} Body.
 */
function ModalBody( {
	source,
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
	return (
		<>
			{ data.total > 0 && <p>{ introSentence( served, provider ) }</p> }
			<PairsTable data={ data } loading={ loading } />
			{ data.unresolved.map( ( row ) => (
				<p key={ row.old } className="description">
					{ unresolvedSentence( row, editor ) }
				</p>
			) ) }
			{ data.pages > 1 && (
				<Pager
					data={ data }
					page={ page }
					loading={ loading }
					setPage={ setPage }
				/>
			) }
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
			<Actions
				source={ source }
				data={ data }
				served={ served }
				provider={ provider }
				copy={ copy }
				copyAll={ copyAll }
			/>
			{ shownImportNotes( data, provider ).map( ( note ) => (
				<p key={ note } className="description">
					{ note }
				</p>
			) ) }
		</>
	);
}

/**
 * The modal.
 *
 * @param {Object}     props           Props.
 * @param {Object}     props.source    The change: { change }.
 * @param {Object}     props.redirects The page's redirects from the REST route: `served` and `provider`; the type's by default.
 * @param {boolean}    props.editor    Whether the block editor shows it, which says "trash" in lower case.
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

	// The spinner shows until the first page of pairs or an error does.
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
					source={ source }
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
