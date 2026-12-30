<?php

declare(strict_types=1);

namespace Spamtroll\Sdk\Request;

/**
 * Optional declared form/account signals for `/scan/check` and `/scan/batch`.
 *
 * Every field is nullable: null means "omitted", which is distinct from a
 * real `false` or `0` that is sent. Values are declared by the integration
 * and unverified. The backend emits CLIENT_* symbols (category `form`, hard
 * shadow weight 0) from them, so they do not change the score or verdict.
 * Whole numbers outside the documented ranges are still sent as-is and the
 * backend treats them as unknown (no symbol, never an error).
 */
final class ClientSignals
{
    /**
     * @param ?bool $honeypotFilled Whether the form's honeypot field was filled in.
     * @param ?int $fillTimeMs Time from form render to submit, in milliseconds (0–86400000).
     * @param ?int $accountAgeSeconds Account age in seconds (0–3153600000).
     * @param ?int $priorPosts Prior posts by the author (0–10000000).
     * @param ?int $postsLastHour Posts in the last hour, excluding the current one (0–10000).
     * @param ?int $linkCount Links in the submitted content (0–10000).
     */
    public function __construct(
        public readonly ?bool $honeypotFilled = null,
        public readonly ?int $fillTimeMs = null,
        public readonly ?int $accountAgeSeconds = null,
        public readonly ?int $priorPosts = null,
        public readonly ?int $postsLastHour = null,
        public readonly ?int $linkCount = null,
    ) {
    }

    /**
     * True when every field is omitted, so the whole `signals` object can be left out.
     */
    public function isEmpty(): bool
    {
        return $this->honeypotFilled === null
            && $this->fillTimeMs === null
            && $this->accountAgeSeconds === null
            && $this->priorPosts === null
            && $this->postsLastHour === null
            && $this->linkCount === null;
    }

    /**
     * @return array<string, bool|int>
     */
    public function toArray(): array
    {
        $data = [];

        if ($this->honeypotFilled !== null) {
            $data['honeypot_filled'] = $this->honeypotFilled;
        }
        if ($this->fillTimeMs !== null) {
            $data['fill_time_ms'] = $this->fillTimeMs;
        }
        if ($this->accountAgeSeconds !== null) {
            $data['account_age_seconds'] = $this->accountAgeSeconds;
        }
        if ($this->priorPosts !== null) {
            $data['prior_posts'] = $this->priorPosts;
        }
        if ($this->postsLastHour !== null) {
            $data['posts_last_hour'] = $this->postsLastHour;
        }
        if ($this->linkCount !== null) {
            $data['link_count'] = $this->linkCount;
        }

        return $data;
    }
}
