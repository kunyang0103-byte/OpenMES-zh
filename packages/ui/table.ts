/**
 * @openmes/ui/table — DataTable subpath (src/DataTable/index.web.jsx via
 * TanStack Table v8 and src/DataTable/index.native.tsx on React Native).
 * Separate subpath so callers that do not render tables avoid pulling table
 * dependencies into the root barrel. Root-level shim, same reason as native.ts.
 */
export * from './src/DataTable';
