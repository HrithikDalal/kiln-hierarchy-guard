/**
 * Vitest configuration. The .js files in src/ contain JSX.
 */
export default {
	oxc: {
		include: /src\/.*\.js$/,
		exclude: [],
		lang: 'jsx',
		jsx: { runtime: 'automatic' },
	},
};
