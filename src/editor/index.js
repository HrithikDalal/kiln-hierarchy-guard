/**
 * Registers the block editor plugin.
 */
import { registerPlugin } from '@wordpress/plugins';
import HierarchyPanel from './panel';
import '../common/modal.scss';
import './editor.scss';

registerPlugin( 'kiln-hierarchy-guard', { render: HierarchyPanel } );
