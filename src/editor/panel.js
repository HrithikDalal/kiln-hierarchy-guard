/**
 * The Hierarchy plugin for the block editor: a warning in the document
 * sidebar's status area before a save changes subpage URLs, a notice with that change's redirects
 * after it did, and a panel with what is above and below the page.
 */
import { BaseControl, Notice, Spinner } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import {
	PluginDocumentSettingPanel,
	PluginPostStatusInfo,
	store as editorStore,
} from '@wordpress/editor';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';
import { fetchHierarchy, fetchPairs } from '../common/api';
import {
	afterSave,
	failureNotice,
	loadSequence,
	noticeActions,
} from '../common/change-notice';
import config from '../common/config';
import { countsLine, subpagesLabel, viewAllLabel } from '../common/copy';
import { loadingText, useSpokenLoading, waiting } from '../common/loading';
import { needsHierarchy, saveStep } from './state';
import { warningOf } from './warning';
import RedirectsModal from '../common/redirects-modal';

const PANEL = 'kiln-hierarchy-guard/kiln-hierarchy-guard';
const NOTICE = 'kiln-hierarchy-guard-urls-changed';

/**
 * A title linked to its editor when the user may edit it.
 *
 * @param {Object} props      Props.
 * @param {Object} props.item Post reference from the REST route.
 * @return {Element} Link or text.
 */
function Title( { item } ) {
	return item.edit_link ? (
		<a href={ item.edit_link }>{ item.title }</a>
	) : (
		<span>{ item.title }</span>
	);
}

/**
 * A section heading with core's label styling.
 *
 * @param {Object}  props          Props.
 * @param {Element} props.children Text.
 * @return {Element} Heading.
 */
function Heading( { children } ) {
	return (
		<BaseControl.VisualLabel
			as="h3"
			className="kiln-hierarchy-guard-panel__heading"
		>
			{ children }
		</BaseControl.VisualLabel>
	);
}

/**
 * What the panel shows once the hierarchy is loaded.
 *
 * @param {Object} props      Props.
 * @param {Object} props.data Hierarchy from the REST route.
 * @return {Element} Sections.
 */
function Overview( { data } ) {
	return (
		<div className="kiln-hierarchy-guard-panel__body">
			{ data.ancestors.length > 1 && (
				<div className="kiln-hierarchy-guard-panel__section">
					<Heading>
						{ __( 'Parent pages', 'kiln-hierarchy-guard' ) }
					</Heading>
					<p>
						{ data.ancestors.map( ( item, index ) => (
							<span key={ item.id }>
								{ index > 0 && (
									<span aria-hidden="true"> › </span>
								) }
								<Title item={ item } />
							</span>
						) ) }
					</p>
				</div>
			) }

			<div className="kiln-hierarchy-guard-panel__section">
				<Heading>{ __( 'Subpages', 'kiln-hierarchy-guard' ) }</Heading>
				{ 0 === data.children_total ? (
					<p>{ __( 'No subpages.', 'kiln-hierarchy-guard' ) }</p>
				) : (
					<>
						<p className="description">{ countsLine( data ) }</p>
						<ul className="kiln-hierarchy-guard-panel__list">
							{ data.children.map( ( child ) => (
								<li key={ child.id }>
									<Title item={ child } />
									{ 'publish' !== child.status && (
										<>
											<span aria-hidden="true">
												{ ' — ' }
											</span>
											{ child.status_label }
										</>
									) }
									{ child.children_count > 0 && (
										<>
											<span aria-hidden="true">
												{ ' · ' }
											</span>
											{ subpagesLabel(
												child.children_count,
												child.children_capped
											) }
										</>
									) }
								</li>
							) ) }
						</ul>
						{ data.show_all && (
							<p>
								<a href={ data.list_url }>
									{ viewAllLabel(
										data.descendants.count,
										data.descendants.capped
									) }
								</a>
							</p>
						) }
					</>
				) }
			</div>

			{ data.trash_note && (
				<p className="kiln-hierarchy-guard-panel__note">
					{ data.trash_note }{ ' ' }
					{ config.policyUrl && (
						<a href={ config.policyUrl }>
							{ __(
								'Change this in Settings',
								'kiln-hierarchy-guard'
							) }
						</a>
					) }
				</p>
			) }
		</div>
	);
}

/**
 * What the plugin reads from the editor: the page, whether its slug or
 * parent differs from the saved one, the save's state and the panel's.
 *
 * @return {Object} The editor's state.
 */
