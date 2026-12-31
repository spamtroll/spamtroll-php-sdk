<?php

declare(strict_types=1);

use Spamtroll\Sdk\Request\CheckSpamRequest;
use Spamtroll\Sdk\Request\ClientSignals;

it('serialises a minimal payload to the canonical pair', function (): void {
    $request = new CheckSpamRequest('hello');

    expect($request->toArray())->toBe([
        'content' => 'hello',
        'source' => 'generic',
    ]);
});

it('serialises a fully-populated payload', function (): void {
    $request = new CheckSpamRequest('hi', 'comment', '1.2.3.4', 'alice', 'a@example.com');

    expect($request->toArray())->toBe([
        'content' => 'hi',
        'source' => 'comment',
        'ip_address' => '1.2.3.4',
        'username' => 'alice',
        'email' => 'a@example.com',
    ]);
});

it('omits optional fields when they are empty strings', function (): void {
    $request = new CheckSpamRequest('hi', 'forum', '', '', '');

    expect($request->toArray())->toBe([
        'content' => 'hi',
        'source' => 'forum',
    ]);
});

it('exposes the email source the backend actually branches on', function (): void {
    // source === "email" switches the backend to the mail RETVec model.
    // Without the constant, mail integrations silently got the web model.
    expect(CheckSpamRequest::SOURCE_EMAIL)->toBe('email');

    $request = new CheckSpamRequest('body', CheckSpamRequest::SOURCE_EMAIL);

    expect($request->toArray()['source'])->toBe('email');
});

it('carries raw_message and e-mail headers when supplied', function (): void {
    // Without raw_message the authcheck stage falls back to header-only DKIM,
    // which an attacker can forge by pasting a DKIM-Signature header.
    $request = new CheckSpamRequest(
        content: 'body text',
        source: CheckSpamRequest::SOURCE_EMAIL,
        rawMessage: "From: a@example.com\r\nSubject: hi\r\n\r\nbody text",
        headers: ['From' => 'a@example.com', 'Subject' => 'hi'],
    );

    expect($request->toArray())->toBe([
        'content' => 'body text',
        'source' => 'email',
        'raw_message' => "From: a@example.com\r\nSubject: hi\r\n\r\nbody text",
        'headers' => ['From' => 'a@example.com', 'Subject' => 'hi'],
    ]);
});

it('truncates content at the size the backend is willing to scan', function (): void {
    // Padding a post past the size the backend can score in time is a
    // deterministic way to make every scan time out and fail open.
    $request = new CheckSpamRequest(str_repeat('x', CheckSpamRequest::MAX_CONTENT_BYTES + 1000));

    $content = $request->toArray()['content'];

    expect($request->isContentTruncated())->toBeTrue()
        ->and($content)->toBeString()
        ->and(strlen((string) $content))->toBe(CheckSpamRequest::MAX_CONTENT_BYTES);
});

it('leaves content below the cap untouched', function (): void {
    $request = new CheckSpamRequest('short body');

    expect($request->isContentTruncated())->toBeFalse()
        ->and($request->toArray()['content'])->toBe('short body');
});

it('keeps valid UTF-8 content byte-for-byte', function (): void {
    $content = 'Zażółć gęślą jaźń — ąęż';
    $long = str_repeat('ą', CheckSpamRequest::MAX_CONTENT_BYTES);

    expect((new CheckSpamRequest($content))->toArray()['content'])->toBe($content)
        ->and((new CheckSpamRequest($long))->toArray()['content'])
        ->toBe(substr($long, 0, CheckSpamRequest::MAX_CONTENT_BYTES));
});

it('repairs invalid UTF-8 before cutting content to the limit', function (): void {
    $inputs = [
        'invalid byte at the limit' => str_repeat('a', CheckSpamRequest::MAX_CONTENT_BYTES - 1) . "\xE9",
        'long invalid text' => str_repeat("a\xE9", CheckSpamRequest::MAX_CONTENT_BYTES),
    ];

    foreach ($inputs as $name => $raw) {
        $request = new CheckSpamRequest($raw);
        $content = $request->toArray()['content'];
        $decoded = json_decode(
            (string) json_encode(['content' => $content], JSON_INVALID_UTF8_SUBSTITUTE),
            true,
        );

        expect(mb_check_encoding($content, 'UTF-8'))->toBeTrue($name)
            ->and(strlen($content))->toBeLessThanOrEqual(CheckSpamRequest::MAX_CONTENT_BYTES)
            ->and($decoded['content'])->toBeString()
            ->and(strlen($decoded['content']))->toBeLessThanOrEqual(CheckSpamRequest::MAX_CONTENT_BYTES);
    }
});

