import { defineConfig } from 'vitest/config';

// Ohne `include` fände Vitest auch Tests in vendor/.
export default defineConfig({ test: { include: ['resources/js/tests/**/*.test.{ts,tsx}'] } });
