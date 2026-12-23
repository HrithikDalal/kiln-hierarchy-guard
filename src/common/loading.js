/**
 * Screen reader announcements for spinners.
 */
import { speak } from '@wordpress/a11y';
import { useEffect } from '@wordpress/element';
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
 */
export function useSpokenLoading( spinning ) {
	useEffect( () => {
		if ( spinning ) {
			speakLoading();
		}
	}, [ spinning ] );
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
