# Release Notes

## [Unreleased](https://github.com/bumbummen99/laravel-sitemap/compare/v0.1.0...1.x)

- `sitemap:generate --deployment` re-renders entries listing models only when their code fingerprint changed, instead of every entry.
- Add `sitemap:generate --entry` and `SitemapChanges::requestEntryRebuild()` to re-render specific entries.
- Add the `FingerprintedSitemapEntry` contract.
- `media_owner` accepts a list of owner models; add `LaravelSitemap::ownerMediaChanged()`.
- Entries declare all dependencies in `changeStrategies()` (`HasChangeStrategies`): add `EloquentModelChanges` with its `when` filter, `SettingsChanges`, `MediaChanges` and the `ChangeStrategy`, `DeploymentStrategy` and `EventDrivenStrategy` contracts. **Breaking:** remove `TrackedSitemapEntry`, `trackedModels()`, `trackedSettings()`, `usesMedia()`, `shouldTrackModelChange()` and `LaravelSitemap::mediaItemsChanged()`.
- Add the deployment strategies `StaticTimestamp`, `FileModificationTime` and `FileContentHash`, checked by `sitemap:generate --deployment`. `FileContentHash` keeps file hashes in the new `sitemap_artifact_states` table; set the new `release` option to skip detection for a release already synchronized.
- Deployment strategy dates apply to the URLs of every entry, including custom entries; `getLastModificationDate()` no longer includes them.
- Add the `mediaUpdates` option of `EloquentModelChanges`, so an entry can ignore media changes of the models it tracks, e.g. a blog index that shows thumbnails but not body images.
- Add the `MediaUsageIndex` contract, so changes to shared library media re-render only the records an index reports as showing it, and `LaravelSitemap::trackedModels()`.
- Filament Media Library support (`RichContentMedia`) lives in the companion package [skyraptor/laravel-sitemap-filament-media-library](https://github.com/bumbummen99/laravel-sitemap-filament-media-library).
- The sitemap cache holds only the publication pointer; servers read files they have not copied locally from the disk. **Breaking:** the local copy is always used; replace `local_copy.enabled` and `local_copy.path` with `local_copy_path`.
- Sitemap XML is stored on the filesystem disk named by the new `disk` option (default `local`) instead of the database. Files missing on the disk, e.g. after restoring only the database, are reported and stored again by one full rebuild.
- Group URLs into named child sitemaps served as `/sitemap-{group}.xml`, e.g. one per day of posts, with the `$sitemapGroup` entry property, the `sitemapGroupFor()` hook and the `GroupedSitemapEntry` contract. Groups exceeding the size limits continue in numbered parts. Without groups, sitemaps are split by size only, as before.

## [v0.1.0](https://github.com/bumbummen99/laravel-sitemap/compare/...v0.1.0) - 202x-xx-xx

Initial pre-release.
