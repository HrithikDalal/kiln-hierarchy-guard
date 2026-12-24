/**
 * Displays a URL path that wraps after slashes.
 */
import { Fragment } from '@wordpress/element';
import urlParts from './url-parts';

/**
 * URL path in a code element.
 *
 * @param {Object} props       Props.
 * @param {string} props.value Path, such as /about/team/.
 * @return {Element} Code element.
 */
export default function Url( { value } ) {
	return (
		<code className="kiln-hierarchy-guard-url">
			{ urlParts( value ).map( ( { head, end }, index ) => (
				<Fragment key={ index }>
					{ index > 0 && <wbr /> }
					<span className="kiln-hierarchy-guard-url__part">
						{ head }
						<span className="kiln-hierarchy-guard-url__end">
							{ end }
						</span>
					</span>
				</Fragment>
			) ) }
		</code>
	);
}
