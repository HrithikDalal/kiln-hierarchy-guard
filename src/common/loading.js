/**
 * Screen reader announcements for spinners.
 */
import { speak } from '@wordpress/a11y';
import { useEffect, useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Returns the text for a spinner.
 *
 * @return {string} Text.
 */
export function loadingText() {
	return __( 'Loading…', 'kiln-hierarchy-guard' );
}

/**
 * Announces a spinner to screen readers.
 */
export function speakLoading() {
	speak( loadingText(), 'polite' );
}

/**
 * Announces a spinner to screen readers each time it is displayed.
 *
 * @param {boolean} spinning Whether the spinner is displayed.
 * @param {string}  done     Text to announce when the spinner disappears, or an empty string.
 */
export function useSpokenLoading( spinning, done = '' ) {
	const spun = useRef( false );
	useEffect( () => {
		if ( spinning ) {
			speakLoading();
		} else if ( spun.current && done ) {
			speak( done, 'polite' );
		}
		spun.current = spinning;
	}, [ spinning, done ] );
}

/**
 * Checks whether to display a spinner: neither data nor an error is available
 * yet.
 *
 * @param {boolean}     shown Whether the view is open or loading.
 * @param {Object|null} data  Loaded data.
 * @param {string}      error Error message.
 * @return {boolean} Whether to display the spinner.
 */
export function waiting( shown, data, error ) {
	return !! shown && ! data && ! error;
}
