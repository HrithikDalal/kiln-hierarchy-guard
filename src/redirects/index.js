/**
 * Redirects tab: asks for confirmation before redirects are deleted.
 */
import { listen } from './confirm';

// eslint-disable-next-line no-alert
listen( window.document, ( question ) => window.confirm( question ) );
