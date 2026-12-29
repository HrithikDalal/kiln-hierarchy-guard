/**
 * Decodes a path segment. An encoded slash stays encoded, because it doesn't
 * separate two pages. Invalid percent-encoding is returned unchanged.
 *
 * @param {string} segment Path segment.
 * @return {string} Decoded segment.
 */
function decodeSegment( segment ) {
	try {
		return decodeURIComponent( segment.replace( /%(?=2f)/gi, '%25' ) );
	} catch {
		return segment;
	}
}

/**
 * Decodes each segment of a URL path for display.
 *
 * @param {string} path Path, such as /caf%C3%A9/.
 * @return {string} Decoded path.
 */
export function decodePath( path ) {
	return path.split( '/' ).map( decodeSegment ).join( '/' );
}

/**
 * Splits a URL path into decoded segments for display. The last character of
 * each segment is returned with the slash after it, so that a line never breaks
 * before a slash. The scheme of a full URL stays with its domain.
 *
 * @param {string} value Path, such as /about/team/, or full URL.
 * @return {Array<{head: string, end: string}>} Parts of the path.
 */
export default function urlParts( value ) {
	const path = String( value );
	const [ scheme ] = path.match( /^[a-z][a-z\d+.-]*:\/\//i ) ?? [ '' ];
	const pieces = path
		.slice( scheme.length )
		.split( '/' )
		.filter( ( piece ) => '' !== piece );
	if ( ! pieces.length ) {
		return [ { head: '', end: path } ];
	}
	const start = scheme || ( path.startsWith( '/' ) ? '/' : '' );
	const last = pieces.length - 1;
	return pieces.map( ( piece, index ) => {
		// Array.from() keeps characters outside the basic multilingual plane
		// whole.
		const text = Array.from(
			( 0 === index ? start : '' ) +
				decodeSegment( piece ) +
				( index < last || path.endsWith( '/' ) ? '/' : '' )
		);
		const cut = '/' === text[ text.length - 1 ] ? -2 : -1;
		return {
			head: text.slice( 0, cut ).join( '' ),
			end: text.slice( cut ).join( '' ),
		};
	} );
}
