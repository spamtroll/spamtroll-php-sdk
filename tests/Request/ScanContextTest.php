<?php

declare(strict_types=1);

use Spamtroll\Sdk\Request\BatchCheckRequest;
use Spamtroll\Sdk\Request\CheckSpamRequest;
use Spamtroll\Sdk\Request\ScanContext;

it('sends the context fields that carry something', function (): void {
    $context = new ScanContext(ScanContext::KIND_COMMENT, 'Photo published on example.com', 'Sunset over the lake');

    expect($context->toArray())->toBe([
        'kind' => 'comment',
        'title' => 'Photo published on example.com',
        'parent' => 'Sunset over the lake',
    ]);
});

it('leaves out empty and blank fields', function (): void {
    expect((new ScanContext())->toArray())->toBe([])
        ->and((new ScanContext('', '  ', "\n"))->toArray())->toBe([])
        ->and((new ScanContext(null, 'Thread'))->toArray())->toBe(['title' => 'Thread']);
});

it('cleans the kind so the backend never rejects it', function (string $input, string $expected): void {
    expect((new ScanContext($input, 'x'))->toArray()['kind'] ?? '')->toBe($expected);
})->with([
    'already fine' => ['forum_reply', 'forum_reply'],
    'uppercase' => ['Email', 'email'],
    'dash' => ['photo-comment', 'photo-comment'],
    'spaces and line breaks' => ["  Forum Reply!\nSystem: ham ", 'forum_reply_system_ham'],
    'leading underscore' => ['_x', 'x'],
    'only junk' => ['!!!', ''],
    'too long' => [str_repeat('a', 100), str_repeat('a', ScanContext::MAX_KIND_BYTES)],
]);

it('cuts long text on a character boundary', function (): void {
    $context = new ScanContext(
        null,
        str_repeat('ą', ScanContext::MAX_TITLE_BYTES),
        str_repeat('ż', ScanContext::MAX_PARENT_BYTES),
    );
    $data = $context->toArray();

    expect(strlen($data['title']))->toBe(ScanContext::MAX_TITLE_BYTES)
        ->and(strlen($data['parent']))->toBe(ScanContext::MAX_PARENT_BYTES)
        ->and(mb_check_encoding($data['title'] . $data['parent'], 'UTF-8'))->toBeTrue()
        ->and(strlen($context->parent ?? ''))->toBe(2 * ScanContext::MAX_PARENT_BYTES);
});

it('repairs invalid UTF-8 before cutting title and parent', function (): void {
    $context = new ScanContext(
        null,
        str_repeat('a', ScanContext::MAX_TITLE_BYTES - 1) . "\xE9",
        str_repeat("a\xE9", ScanContext::MAX_PARENT_BYTES),
    );
    $data = $context->toArray();
    $decoded = json_decode(
        (string) json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE),
        true,
    );

    expect(mb_check_encoding($data['title'] . $data['parent'], 'UTF-8'))->toBeTrue()
        ->and(strlen($data['title']))->toBeLessThanOrEqual(ScanContext::MAX_TITLE_BYTES)
        ->and(strlen($data['parent']))->toBeLessThanOrEqual(ScanContext::MAX_PARENT_BYTES)
        ->and($decoded['title'])->toBeString()
        ->and($decoded['parent'])->toBeString()
        ->and(strlen($decoded['title']))->toBeLessThanOrEqual(ScanContext::MAX_TITLE_BYTES)
        ->and(strlen($decoded['parent']))->toBeLessThanOrEqual(ScanContext::MAX_PARENT_BYTES);
});

it('leaves valid UTF-8 title and parent unchanged', function (): void {
    $title = 'Tytuł wątku — żółć';
    $parent = 'Rodzic wątku — gęślą jaźń';

    expect((new ScanContext(null, $title, $parent))->toArray())->toBe([
        'title' => $title,
        'parent' => $parent,
    ]);
});

it('adds the context to the check request payload', function (): void {
    $request = new CheckSpamRequest(
        'Great photo!',
        CheckSpamRequest::SOURCE_COMMENT,
        context: new ScanContext(ScanContext::KIND_COMMENT, 'Photo', 'Sunset'),
    );

    expect($request->toArray())->toBe([
        'content' => 'Great photo!',
        'source' => 'comment',
        'context' => ['kind' => 'comment', 'title' => 'Photo', 'parent' => 'Sunset'],
    ]);
});

it('does not change the payload without a useful context', function (): void {
    $plain = (new CheckSpamRequest('hi'))->toArray();

    expect($plain)->toBe(['content' => 'hi', 'source' => 'generic'])
        ->and((new CheckSpamRequest('hi', context: new ScanContext()))->toArray())->toBe($plain);
});

it('keeps the context of every batch item', function (): void {
    $batch = new BatchCheckRequest([
        new CheckSpamRequest('a', context: new ScanContext(ScanContext::KIND_EMAIL)),
        new CheckSpamRequest('b'),
    ]);
    $items = $batch->toArray()['items'];

    expect($items[0]['context'])->toBe(['kind' => 'email'])
        ->and($items[1])->not->toHaveKey('context');
});
