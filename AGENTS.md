# Filing
- Install with npm ci on Node 24. Build with npm run build. Test with npm test.
- Check PHP syntax with find lib templates -name '*.php' -exec php -l {} \;
- Never edit generated js/ or css/ bundles. Keep the lockfile in sync with npm.
- Use public Nextcloud APIs and translatable Vue components. Keep scans and classification read-only. Require explicit approval and revision checks for renames.
- Browser smoke test requires Nextcloud 35. Follow README.md and try both a readable folder and an inaccessible sibling with separate users.
- Known gaps include automated browser tests, style lint, static analysis and release packaging. No custom API or OpenAPI generation yet. Do not claim these checks ran.
