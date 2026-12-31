# Usage

The SDK exposes a single entry point: `Spamtroll\Sdk\Client`. Every
operation goes through it.

## Quick start

```php
use Spamtroll\Sdk\Client;
use Spamtroll\Sdk\Request\CheckSpamRequest;

$client = new Client('your-api-key');

$response = $client->checkSpamOrHam(new CheckSpamRequest(
    content: $commentBody,
    source: CheckSpamRequest::SOURCE_COMMENT,
    ipAddress: $_SERVER['REMOTE_ADDR'] ?? null,
    username: $authorName,
    email: $authorEmail,
));

if ($response->wasSkipped()) {
    // No verdict — API unreachable, quota exhausted, rate limited.
    // Let the content through and log why.
    error_log('spamtroll: skipped (' . $response->getSkipReason() . ') ' . ($response->error ?? ''));
} elseif ($response->shouldBlock()) {
    // Server verdict: blocked.
} elseif ($response->shouldModerate()) {
    // Server verdict: suspicious — send to the moderation queue.
}
```

`checkSpamOrHam()` **never throws**. Whatever goes wrong — no API key,
DNS failure, timeout, 401, 5xx, quota exhausted, a captive portal
answering with HTML — you get a `CheckSpamResponse` that reports
`wasSkipped() === true` and `shouldBlock() === false`.

That is the whole point: **only a successful scan can produce a blocking
verdict**. An integration written against this method cannot fail closed
by forgetting a `catch`.

`checkSpam()` still exists and still throws, for callers that want to
handle the exception hierarchy themselves. If you use it, catch
`\Throwable` and let the content through — see
[ERROR_HANDLING.md](ERROR_HANDLING.md).

## With a custom configuration

```php
use Spamtroll\Sdk\Client;
use Spamtroll\Sdk\ClientConfig;

$client = new Client(
    apiKey: 'your-api-key',
    config: new ClientConfig(
        timeout: 3,
        maxRetries: 2,
        retryBaseDelayMs: 250,
        totalBudgetMs: 6000,
        userAgent: 'my-plugin/1.2.3 spamtroll-php-sdk/' . \Spamtroll\Sdk\Version::VERSION,
        scoreDenominator: 30.0,
    ),
);
```

See [CONFIGURATION.md](CONFIGURATION.md) for what every field does, the
worst-case latency each preset implies, and when to deviate.

## With a custom HTTP transport

```php
use Spamtroll\Sdk\Client;

$client = new Client(
    apiKey: 'your-api-key',
    http: $myHttpAdapter, // implements HttpClientInterface
);
```

This is the integration point for WordPress (`wp_remote_*`) and IPS
(`\IPS\Http\Url`). See [HTTP_ADAPTERS.md](HTTP_ADAPTERS.md) for the
contract — including the rule that adapters must never follow redirects —
and reference implementations.

## All Client methods

| Method | Returns | What it does |
|---|---|---|
| `checkSpamOrHam(CheckSpamRequest)` | `CheckSpamResponse` | **The method integrations should call.** Submits content to `/scan/check` and never throws; every failure becomes a skipped, non-blocking response. |
| `checkSpam(CheckSpamRequest)` | `CheckSpamResponse` | Same call, but throws on anything that prevents a verdict. Wrap it in `try/catch (\Throwable)`. |
| `checkBatchOrHam(BatchCheckRequest)` | `BatchCheckResponse` | Scans up to 100 items in one call to `/scan/batch`. Never throws; every failure becomes skipped, non-blocking results. |
| `checkBatch(BatchCheckRequest)` | `BatchCheckResponse` | Same call, but throws on anything that stops the call. |
| `trySubmitFeedback(FeedbackRequest)` | `Response` | Sends a moderator's correction to `/scan/feedback`. Never throws. |
| `submitFeedback(FeedbackRequest)` | `Response` | Same call, throwing variant. |
| `testConnection()` | `Response` | Hits `/scan/status` with a GET. For admin "Test Connection" buttons. Throws — an invalid key must be reported, not swallowed, so wrap it. |
| `isConfigured()` | `bool` | True if the API key is non-empty. Cheap, no network. |
| `getConfig()` | `ClientConfig` | The active configuration object. |

There is no account-usage method. The backend has no usage endpoint
reachable with an API key — `/api/v1/billing/usage` requires a JWT. The
only quota information an integration can see is the `usage` block inside
a 402 response, available through `getQuotaUsage()`.