it('omits disabled_checks by default and when the list is empty', function (): void {
    expect((new CheckSpamRequest('hi'))->toArray())->toBe(['content' => 'hi', 'source' => 'generic'])
        ->and((new CheckSpamRequest('hi', disabledChecks: []))->toArray())
        ->toBe(['content' => 'hi', 'source' => 'generic']);
});

it('exposes the supported disabled check names', function (): void {
    expect(CheckSpamRequest::CHECK_RBL)->toBe('rbl')
        ->and(CheckSpamRequest::CHECK_AI)->toBe('ai')
        ->and(CheckSpamRequest::SUPPORTED_DISABLED_CHECKS)->toBe(['rbl', 'ai']);
});

it('serialises disabled_checks for rbl, ai and both', function (array $checks): void {
    $request = new CheckSpamRequest('hi', disabledChecks: $checks);

    expect($request->toArray())->toBe([
        'content' => 'hi',
        'source' => 'generic',
        'disabled_checks' => $checks,
    ]);
})->with([
    'rbl' => [['rbl']],
    'ai' => [['ai']],
    'both' => [['rbl', 'ai']],
]);

it('rejects an unsupported disabled check', function (string $value): void {
    expect(fn () => new CheckSpamRequest('hi', disabledChecks: [$value]))
        ->toThrow(InvalidArgumentException::class);
})->with(['unknown' => ['bayes'], 'wrong case' => ['RBL'], 'empty' => ['']]);

it('rejects a duplicate disabled check', function (): void {
    expect(fn () => new CheckSpamRequest('hi', disabledChecks: ['rbl', 'rbl']))
        ->toThrow(InvalidArgumentException::class);
});

it('omits signals by default and when every signal is omitted', function (): void {
    expect((new CheckSpamRequest('hi'))->toArray())->toBe(['content' => 'hi', 'source' => 'generic'])
        ->and((new CheckSpamRequest('hi', signals: new ClientSignals()))->toArray())
        ->toBe(['content' => 'hi', 'source' => 'generic']);
});

it('serialises signals, keeping an explicit false and zero', function (): void {
    $signals = new ClientSignals(
        honeypotFilled: false,
        fillTimeMs: 0,
        accountAgeSeconds: 0,
        priorPosts: 0,
        postsLastHour: 0,
        linkCount: 0,
    );

    expect($signals->isEmpty())->toBeFalse()
        ->and((new CheckSpamRequest('hi', signals: $signals))->toArray())->toBe([
            'content' => 'hi',
            'source' => 'generic',
            'signals' => [
                'honeypot_filled' => false,
                'fill_time_ms' => 0,
                'account_age_seconds' => 0,
                'prior_posts' => 0,
                'posts_last_hour' => 0,
                'link_count' => 0,
            ],
        ]);
});

it('serialises only the signals that were provided', function (): void {
    $signals = new ClientSignals(honeypotFilled: true, fillTimeMs: 4200, linkCount: 3);

    expect((new CheckSpamRequest('hi', signals: $signals))->toArray()['signals'])->toBe([
        'honeypot_filled' => true,
        'fill_time_ms' => 4200,
        'link_count' => 3,
    ]);
});

it('sends out-of-range whole numbers for the backend to treat as unknown', function (): void {
    // The backend treats a whole number outside the range as unknown and
    // emits no symbol; it is never a validation error, so the SDK passes it on.
    $signals = new ClientSignals(priorPosts: -1, linkCount: 10001);

    expect((new CheckSpamRequest('hi', signals: $signals))->toArray()['signals'])->toBe([
        'prior_posts' => -1,
        'link_count' => 10001,
    ]);
});
