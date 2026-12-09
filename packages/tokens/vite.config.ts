import { defineConfig } from 'vite-plus';

// Same formatting and lint rules as apps/platform/vite.config.ts.
export default defineConfig({
    test: {
        include: ['tests/**/*.test.ts'],
    },
    lint: {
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
    },
});
