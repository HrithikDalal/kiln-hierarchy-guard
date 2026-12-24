/**
 * Script settings printed by Admin\Assets, with defaults for missing values.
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
};

export default { ...empty, ...( globalThis.kilnHierarchyGuard || {} ) };
