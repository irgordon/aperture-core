import globals from 'globals';

export default [
	{
		files: [ 'plugin/**/*.js' ],
		languageOptions: { globals: globals.browser },
		rules: {
			complexity: [ 'error', 15 ],
			'max-depth': [ 'error', 3 ],
			'no-undef': 'error',
			'no-unused-vars': 'error',
			'no-unreachable': 'error',
			'no-dupe-keys': 'error',
			'no-duplicate-case': 'error',
			eqeqeq: 'error',
			'no-eval': 'error',
			'prefer-const': 'error',
		},
	},
];
