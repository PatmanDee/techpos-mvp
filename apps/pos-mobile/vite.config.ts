import { defineConfig } from 'vite-plus';

// Unit tests for the app's pure logic run on Node; screens are checked on
// the phone. Formatting matches the rest of the monorepo.
export default defineConfig({
    test: {
        include: ['tests/**/*.test.ts'],
    },
    lint: {
        ignorePatterns: ['node_modules/**', '.expo/**', 'android/**', 'ios/**'],
        options: {
            denyWarnings: true,
            typeAware: true,
        },
    },
    fmt: {
        printWidth: 80,
        tabWidth: 4,
        singleQuote: true,
        semi: true,
        ignorePatterns: ['.expo/**', 'android/**', 'ios/**'],
    },
});
