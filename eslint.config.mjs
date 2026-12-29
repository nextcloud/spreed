/*!
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { recommended } from '@nextcloud/eslint-config'
import globals from 'globals'

export default [
	...recommended,

	{
		name: 'talk/ignores',
		ignores: [
			// Generated files
			'src/types/openapi/*',
			'js/*',
			// Vendor code
			'src/utils/**/vendor/*',
			// Temporary ignore code in documentation examples
			'docs',
			// TODO: upstream
			'openapi-*.json',
		],
	},

	{
		name: 'talk/tsgo',
		files: ['**/*.ts'],
		languageOptions: {
			parserOptions: {
				projectService: {
					EXPERIMENTAL_backend: 'tsgo',
				},
			},
		},
	},

	{
		name: 'talk/config',
		languageOptions: {
			globals: {
				...globals.browser,
				...globals.node,
				IS_DESKTOP: 'readonly',
				__webpack_public_path__: 'writable',
			},
		},
	},

	{
		name: 'talk/vue-style',
		files: ['**/*.vue'],
		rules: {
			'vue/v-bind-style': ['error', 'shorthand', {
				sameNameShorthand: 'always',
			}],
		},
	},

	{
		name: 'talk/disabled-during-migration',
		rules: {
			'@typescript-eslint/no-unused-expressions': 'off', // non-fixable
			'@typescript-eslint/no-unused-vars': 'off', // non-fixable
			'@typescript-eslint/no-use-before-define': 'off', // non-fixable
			'jsdoc/check-tag-names': 'off', // need to respect JS
			'jsdoc/reject-function-type': 'off', // need to respect JS
			'jsdoc/reject-any-type': 'off', // need to respect JS
			'jsdoc/require-function-type': 'off', // need to respect JS
			'jsdoc/require-param-type': 'off', // need to respect JS
			'jsdoc/require-param-description': 'off', // need to respect JS
			'jsdoc/require-throws-type': 'off', // need to respect JS
			'no-console': 'off', // non-fixable
			'no-unused-vars': 'off', // non-fixable
			'no-useless-assignment': 'off', // non-fixable
			'no-use-before-define': 'off', // non-fixable
			'vue/no-boolean-default': 'off', // non-fixable
			'vue/no-required-prop-with-default': 'off', // non-fixable
			'vue/no-unused-properties': 'off', // non-fixable
			'vue/no-unused-refs': 'off', // non-fixable
		},
	},
]