function useEditedPost() {
	return useSelect( ( select ) => {
		const editor = select( editorStore );
		return {
			postId: editor.getCurrentPostId(),
			postType: editor.getCurrentPostType(),
			status: editor.getCurrentPostAttribute( 'status' ),
			urlEdited:
				editor.getEditedPostAttribute( 'slug' ) !==
					editor.getCurrentPostAttribute( 'slug' ) ||
				( editor.getEditedPostAttribute( 'parent' ) || 0 ) !==
					( editor.getCurrentPostAttribute( 'parent' ) || 0 ),
			saving: editor.isSavingPost(),
			autosaving: editor.isAutosavingPost(),
			saved: editor.didPostSaveRequestSucceed(),
			opened: editor.isEditorPanelOpened( PANEL ),
		};
	}, [] );
}

/**
 * The page's hierarchy from the REST route, loaded once something needs it
 * and again when the page's saved status changes, as its answers (whether
 * its URL changes, its trash note) follow the status.
 *
 * @param {number}  postId Post ID.
 * @param {boolean} needed Whether something shows the data.
 * @param {string}  status The page's saved status.
 * @return {{data: Object|null, error: string, load: function(boolean=): Promise, baseline: Object}} The hierarchy, its error, a loader, and the page's latest change as first loaded.
 */
function useHierarchy( postId, needed, status ) {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const requested = useRef( false );
	const loadedStatus = useRef( status );
	// The page's latest change as first loaded: a save's change is the one after it.
	const baseline = useRef( undefined );
	const loads = useRef( null );
	if ( null === loads.current ) {
		loads.current = loadSequence();
	}

	// Resolves to the hierarchy, null when it couldn't be loaded, or undefined
	// when the caller no longer waits for it. Only the latest load's answer
	// is shown, as an earlier one may be from before a later save; a load
	// after a save answers that save until a later save's load starts. When
	// the load on screen fails, the next trigger asks again, whichever load
	// it superseded.
	const load = useCallback(
		( afterSaving = false ) => {
			const ticket = loads.current.start( afterSaving );
			return fetchHierarchy( postId )
				.then( ( result ) => {
					if ( ticket.shows() ) {
						setData( result );
						setError( '' );
						if ( undefined === baseline.current ) {
							baseline.current = result.latest_change || null;
						}
					}
					return ticket.answers() ? result : undefined;
				} )
				.catch( ( failure ) => {
					if ( ticket.shows() ) {
						requested.current = false;
						setError(
							failure.message ||
								__(
									'The hierarchy couldn’t be loaded.',
									'kiln-hierarchy-guard'
								)
						);
					}
					return ticket.answers() ? null : undefined;
				} );
		},
		[ postId ]
	);

	useEffect( () => {
		if ( needed && ! requested.current ) {
			requested.current = true;
			loadedStatus.current = status;
			load();
		}
	}, [ needed, status, load ] );

	useEffect( () => {
		if ( requested.current && status !== loadedStatus.current ) {
			loadedStatus.current = status;
			load();
		}
	}, [ status, load ] );

	return { data, error, load, baseline };
}

/**
 * Raises a notice of a change's redirects: the server's
 * (Notices::change_notice()), which comes with the first page of its pairs,
 * or failureNotice() when they couldn't be loaded.
 *
 * @param {Object}                                                     notice       The notice: status, sentence, view label, setup.
 * @param {(status: string, content: string, options: Object) => void} createNotice The notices store's action.
 * @param {(() => void)|null}                                          view         Opens the change's redirects, or null when the change isn't known.
 */
function changeNoticeOf( notice, createNotice, view ) {
	createNotice( notice.status, notice.sentence, {
		id: NOTICE,
		isDismissible: true,
		actions: noticeActions( notice, view ),
	} );
}

/**
 * After a save that edited the slug or parent: the hierarchy is reloaded,
 * and the change it recorded, if any, is announced with its redirects.
 *
 * @param {Object}                                                   args            Arguments.
 * @param {boolean}                                                  args.saving     Whether a save is running.
 * @param {boolean}                                                  args.autosaving Whether it is an autosave.
 * @param {boolean}                                                  args.saved      Whether the last save succeeded.
 * @param {boolean}                                                  args.urlEdited  Whether the slug or parent differs from the saved one.
 * @param {(afterSaving: boolean) => Promise<Object|null|undefined>} args.load       Loads the hierarchy.
 * @param {Object}                                                   args.baseline   The page's latest change as known.
 * @param {(modal: Object|null) => void}                             args.setModal   Opens the redirects modal.
 */
