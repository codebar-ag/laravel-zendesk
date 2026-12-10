<?php

namespace CodebarAg\Zendesk\Tests\Fixtures;

use Saloon\Data\RecordedResponse;
use Saloon\Http\Faking\Fixture;
use Saloon\Http\Faking\MockResponse;

/**
 * Replays recorded Zendesk responses. With ZENDESK_RECORD_FIXTURES=true every request is sent to
 * the live API and the fixture is overwritten. Secrets and personal data are redacted before saving.
 */
class ZendeskFixture extends Fixture
{
    public const string SUBDOMAIN = 'codebar-zendesk';

    public const string TEST_TAG = 'laravel-zendesk-test';

    public const int TICKET_ID = 1;

    public const int TICKET_COUNT = 2;

    public static function env(string $name): ?string
    {
        $value = getenv($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    public static function recording(): bool
    {
        return filter_var(getenv('ZENDESK_RECORD_FIXTURES'), FILTER_VALIDATE_BOOL);
    }

    public static function exists(string $name): bool
    {
        return is_file(__DIR__.'/Saloon/'.$name.'.json');
    }

    public function getMockResponse(): ?MockResponse
    {
        return self::recording() ? null : parent::getMockResponse();
    }

    /**
     * Header names (case-insensitive) whose values are replaced. Saloon's own header redaction
     * skips array values, which is how real responses store headers, so beforeSave() handles them.
     *
     * @return array<string, string>
     */
    protected function redactedHeaders(): array
    {
        return [
            'Set-Cookie' => 'REDACTED',
            'Report-To' => 'REDACTED',
            'NEL' => 'REDACTED',
            'CF-RAY' => 'REDACTED',
            'x-request-id' => 'REDACTED',
            'x-zendesk-origin-server' => 'REDACTED',
        ];
    }

    protected function defineSensitiveJsonParameters(): array
    {
        return [
            'access_token' => 'redacted-access-token',
            'refresh_token' => fn (mixed $value) => $value === null ? null : 'redacted-refresh-token',
            'email' => fn (mixed $value) => $value === null ? null : 'redacted@example.com',
            'name' => fn (mixed $value) => $value === null ? null : 'Redacted',
            'phone' => fn (mixed $value) => $value === null ? null : 'REDACTED',
            // Upload tokens, and where the recording was made from.
            'token' => 'redacted-upload-token',
            'ip_address' => '203.0.113.1',
            'location' => 'Redacted',
            'latitude' => 0,
            'longitude' => 0,
            // Ids of users, groups and settings of the recorded account.
            'requester_id' => self::fakeId(1001),
            'submitter_id' => self::fakeId(1001),
            'author_id' => self::fakeId(1001),
            'assignee_id' => self::fakeId(1002),
            'organization_id' => self::fakeId(2001),
            'group_id' => self::fakeId(3001),
            'brand_id' => self::fakeId(4001),
            'ticket_form_id' => self::fakeId(5001),
            'custom_status_id' => self::fakeId(6001),
            'ticket_id' => self::TICKET_ID,
            'encoded_id' => 'REDACTED',
        ];
    }

    protected function defineSensitiveRegexPatterns(): array
    {
        $patterns = [
            '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/' => 'redacted@example.com',
            // Attachment download links work without authentication.
            '#attachments\\\\?/token\\\\?/[A-Za-z0-9]+#' => 'attachments/token/REDACTED',
            // Ticket numbers show how many tickets the recorded account has.
            '#tickets\\\\?/\d+#' => 'tickets/'.self::TICKET_ID,
        ];

        $subdomain = getenv('ZENDESK_SUBDOMAIN');

        if (is_string($subdomain) && $subdomain !== '' && $subdomain !== self::SUBDOMAIN) {
            $patterns['/\b'.preg_quote($subdomain, '/').'\.zendesk\.com/i'] = self::SUBDOMAIN.'.zendesk.com';
        }

        // Account specific markers for the recorded test tickets are replaced with the neutral defaults.
        if (($prefix = self::env('ZENDESK_TEST_SUBJECT_PREFIX')) !== null) {
            $patterns['/'.preg_quote($prefix, '/').'\s*/'] = '';
        }

        if (($tag = self::env('ZENDESK_TEST_TAG')) !== null && $tag !== self::TEST_TAG) {
            $patterns['/\b'.preg_quote($tag, '/').'\b/'] = self::TEST_TAG;
        }

        return $patterns;
    }

    /**
     * Keeps null (e.g. an unassigned ticket) and replaces every real id with a fixed one.
     */
    protected static function fakeId(int $id): \Closure
    {
        return fn (mixed $value): ?int => $value === null ? null : $id;
    }

    /**
     * Redacts what the key based rules cannot reach: lists, and values whose key is too generic.
     *
     * @param  array<mixed>  $body
     * @return array<mixed>
     */
    protected function redactBody(array $body): array
    {
        if (is_array($body['count'] ?? null) && array_key_exists('value', $body['count'])) {
            $body['count']['value'] = self::TICKET_COUNT;
        } elseif (is_int($body['count'] ?? null)) {
            $body['count'] = self::TICKET_COUNT;
        }

        if (is_array($body['ticket'] ?? null)) {
            $body['ticket'] = $this->redactTicket($body['ticket']);
        }

        // The audit lists every change the account's triggers made, with real ids and tags. Only the comment is kept.
        if (is_array($body['audit']['events'] ?? null)) {
            $body['audit']['events'] = array_values(array_filter(
                $body['audit']['events'],
                fn (mixed $event): bool => is_array($event) && ($event['type'] ?? null) === 'Comment',
            ));
        }

        if (is_array($body['tickets'] ?? null)) {
            $body['tickets'] = array_map(
                fn (mixed $ticket): mixed => is_array($ticket) ? $this->redactTicket($ticket) : $ticket,
                $body['tickets'],
            );
        }

        return $body;
    }

    /**
     * @param  array<mixed>  $ticket
     * @return array<mixed>
     */
    protected function redactTicket(array $ticket): array
    {
        if (array_key_exists('id', $ticket)) {
            $ticket['id'] = self::TICKET_ID;
        }

        // Custom fields describe how the recorded account is set up.
        foreach (['custom_fields', 'fields'] as $key) {
            if (array_key_exists($key, $ticket)) {
                $ticket[$key] = [];
            }
        }

        // Triggers of the recorded account add their own tags. Only the test tag is kept.
        if (is_array($ticket['tags'] ?? null)) {
            $ticket['tags'] = array_values(array_intersect($ticket['tags'], [self::TEST_TAG, self::env('ZENDESK_TEST_TAG')]))
                ? [self::TEST_TAG]
                : [];
        }

        return $ticket;
    }

    protected function beforeSave(RecordedResponse $recordedResponse): RecordedResponse
    {
        $body = is_string($recordedResponse->data) ? json_decode($recordedResponse->data, true) : null;

        if (is_array($body)) {
            $recordedResponse->data = json_encode($this->redactBody($body), JSON_THROW_ON_ERROR);
        }

        $redacted = array_change_key_case($this->redactedHeaders(), CASE_LOWER);

        foreach ($recordedResponse->headers as $name => $value) {
            if (array_key_exists(strtolower((string) $name), $redacted)) {
                $recordedResponse->headers[$name] = $redacted[strtolower((string) $name)];
            }
        }

        // The regex patterns only run on the body, headers can contain the host as well.
        $patterns = $this->defineSensitiveRegexPatterns();

        array_walk_recursive($recordedResponse->headers, function (mixed &$value) use ($patterns): void {
            if (is_string($value)) {
                $value = preg_replace(array_keys($patterns), array_values($patterns), $value);
            }
        });

        return $recordedResponse;
    }
}