## CheckSpamRequest fields

| Field | Required | Notes |
|---|---|---|
| `content` | yes | Plain-text body. Strip HTML before passing. Truncated to 64 KiB (`MAX_CONTENT_BYTES`); `isContentTruncated()` tells you when that happened. |
| `source` | yes (default `generic`) | See the table below. It changes how the backend scores the content, so getting it right matters. |
| `ipAddress` | **strongly recommended** | The author's IP. Without it, current backends skip the IP-based checks. Older backends substitute the IP the request came from (your own web server), which scores your server instead of the author. |
| `username` | no | Author display name. Used by the registration stage. |
| `email` | no | Author email. Used for blocklist correlation. |
| `rawMessage` | mail integrations: yes | The full RFC 822 message, **byte for byte** — no CRLF normalisation, no header rewriting. This is what enables real cryptographic DKIM verification. Without it the auth stage falls back to header-only checking, which an attacker defeats by pasting any `DKIM-Signature` header. |
| `context` | no | A `ScanContext` that says what the content replies to or belongs to. See [Context](#context). |
| `headers` | mail integrations: recommended | E-mail headers (`From`, `Subject`, `List-Id`, `Authentication-Results`, …) as a `array<string, string>`. These are message headers, not HTTP headers. |
| `disabledChecks` | no | List of checks to skip for this scan. Use `CHECK_RBL` (`rbl`) and/or `CHECK_AI` (`ai`). Other values and duplicates throw `InvalidArgumentException`. Empty (the default) keeps every check on, and the field is not sent. |
| `signals` | no | A `ClientSignals` object with declared form and account context. See [Form and account signals](#form-and-account-signals). |

### Skipping checks

Pass `disabledChecks` to skip a check for one scan. For example, to skip
the AI check for a trusted source:

```php
new CheckSpamRequest(
    content: $text,
    source: CheckSpamRequest::SOURCE_COMMENT,
    ipAddress: $ip,
    disabledChecks: [CheckSpamRequest::CHECK_AI],
);
```

It is sent as `disabled_checks`. Batch items support it too, because each
item is a `CheckSpamRequest`.

### Context

A short reply can be fine in one place and spam in another. "Thanks, that worked!" under a real question is normal, but the same words under a thread about something else are not. Pass a `ScanContext` to tell the backend what the content belongs to:

```php
use Spamtroll\Sdk\Request\CheckSpamRequest;
use Spamtroll\Sdk\Request\ScanContext;

$request = new CheckSpamRequest(
    content: $post->body,
    source: CheckSpamRequest::SOURCE_FORUM,
    ipAddress: $post->ip,
    context: new ScanContext(
        kind: ScanContext::KIND_FORUM_REPLY,
        title: $thread->title,
        parent: $thread->firstPost, // or the post being answered
    ),
);
```

| Field | Limit | Notes |
|---|---|---|
| `kind` | 32 bytes | A short lowercase word: `forum_reply`, `comment`, `email` (constants `KIND_*`). Other characters become an underscore. |
| `title` | 500 bytes | The thread, the item or the e-mail subject, for example "Photo published on example.com". |
| `parent` | 8 KiB | The text being replied to: the first post of a thread, the post the author answers, or the description of the commented item. |

All fields are optional. The SDK repairs invalid UTF-8 and cuts long values to the limits on a character boundary, so a long thread never makes a scan fail. Only the AI stage reads the context, and only when the other checks cannot decide. It is a hint: it never makes spam safe, and the text is treated as untrusted like `content`. It needs a backend that supports it; an older backend ignores the field.

### Form and account signals

```php
use Spamtroll\Sdk\Request\ClientSignals;

new CheckSpamRequest(
    content: $text,
    source: CheckSpamRequest::SOURCE_COMMENT,
    ipAddress: $ip,
    signals: new ClientSignals(
        honeypotFilled: false,
        fillTimeMs: 4200,
        priorPosts: 0,
    ),
);
```

| Property | Sent as | Meaning |
|---|---|---|
| `honeypotFilled` | `honeypot_filled` | The hidden honeypot field was filled in. |
| `fillTimeMs` | `fill_time_ms` | Milliseconds from form render to submit (0–86400000). |
| `accountAgeSeconds` | `account_age_seconds` | Age of the account in seconds (0–3153600000). |
| `priorPosts` | `prior_posts` | Earlier posts by the author (0–10000000). |
| `postsLastHour` | `posts_last_hour` | Posts in the last hour, not counting this one (0–10000). |
| `linkCount` | `link_count` | Links in the content (0–10000). |

Leave a property `null` when you do not know the value; `false` and `0` are
real values and are sent. The backend currently records these as `CLIENT_*`
symbols with weight 0, so they do not change the score or the verdict.

### Source constants

| Constant | Value | Effect on the backend |
|---|---|---|
| `SOURCE_EMAIL` | `email` | Switches RETVec to the **e-mail** model. Mail integrations must use this; anything else gets the web model and a systematically shifted classification. |
| `SOURCE_REGISTRATION` | `registration` | Skips content analysis, RETVec and Bayes, and skips the AI stage entirely. |
| `SOURCE_COMMENT` | `comment` | Web model, full pipeline. |
| `SOURCE_FORUM` | `forum` | Web model, full pipeline. |
| `SOURCE_CONTACT_FORM` | `contact_form` | Web model, full pipeline. |
| `SOURCE_MESSAGE` | `message` | Web model. Not branched on by the backend today; may drive per-source symbol weights. |
| `SOURCE_GENERIC` | `generic` | Default. Same as above. |

`CheckSpamRequest::toArray()` returns the canonical wire format —
`content`, `source`, plus any non-empty optional fields. Empty optional
fields are *omitted*, not sent as empty strings.

## Scanning many items at once

Use a batch when you have a pile of content to check, for example old
comments or a mail import. One batch takes up to 100 items.

```php
use Spamtroll\Sdk\Request\BatchCheckRequest;
use Spamtroll\Sdk\Request\CheckSpamRequest;

$batch = new BatchCheckRequest([
    new CheckSpamRequest('first comment', CheckSpamRequest::SOURCE_COMMENT, '203.0.113.5'),
    new CheckSpamRequest('second comment', CheckSpamRequest::SOURCE_COMMENT, '203.0.113.6'),
]);

foreach ($client->checkBatchOrHam($batch)->getResults() as $i => $result) {
    if ($result->shouldBlock()) {
        // Item $i was sent as the ($i + 1)th item of the batch.
    }
}
```

`getResults()` always has one `CheckSpamResponse` for each item, in the
order you sent them. The same fail-open rule applies to each one: if the
call fails, or the backend could not scan one item, that result has
`wasSkipped() === true` and `shouldBlock() === false`.

Good to know:

- `new BatchCheckRequest([...])` throws `InvalidArgumentException` for an
  empty list, more than 100 items, or an item that is not a `CheckSpamRequest`.
  This is a coding mistake, so it is not swallowed.
- The backend counts the whole batch as one scan for the scan quota.
- The backend refuses a batch where content and raw messages together
  are more than 2 MB. You get a 422 and every result is skipped.
  Split the batch into smaller ones.

## Moderator feedback

When a human overrules a verdict, tell the backend. This is the only
route by which a wrong classification is corrected, and a `spam` label
also trains the platform's Bayes classifier.

```php
use Spamtroll\Sdk\Request\FeedbackRequest;

// $submissionId came from CheckSpamResponse::getSubmissionId().
$result = $client->trySubmitFeedback(
    FeedbackRequest::spam($submissionId, 'moderator marked as spam'),
);

if (!$result->success) {
    error_log('spamtroll: feedback not recorded — ' . ($result->error ?? ''));
}
```

`getSubmissionId()` can be `null`: the field is `omitempty`, and the
backend still answers 200 when it could not persist the submission.
Store it when it is there, and hide the "report" button when it is not.

Backend limits worth knowing before you wire this to a bulk action. The numbers
are on the [FAQ](https://spamtroll.io/faq#limits); the daily one depends on your plan:

| Limit | Value | Response |
|---|---|---|
| Rate limiter | Per API key, per minute | 429 |
| Scan quota | Per platform per day; depends on the plan | 429, `error.code = RATE_LIMITED` |
| Unknown submission, or one owned by another platform | — | **404**, not 403 |
| `correct_label` other than `spam` / `ham` | — | 422 |

## Reading the response

See [RESPONSE_SCHEMA.md](RESPONSE_SCHEMA.md) for every getter, why
`getStatus()` is the verdict and `getSpamScore()` is not, and the
envelope handling.
