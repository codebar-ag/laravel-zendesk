<?php

use CodebarAg\Zendesk\Tests\Fixtures\ZendeskFixture;
use Saloon\Data\RecordedResponse;
use Saloon\Helpers\Storage;

function storeFixture(array $headers, array $body): array
{
    $directory = sys_get_temp_dir().'/laravel-zendesk-fixtures-'.uniqid();
    mkdir($directory);

    new ZendeskFixture('redaction', new Storage($directory, true))
        ->store(new RecordedResponse(200, $headers, json_encode($body)));

    $stored = json_decode(file_get_contents($directory.'/redaction.json'), true);

    unlink($directory.'/redaction.json');
    rmdir($directory);

    return ['headers' => $stored['headers'], 'body' => json_decode($stored['data'], true)];
}

it('redacts oauth tokens', function () {
    $stored = storeFixture([], [
        'access_token' => 'real-access-token',
        'refresh_token' => 'real-refresh-token',
        'token_type' => 'bearer',
        'expires_in' => 1800,
    ]);

    expect($stored['body'])->toBe([
        'access_token' => 'redacted-access-token',
        'refresh_token' => 'redacted-refresh-token',
        'token_type' => 'bearer',
        'expires_in' => 1800,
    ]);
});

it('redacts personal data and keeps nulls', function () {
    $stored = storeFixture([], [
        'ticket' => [
            'subject' => 'Contact jane.doe@acme.ch please',
            'via' => ['source' => ['from' => ['name' => 'Jane Doe', 'address' => 'jane.doe@acme.ch'], 'to' => ['name' => null]]],
            'requester' => ['email' => 'jane.doe@acme.ch', 'phone' => '+41 79 000 00 00'],
        ],
    ]);

    expect($stored['body']['ticket'])->toBe([
        'subject' => 'Contact redacted@example.com please',
        'via' => ['source' => ['from' => ['name' => 'Redacted', 'address' => 'redacted@example.com'], 'to' => ['name' => null]]],
        'requester' => ['email' => 'redacted@example.com', 'phone' => 'REDACTED'],
    ]);
});

it('redacts cookies and tracing headers', function () {
    $stored = storeFixture([
        'Set-Cookie' => ['_zendesk_cookie=secret; path=/'],
        'x-request-id' => ['abc'],
        'Content-Type' => 'application/json',
    ], ['ok' => true]);

    expect($stored['headers'])->toBe([
        'Set-Cookie' => 'REDACTED',
        'x-request-id' => 'REDACTED',
        'Content-Type' => 'application/json',
    ]);
});

it('replaces the real subdomain with the test subdomain', function () {
    putenv('ZENDESK_SUBDOMAIN=acme-real');

    try {
        $stored = storeFixture(['Location' => 'https://acme-real.zendesk.com/api/v2/tickets/1.json'], [
            'url' => 'https://acme-real.zendesk.com/api/v2/tickets/1.json',
        ]);
    } finally {
        putenv('ZENDESK_SUBDOMAIN');
    }

    expect($stored['body']['url'])->toBe('https://codebar-zendesk.zendesk.com/api/v2/tickets/1.json')
        ->and($stored['headers']['Location'])->toBe('https://codebar-zendesk.zendesk.com/api/v2/tickets/1.json');
});

it('redacts everything that identifies the recorded account', function () {
    putenv('ZENDESK_TEST_TAG=acme_test');
    putenv('ZENDESK_TEST_SUBJECT_PREFIX=[ACME TEST]');

    try {
        $stored = storeFixture(['location' => 'https://x.zendesk.com/api/v2/tickets/51977.json'], [
            'ticket' => [
                'url' => 'https://x.zendesk.com/api/v2/tickets/51977.json',
                'id' => 51977,
                'subject' => '[ACME TEST] laravel-zendesk test ticket',
                'requester_id' => 123,
                'assignee_id' => null,
                'organization_id' => 456,
                'group_id' => 789,
                'brand_id' => 321,
                'ticket_form_id' => 654,
                'custom_status_id' => 987,
                'encoded_id' => 'ABC-123',
                'tags' => ['acme_test', 'acme_internal'],
                'custom_fields' => [['id' => 1, 'value' => 'secret']],
                'fields' => [['id' => 1, 'value' => 'secret']],
            ],
            'audit' => [
                'id' => 555,
                'ticket_id' => 51977,
                'author_id' => 123,
                'metadata' => ['system' => ['ip_address' => '198.51.100.7', 'location' => 'Basel', 'latitude' => 47.5, 'longitude' => 7.5]],
                'events' => [['type' => 'Comment', 'attachments' => [['id' => 9, 'content_url' => 'https://x.zendesk.com/attachments/token/AbC123/?name=test.png']]]],
            ],
        ]);
    } finally {
        putenv('ZENDESK_TEST_TAG');
        putenv('ZENDESK_TEST_SUBJECT_PREFIX');
    }

    expect($stored['headers']['location'])->toBe('https://x.zendesk.com/api/v2/tickets/1.json')
        ->and($stored['body']['ticket'])->toBe([
            'url' => 'https://x.zendesk.com/api/v2/tickets/1.json',
            'id' => 1,
            'subject' => 'laravel-zendesk test ticket',
            'requester_id' => 1001,
            'assignee_id' => null,
            'organization_id' => 2001,
            'group_id' => 3001,
            'brand_id' => 4001,
            'ticket_form_id' => 5001,
            'custom_status_id' => 6001,
            'encoded_id' => 'REDACTED',
            'tags' => ['laravel-zendesk-test'],
            'custom_fields' => [],
            'fields' => [],
        ])
        ->and($stored['body']['audit'])->toBe([
            'id' => 555,
            'ticket_id' => 1,
            'author_id' => 1001,
            'metadata' => ['system' => ['ip_address' => '203.0.113.1', 'location' => 'Redacted', 'latitude' => 0, 'longitude' => 0]],
            'events' => [['type' => 'Comment', 'attachments' => [['id' => 9, 'content_url' => 'https://x.zendesk.com/attachments/token/REDACTED/?name=test.png']]]],
        ]);
});

it('keeps only the comment of a ticket audit', function () {
    $stored = storeFixture([], ['audit' => ['events' => [
        ['id' => 1, 'type' => 'Comment', 'body' => 'Hello'],
        ['id' => 2, 'type' => 'Create', 'field_name' => 'group_id', 'value' => '8863014245917'],
        ['id' => 3, 'type' => 'Change', 'field_name' => 'tags', 'value' => ['internal_tag']],
    ]]]);

    expect($stored['body']['audit']['events'])->toBe([['id' => 1, 'type' => 'Comment', 'body' => 'Hello']]);
});

it('redacts ticket counts and upload tokens', function () {
    expect(storeFixture([], ['count' => ['value' => 5710, 'refreshed_at' => null]])['body']['count']['value'])->toBe(2)
        ->and(storeFixture([], ['tickets' => [['id' => 7, 'tags' => ['other']]], 'count' => 5710])['body'])->toBe([
            'tickets' => [['id' => 1, 'tags' => []]],
            'count' => 2,
        ])
        ->and(storeFixture([], ['upload' => ['token' => 'real-upload-token']])['body']['upload']['token'])->toBe('redacted-upload-token');
});

it('only records against the live api when enabled', function () {
    putenv('ZENDESK_RECORD_FIXTURES=true');
    expect(ZendeskFixture::recording())->toBeTrue()
        ->and(new ZendeskFixture('anything')->getMockResponse())->toBeNull();

    putenv('ZENDESK_RECORD_FIXTURES');
    expect(ZendeskFixture::recording())->toBeFalse();
});
