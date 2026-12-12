# Release Notes

## [Unreleased](https://github.com/skyraptor/laravel-sitemap/compare/v0.1.0...1.x)

- `sitemap:generate --deployment` re-renders entries listing models only when their code fingerprint changed, instead of every entry.
- Add `sitemap:generate --entry` and `SitemapChanges::requestEntryRebuild()` to re-render specific entries.
- Add the `FingerprintedSitemapEntry` contract.

## [v0.1.0](https://github.com/skyraptor/laravel-sitemap/compare/...v0.1.0) - 202x-xx-xx

Initial pre-release.