function useSaveNotice( {
	saving,
	autosaving,
	saved,
	urlEdited,
	load,
	baseline,
	setModal,
} ) {
	const { createNotice, removeNotice } = useDispatch( noticesStore );
	const savingUrl = useRef( false );

	useEffect( () => {
		const step = saveStep( savingUrl.current, {
			saving,
			autosaving,
			saved,
			urlEdited,
		} );
		savingUrl.current = step.marked;
		if ( ! step.announce ) {
			return;
		}
		// Without a baseline, any latest change on the page is new to this session.
		const before = baseline.current;
		load( true ).then( ( result ) => {
			const next = afterSave( before, result );
			if ( 'failed' === next.action ) {
				// Which change the save made is not known, so there is nothing to view.
				changeNoticeOf( failureNotice(), createNotice, null );
				return;
			}
			// A later load answers instead, or the notice on screen still holds.
			if ( 'announce' !== next.action ) {
				return;
			}
			const change = next.change;
			baseline.current = change;
			// The earlier notice's change is gone now.
			removeNotice( NOTICE );
			const current = () => change === baseline.current;
			const source = { change };
			const view = () =>
				setModal( { source, redirects: result.redirects } );
			fetchPairs( source, 1, 1 )
				.then( ( pairs ) => {
					if ( current() && pairs.notice ) {
						changeNoticeOf( pairs.notice, createNotice, view );
					}
				} )
				.catch(
					() =>
						current() &&
						changeNoticeOf( failureNotice(), createNotice, view )
				);
		} );
	}, [
		saving,
		autosaving,
		saved,
		urlEdited,
		load,
		baseline,
		setModal,
		createNotice,
		removeNotice,
	] );
}

/**
 * The warning in the document sidebar's status area before a save that
 * changes the URLs of a page with subpages: the server says whether it does.
 *
 * @param {Object}      props           Props.
 * @param {Object|null} props.data      The hierarchy, or null.
 * @param {boolean}     props.urlEdited Whether the slug or parent differs from the saved one.
 * @return {Element|null} Warning.
 */
function SaveWarning( { data, urlEdited } ) {
	const text = warningOf( data, urlEdited );
	if ( ! text ) {
		return null;
	}
	return (
		<PluginPostStatusInfo className="kiln-hierarchy-guard-save-warning">
			<Notice status="warning" isDismissible={ false }>
				{ text }
			</Notice>
		</PluginPostStatusInfo>
	);
}

/**
 * The panel's content: the error, the spinner until the hierarchy loads,
 * then what is above and below the page. Core renders it only while the
 * panel is on screen, so the spinner is said only then.
 *
 * @param {Object}      props       Props.
 * @param {Object|null} props.data  The hierarchy, or null.
 * @param {string}      props.error Why it couldn't be loaded, or ''.
 * @return {Element} Content.
 */
function PanelBody( { data, error } ) {
	const spinning = waiting( true, data, error );
	useSpokenLoading( spinning );
	let body = null;
	if ( data ) {
		body = <Overview data={ data } />;
	} else if ( spinning ) {
		body = (
			<>
				<Spinner />
				<span className="screen-reader-text">{ loadingText() }</span>
			</>
		);
	}
	return (
		<>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ body }
		</>
	);
}

/**
 * The plugin.
 *
 * @return {Element|null} Its parts, or null for unsupported types.
 */
export default function HierarchyPlugin() {
	const edited = useEditedPost();
	const supported = config.postTypes.includes( edited.postType );
	// Load once something shows the data: the panel, or the warning before a save.
	const needed = needsHierarchy( supported, edited );
	const { data, error, load, baseline } = useHierarchy(
		edited.postId,
		needed,
		edited.status
	);
	const [ modal, setModal ] = useState( null );
	useSaveNotice( { ...edited, load, baseline, setModal } );

	if ( ! supported ) {
		return null;
	}
	return (
		<>
			<SaveWarning data={ data } urlEdited={ edited.urlEdited } />
			<PluginDocumentSettingPanel
				name="kiln-hierarchy-guard"
				title={ __( 'Hierarchy', 'kiln-hierarchy-guard' ) }
				className="kiln-hierarchy-guard-panel"
			>
				<PanelBody data={ data } error={ error } />
			</PluginDocumentSettingPanel>
			{ modal && (
				<RedirectsModal
					source={ modal.source }
					redirects={ modal.redirects }
					editor
					onClose={ () => setModal( null ) }
				/>
			) }
		</>
	);
}
