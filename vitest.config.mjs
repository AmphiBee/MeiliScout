import { defineConfig } from 'vitest/config';

// The suites ran under Jest's jsdom before wp-scripts moved to Vitest: keep
// the same DOM, which the client code reaches for (decodeEntities, optionFrom).
export default defineConfig( {
	test: {
		environment: 'jsdom',
		globals: false,
		restoreMocks: true,
		include: [ 'resources/**/test/**/*.test.js' ],
	},
} );
