import js from '@eslint/js';
import hooks from 'eslint-plugin-react-hooks';
import ts from 'typescript-eslint';

export default ts.config(
    { ignores: ['dist', 'vendor', 'node_modules'] },
    js.configs.recommended,
    ...ts.configs.recommended,
    hooks.configs.flat['recommended-latest'],
);
