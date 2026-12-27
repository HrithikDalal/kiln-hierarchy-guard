/**
 * Block editor plugin with the Hierarchy panel, the warning before a save
 * changes URLs, the notice after it, and the line about trashing the page.
 */
import { BaseControl, Notice, Spinner } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import {
	PluginDocumentSettingPanel,
	PluginPostStatusInfo,
	PluginPrePublishPanel,
	PostTrashCheck,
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
import { needsHierarchy, publishesWithoutSlug, saveStep } from './state';
import { warningOf } from './warning';
import RedirectsModal from '../common/redirects-modal';

const PANEL = 'kiln-hierarchy-guard/kiln-hierarchy-guard';
const NOTICE = 'kiln-hierarchy-guard-urls-changed';

/**
 * Page title, linked to the editor if the user can edit the page.
 *
 * @param {Object} props      Props.
 * @param {Object} props.item Page from the REST route.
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
 * Section heading.
 *
 * @param {Object}  props          Props.
 * @param {Element} props.children Heading text.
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
 * Parent pages and subpages.
 *
 * @param {Object} props      Props.
 * @param {Object} props.data Hierarchy from the REST route.
 * @return {Element} Panel sections.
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
 * Returns the data that the plugin needs from the editor store.
 *
 * @return {Object} Editor data.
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
					( editor.getCurrentPostAttribute( 'parent' ) || 0 ) ||
				publishesWithoutSlug( editor ),
			saving: editor.isSavingPost(),
			autosaving: editor.isAutosavingPost(),
			saved: editor.didPostSaveRequestSucceed(),
			opened: editor.isEditorPanelOpened( PANEL ),
		};
	}, [] );
}

/**
 * Loads the page's hierarchy when it is needed, and again when the saved status
 * changes, except to the Trash. After a failed request, opening the panel or
 * editing the slug or parent loads it again.
 *
 * @param {Object}  edited           Editor data from useEditedPost().
 * @param {number}  edited.postId    Post ID.
 * @param {string}  edited.status    Saved status of the page.
 * @param {boolean} edited.opened    Whether the panel is open.
 * @param {boolean} edited.urlEdited Whether the save changes the slug or parent.
 * @param {boolean} needed           Whether the data is needed.
 * @return {{data: Object|null, error: string, load: function(boolean=): Promise, baseline: Object}} Hierarchy, error message, load function, and a ref with the ID of the page's latest change.
 */
function useHierarchy( { postId, status, opened, urlEdited }, needed ) {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const requested = useRef( false );
	const loadedStatus = useRef( status );
	// ID of the latest change before a save.
	const baseline = useRef( undefined );
	const loads = useRef( null );
	if ( null === loads.current ) {
		loads.current = loadSequence();
	}

	// Resolves to the hierarchy, null on an error, or undefined when a newer
	// request replaced it.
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
	}, [ needed, opened, urlEdited, status, load ] );

	useEffect( () => {
		if (
			requested.current &&
			'trash' !== status &&
			status !== loadedStatus.current
		) {
			loadedStatus.current = status;
			load();
		}
	}, [ status, load ] );

	return { data, error, load, baseline };
}

/**
 * Displays the notice about changed URLs.
 *
 * @param {Object}                                                     notice       Notice with status, sentence, view label and setup URL.
 * @param {(status: string, content: string, options: Object) => void} createNotice Action of the notices store.
 * @param {(() => void)|null}                                          view         Opens the change's redirects, or null when the change is unknown.
 */
function changeNoticeOf( notice, createNotice, view ) {
	createNotice( notice.status, notice.sentence, {
		id: NOTICE,
		isDismissible: true,
		actions: noticeActions( notice, view ),
	} );
}

/**
 * Reloads the hierarchy after a save that edited the slug or parent, and
 * displays a notice if URLs changed.
 *
 * @param {Object}                                                   args            Arguments.
 * @param {boolean}                                                  args.saving     Whether the post is being saved.
 * @param {boolean}                                                  args.autosaving Whether the save is an autosave.
 * @param {boolean}                                                  args.saved      Whether the last save succeeded.
 * @param {boolean}                                                  args.urlEdited  Whether the save changes the slug or parent.
 * @param {(afterSaving: boolean) => Promise<Object|null|undefined>} args.load       Loads the hierarchy.
 * @param {Object}                                                   args.baseline   Ref with the ID of the latest change.
 * @param {boolean}                                                  args.recorded   Whether old URLs are recorded.
 * @param {(modal: Object|null) => void}                             args.setModal   Opens the redirects modal.
 */
