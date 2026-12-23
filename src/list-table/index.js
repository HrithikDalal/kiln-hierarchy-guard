/**
 * The list screen: the trash dialog, the Quick Edit and Bulk Edit warnings, the redirects
 * modal behind the URLs notice, the filter subtitle and the nudge. The Tree
 * view has a bundle of its own.
 */
import domReady from '@wordpress/dom-ready';
import { dismissNudge } from '../common/api';
import { open } from '../common/mount';
import RedirectsModal from '../common/redirects-modal';
import bindBulkEdit from './bulk-edit';
import bindQuickEdit from './quick-edit';
import TrashDialog from './trash-dialog';
import bindTrashGuard from './trash-guard';
import contract from '../common/contract.json';
import '../common/modal.scss';
import './list-table.scss';

/**
 * Moves the "Subpages of …" sentence beside the heading, the way core shows
 * search results, and the URLs notice under core's trash notice.
 */
function arrangeHeader() {
	const end = window.document.querySelector(
		`.${ contract.CORE_HEADER_END }`
	);
	const under = window.document.querySelector( `.${ contract.CLASS_UNDER }` );
	if ( under && end ) {
		under.classList.add( contract.CORE_SUBTITLE );
		end.parentNode.insertBefore( under, end );
	}
	const urls = window.document.querySelector( `.${ contract.CLASS_URLS }` );
	const message = window.document.getElementById( contract.CORE_MESSAGE );
	if ( urls && message ) {
		message.after( urls );
	}
}

/**
 * Turns the URLs notice's download link into the button that opens the modal.
 */
function bindViewRedirects() {
	window.document
		.querySelectorAll( `a.${ contract.CLASS_VIEW_REDIRECTS }` )
		.forEach( ( link ) => {
			const button = window.document.createElement( 'button' );
			button.type = 'button';
			button.className = `button-link ${ contract.CLASS_VIEW_REDIRECTS }`;
			button.setAttribute( 'aria-haspopup', 'dialog' );
			button.textContent = link.dataset.label;
			const source = { change: link.dataset.change };
			button.addEventListener( 'click', () =>
				open( ( close ) => (
					<RedirectsModal source={ source } onClose={ close } />
				) )
			);
			link.replaceWith( button );
		} );
}

/**
 * Remembers that the nudge was dismissed.
 */
function bindNudge() {
	window.document.addEventListener( 'click', ( event ) => {
		const nudge = event.target.closest( `.${ contract.CLASS_NUDGE }` );
		if ( nudge && event.target.closest( '.notice-dismiss' ) ) {
			dismissNudge( nudge.getAttribute( contract.DATA_NONCE ) ).catch(
				() => {}
			);
		}
	} );
}

domReady( () => {
	arrangeHeader();
	bindTrashGuard( window, ( dialog ) =>
		open( ( close ) => <TrashDialog { ...dialog } onCancel={ close } /> )
	);
	bindViewRedirects();
	bindNudge();
	bindQuickEdit( window, ( source, redirects ) =>
		open( ( close ) => (
			<RedirectsModal
				source={ source }
				redirects={ redirects }
				onClose={ close }
			/>
		) )
	);
	bindBulkEdit();
} );
