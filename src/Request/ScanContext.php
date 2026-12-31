<?php

declare(strict_types=1);

namespace Spamtroll\Sdk\Request;

/**
 * What a message replies to or belongs to.
 *
 * A short reply can be fine in one place and spam in another: "Thanks, that
 * worked!" under a real question is normal, the same words under a thread
 * about something else are not. The backend gives this to its AI stage as a
 * hint. It never makes spam safe, and the text is treated as untrusted, like
 * the content itself.
 *
 * Every field is optional. Long values are cut to the backend limits on a
 * character boundary instead of being rejected, so a long thread never turns
 * a scan into an error. This needs a backend that supports `context`; an
 * older one ignores the field.
 */
final class ScanContext
{
    public const KIND_FORUM_REPLY = 'forum_reply';
    public const KIND_COMMENT = 'comment';
    public const KIND_EMAIL = 'email';

    /** Backend limits, in bytes. */
    public const MAX_KIND_BYTES = 32;
    public const MAX_TITLE_BYTES = 500;
    public const MAX_PARENT_BYTES = 8192;

    /**
     * @param ?string $kind A short lowercase word, such as one of the KIND_* constants. Anything
     *                      else the backend does not allow is turned into an underscore.
     * @param ?string $title The thread, the item or the e-mail subject, for example
     *                       "Photo published on example.com".
     * @param ?string $parent The text being replied to: the first post of a thread, the post the
     *                        author answers, or the description of the commented item.
     */
    public function __construct(
        public readonly ?string $kind = null,
        public readonly ?string $title = null,
        public readonly ?string $parent = null,
    ) {
    }

    /**
     * Only the fields that carry something, cut to the backend limits.
     * An empty array means there is nothing worth sending.
     *
     * @return array<string, string>
     */
    public function toArray(): array
    {
        $data = [];

        $kind = self::cleanKind($this->kind ?? '');
        if ($kind !== '') {
            $data['kind'] = $kind;
        }
        if ($this->title !== null) {
            $title = mb_scrub($this->title, 'UTF-8');
            if (trim($title) !== '') {
                $data['title'] = mb_strcut($title, 0, self::MAX_TITLE_BYTES);
            }
        }
        if ($this->parent !== null) {
            $parent = mb_scrub($this->parent, 'UTF-8');
            if (trim($parent) !== '') {
                $data['parent'] = mb_strcut($parent, 0, self::MAX_PARENT_BYTES);
            }
        }

        return $data;
    }

    /**
     * Lowercases a kind and replaces every run of characters the backend does
     * not allow ([a-z0-9_-], starting with a letter or digit) with one underscore.
     */
    private static function cleanKind(string $kind): string
    {
        $kind = strtolower(trim($kind));
        $kind = preg_replace('/[^a-z0-9_-]+/', '_', $kind) ?? '';
        $kind = ltrim($kind, '_-');
        $kind = substr($kind, 0, self::MAX_KIND_BYTES);

        return rtrim($kind, '_-');
    }
}