function useSaveNotice( {
	saving,
	autosaving,
	saved,
	urlEdited,
	load,
	baseline,
	recorded,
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
		// Undefined when the hierarchy wasn't loaded before the save.
		const before = baseline.current;
		load( true ).then( ( result ) => {
			const next = afterSave( before, result, recorded );
			if ( 'failed' === next.action ) {
				// Without the hierarchy, the ID of the change is unknown.
				changeNoticeOf( failureNotice(), createNotice, null );
				return;
			}
			if ( 'announce' !== next.action ) {
				return;
			}
			const change = next.change;
			baseline.current = change;
			// Remove the notice of the previous change.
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
		recorded,
		setModal,
		createNotice,
		removeNotice,
	] );
}

/**
 * Warning before a save changes the URLs of subpages, and what trashing the
 * page does to them. The note comes after the warning, and is left out while the
 * hierarchy can't be loaded. The warning is in the publish panel too, which
 * covers the page's settings.
 *
 * @param {Object}      props           Props.
 * @param {Object|null} props.data      The hierarchy, or null.
 * @param {string}      props.error     Error message, or an empty string.
 * @param {boolean}     props.urlEdited Whether the save changes the slug or parent.
 * @return {Element|null} Warning and note.
 */
function StatusInfo( { data, error, urlEdited } ) {
	const warning = warningOf( data, urlEdited );
	const note = ! error && data?.trash_note;
	if ( ! warning && ! note ) {
		return null;
	}
	const box = warning && (
		<Notice status="warning" isDismissible={ false }>
			{ warning }
		</Notice>
	);
	return (
		<>
			<PluginPostStatusInfo className="kiln-hierarchy-guard-status-info">
				{ box }
				{ note && (
					<PostTrashCheck>
						<p>{ note }</p>
					</PostTrashCheck>
				) }
			</PluginPostStatusInfo>
			{ box && <PluginPrePublishPanel>{ box }</PluginPrePublishPanel> }
		</>
	);
}

/**
 * Content of the Hierarchy panel.
 *
 * @param {Object}      props       Props.
 * @param {Object|null} props.data  The hierarchy, or null.
 * @param {string}      props.error Error message, or an empty string.
 * @return {Element} Content.
 */
function PanelBody( { data, error } ) {
	const spinning = waiting( true, data, error );
	useSpokenLoading(
		spinning,
		data ? __( 'Hierarchy loaded.', 'kiln-hierarchy-guard' ) : ''
	);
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
 * Status information and Hierarchy panel of one page.
 *
 * @param {Object}                       props          Props.
 * @param {Object}                       props.edited   Editor data from useEditedPost().
 * @param {(modal: Object|null) => void} props.setModal Opens the redirects modal.
 * @return {Element|null} Status information and panel, or null for unsupported post types.
 */
function PageHierarchy( { edited, setModal } ) {
	const supported = config.postTypes.includes( edited.postType );
	const needed = needsHierarchy( supported, edited, config.hasSubpages );
	const { data, error, load, baseline } = useHierarchy( edited, needed );
	const { recorded } = data?.redirects || config;
	useSaveNotice( { ...edited, load, baseline, recorded, setModal } );

	if ( ! supported ) {
		return null;
	}
	return (
		<>
			<StatusInfo
				data={ data }
				error={ error }
				urlEdited={ edited.urlEdited }
			/>
			<PluginDocumentSettingPanel
				name="kiln-hierarchy-guard"
				title={ __( 'Hierarchy', 'kiln-hierarchy-guard' ) }
				className="kiln-hierarchy-guard-panel"
			>
				<PanelBody data={ data } error={ error } />
			</PluginDocumentSettingPanel>
		</>
	);
}

/**
 * Plugin component. The state of PageHierarchy starts again when another page is
 * opened, as in the Site Editor. The modal can still be opened then, from the
 * notice about the page before.
 *
 * @return {Element} Plugin.
 */
export default function HierarchyPlugin() {
	const edited = useEditedPost();
	const [ modal, setModal ] = useState( null );
	return (
		<>
			<PageHierarchy
				key={ edited.postId }
				edited={ edited }
				setModal={ setModal }
			/>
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
