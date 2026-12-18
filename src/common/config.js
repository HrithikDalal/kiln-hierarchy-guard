/**
 * The plugin's settings, printed by Admin\Assets before each bundle, keyed
 * by the contract's CONFIG_ names. The server always prints every value;
 * these empty ones stand in only where nothing was printed.
 */
const empty = {
	served: false,
	urlsChange: false,
	provider: null,
	setupUrl: '',
	policyUrl: '',
	policyCopy: {},
	postTypes: [],
	locale: '',
	restNonce: '',
};

export default { ...empty, ...( globalThis.kilnHierarchyGuard || {} ) };
