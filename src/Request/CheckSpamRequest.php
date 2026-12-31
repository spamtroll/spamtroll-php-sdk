<?php

declare(strict_types=1);

namespace Spamtroll\Sdk\Request;

use InvalidArgumentException;

final class CheckSpamRequest
{
    public const SOURCE_FORUM = 'forum';
    public const SOURCE_COMMENT = 'comment';
    public const SOURCE_MESSAGE = 'message';
    public const SOURCE_REGISTRATION = 'registration';
    public const SOURCE_CONTACT_FORM = 'contact_form';

    /**
     * Mail integrations must use this. The backend switches the RETVec model
     * to the e-mail one for `source: "email"`; anything else gets the web
     * model and a systematically shifted classification.
     */
    public const SOURCE_EMAIL = 'email';

    public const SOURCE_GENERIC = 'generic';

    /**
     * Matches the backend's per-item cap on /scan/batch. /scan/check has no
     * cap of its own beyond the framework body limit, so a multi-megabyte
     * body would simply run past the timeout and fail open — which an
     * attacker can trigger on purpose by padding the content.
     */
    public const MAX_CONTENT_BYTES = 65536;

    /** Name of the DNS blocklist check, for `disabledChecks`. */
    public const CHECK_RBL = 'rbl';

    /** Name of the AI check, for `disabledChecks`. */
    public const CHECK_AI = 'ai';

    /** The only values the backend accepts in `disabled_checks`. */
    public const SUPPORTED_DISABLED_CHECKS = [self::CHECK_RBL, self::CHECK_AI];

    /**
     * @param string $content Plain-text body to scan.
     * @param string $source One of the SOURCE_* constants.
     * @param ?string $ipAddress Author IP. Strongly recommended — see docs/USAGE.md.
     * @param ?string $username Author display name.
     * @param ?string $email Author e-mail address.
     * @param ?string $rawMessage Full RFC 822 message, byte for byte, for real DKIM verification.
     * @param array<string, string> $headers E-mail headers (From, Subject, Authentication-Results, …).
     * @param list<string> $disabledChecks Checks to skip for this scan: CHECK_RBL and/or CHECK_AI.
     *                                     Empty (the default) keeps every check on.
     * @param ?ClientSignals $signals Optional declared form/account signals.
     *                                Null (the default) or an empty object omits the field.
     * @param ?ScanContext $context What the content replies to or belongs to. Optional, a hint for the AI stage.
     *
     * @throws InvalidArgumentException When $disabledChecks has an unsupported value or a duplicate.
     */
    public function __construct(
        public readonly string $content,
        public readonly string $source = self::SOURCE_GENERIC,
        public readonly ?string $ipAddress = null,
        public readonly ?string $username = null,
        public readonly ?string $email = null,
        public readonly ?string $rawMessage = null,
        public readonly array $headers = [],
        public readonly array $disabledChecks = [],
        public readonly ?ClientSignals $signals = null,
        public readonly ?ScanContext $context = null,
    ) {
        $seen = [];
        foreach ($disabledChecks as $check) {
            if (!is_string($check) || !in_array($check, self::SUPPORTED_DISABLED_CHECKS, true)) {
                throw new InvalidArgumentException(
                    'Unsupported disabled check. Use "' . self::CHECK_RBL . '" or "' . self::CHECK_AI . '".',
                );
            }
            if (isset($seen[$check])) {
                throw new InvalidArgumentException('Disabled check "' . $check . '" is given more than once.');
            }
            $seen[$check] = true;
        }
    }

    /**
     * True when toArray() had to cut the content down to MAX_CONTENT_BYTES.
     * Worth logging: the scan then saw only the head of the message.
     */
    public function isContentTruncated(): bool
    {
        return strlen(mb_scrub($this->content, 'UTF-8')) > self::MAX_CONTENT_BYTES;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'content' => $this->truncatedContent(),
            'source' => $this->source,
        ];

        if ($this->ipAddress !== null && $this->ipAddress !== '') {
            $data['ip_address'] = $this->ipAddress;
        }
        if ($this->username !== null && $this->username !== '') {
            $data['username'] = $this->username;
        }
        if ($this->email !== null && $this->email !== '') {
            $data['email'] = $this->email;
        }
        if ($this->rawMessage !== null && $this->rawMessage !== '') {
            $data['raw_message'] = $this->rawMessage;
        }
        if ($this->headers !== []) {
            $data['headers'] = $this->headers;
        }
        if ($this->disabledChecks !== []) {
            $data['disabled_checks'] = array_values($this->disabledChecks);
        }
        if ($this->signals !== null) {
            $signals = $this->signals->toArray();
            if ($signals !== []) {
                $data['signals'] = $signals;
            }
        }
        $context = $this->context?->toArray() ?? [];
        if ($context !== []) {
            $data['context'] = $context;
        }

        return $data;
    }

    private function truncatedContent(): string
    {
        // Repair invalid UTF-8 before cutting: json_encode substitutes every
        // bad byte with U+FFFD (three bytes), which would push the payload
        // past the limit the backend enforces.
        $content = mb_scrub($this->content, 'UTF-8');

        if (strlen($content) <= self::MAX_CONTENT_BYTES) {
            return $content;
        }

        // Cut on a character boundary so the payload stays valid UTF-8.
        return mb_strcut($content, 0, self::MAX_CONTENT_BYTES);
    }
}
