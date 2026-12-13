<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use InvalidArgumentException;
use Stringable;

/**
 * @internal Names the files a snapshot revision published: the revision plus a random suffix, so
 * a database restored to an earlier revision never reuses a local copy of other files. The
 * revision prefix lets local copies keep the newest publications.
 */
final readonly class PublicationId implements Stringable
{
    private const string PATTERN = '/\A([1-9][0-9]{0,17})-[a-f0-9]{32}\z/';

    public int $revision;

    public function __construct(public string $value)
    {
        if (preg_match(self::PATTERN, $value, $matches) !== 1) {
            throw new InvalidArgumentException('Invalid sitemap publication ID.');
        }

        $this->revision = (int) $matches[1];
    }

    /** A new, unique ID for a publication of the given snapshot revision. */
    public static function forRevision(int $revision): self
    {
        return new self($revision.'-'.bin2hex(random_bytes(16)));
    }

    /** The ID, or null when the value is not a publication ID. */
    public static function parse(mixed $value): ?self
    {
        return is_string($value) && preg_match(self::PATTERN, $value) === 1 ? new self($value) : null;
    }

    public function equals(?self $other): bool
    {
        return $other !== null && $other->value === $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
