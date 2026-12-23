/**
 * Webpack configuration with the entry points of the admin scripts.
 */
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );

module.exports = {
	...defaultConfig,
	entry: {
		editor: './src/editor/index.js',
		'list-table': './src/list-table/index.js',
		tree: './src/tree/start.js',
		classic: './src/classic/index.js',
		redirects: './src/redirects/index.js',
	},
};
