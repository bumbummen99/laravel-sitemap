<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use RuntimeException;
use SkyRaptor\LaravelSitemap\Enums\BuildStep;
use stdClass;

/**
 * @internal The build in progress: the plan it froze when it started and how far it got. Every
 * process that resumes it follows the same plan, even when the configuration changed meanwhile.
 */
final readonly class SitemapBuild
{
    /**
     * @param  string  $id  Unique per build, so work for an earlier build never mixes in.
     * @param  string  $capture  The claimed changes it consumes when it publishes.
     * @param  int|null  $revision  The published revision it started from, or null for the first build.
     * @param  non-empty-list<string>  $entryKeys
     * @param  list<string>  $removedEntryKeys  Published entries that are no longer configured.
     * @param  bool  $relayout  Whether the render options changed, so every URL is placed again.
     * @param  string|null  $changeMarker  The last noted change, read before the changes were claimed.
     * @param  string|null  $entryKey  The entry the current step works on, if any.
     * @param  int  $cursor  The last row the current step processed.
     * @param  PublicationId|null  $publication  Holds the files assembled so far.
     * @param  bool  $changed  Whether any child sitemap changed.
     */
    public function __construct(
        public string $id,
        public string $capture,
        public ?int $revision,
        public array $entryKeys,
        public SitemapRenderOptions $options,
        public array $removedEntryKeys,
        public bool $relayout,
        public ?string $changeMarker,
        public BuildStep $step,
        public ?string $entryKey,
        public int $cursor,
        public ?PublicationId $publication,
        public bool $changed,
    ) {}

    public static function fromRow(stdClass $row): self
    {
        $entryKeys = self::stringList($row->entry_keys);

        if ($entryKeys === []) {
            throw new RuntimeException('The sitemap build has no entries.');
        }

        return new self(
            (string) $row->build,
            (string) $row->capture,
            $row->revision === null ? null : (int) $row->revision,
            $entryKeys,
            SitemapRenderOptions::fromSnapshot(json_decode((string) $row->render_options, true, flags: JSON_THROW_ON_ERROR)),
            self::stringList($row->removed_entry_keys),
            (bool) $row->relayout,
            $row->change_marker === null ? null : (string) $row->change_marker,
            BuildStep::from((string) $row->step),
            $row->entry_key === null ? null : (string) $row->entry_key,
            (int) $row->cursor,
            $row->publication === null ? null : new PublicationId((string) $row->publication),
            (bool) $row->changed,
        );
    }

    /** @return list<string> */
    private static function stringList(mixed $json): array
    {
        $values = json_decode((string) $json, true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($values) || ! array_is_list($values)) {
            throw new RuntimeException('The sitemap build has an invalid entry list.');
        }

        return array_map(
            static fn (mixed $value): string => is_string($value) ? $value : throw new RuntimeException('The sitemap build has an invalid entry list.'),
            $values,
        );
    }
}
