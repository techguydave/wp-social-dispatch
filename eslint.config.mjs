/**
 * ESLint flat config.
 *
 * Starts from the `@wordpress/scripts` defaults and makes JSDoc mandatory: every
 * function, component, hook, class and method needs a docblock with described
 * parameters and return values. CI fails on any missing or malformed JSDoc.
 */
import defaultConfig from '@wordpress/scripts/config/eslint.config.cjs';

export default [
	...defaultConfig,
	{
		ignores: [ 'tools/**', 'dist/**', 'artifacts/**', 'test-results/**' ],
	},
	{
		// WordPress loads these packages itself and @wordpress/scripts leaves
		// them out of the bundle, so they are not installed here and the
		// import resolver must be told they exist at run time.
		files: [ 'assets/src/**/*.js' ],
		settings: {
			'import/core-modules': [
				'@wordpress/api-fetch',
				'@wordpress/components',
				'@wordpress/compose',
				'@wordpress/data',
				'@wordpress/date',
				'@wordpress/editor',
				'@wordpress/plugins',
				'@wordpress/url',
			],
		},
	},
	{
		files: [ 'assets/src/**/*.js', 'tests/e2e/**/*.js' ],
		rules: {
			'jsdoc/require-jsdoc': [
				'error',
				{
					publicOnly: false,
					require: {
						FunctionDeclaration: true,
						FunctionExpression: true,
						ArrowFunctionExpression: false,
						ClassDeclaration: true,
						MethodDefinition: true,
					},
					contexts: [
						// Exported arrow functions: components and hooks.
						'ExportNamedDeclaration > VariableDeclaration > VariableDeclarator > ArrowFunctionExpression',
						'ExportDefaultDeclaration > ArrowFunctionExpression',
					],
				},
			],
			'jsdoc/require-description': 'error',
			'jsdoc/require-param': 'error',
			'jsdoc/require-param-description': 'error',
			'jsdoc/require-param-type': 'error',
			'jsdoc/require-returns': 'error',
			'jsdoc/require-returns-description': 'error',
			'jsdoc/require-returns-type': 'error',
		},
	},
];
