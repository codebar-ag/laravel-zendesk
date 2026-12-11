<?php

use CodebarAg\Zendesk\Auth\OAuthCredentials;
use CodebarAg\Zendesk\Auth\ZendeskOAuthConnector;
use CodebarAg\Zendesk\Exceptions\ZendeskConfigurationException;
use CodebarAg\Zendesk\Facades\Zendesk;
use CodebarAg\Zendesk\Requests\CountTicketsRequest;
use CodebarAg\Zendesk\Requests\OAuth\CreateAccessTokenRequest;
use CodebarAg\Zendesk\Requests\OAuth\ExchangeAuthorizationCodeRequest;
use CodebarAg\Zendesk\Requests\OAuth\RefreshAccessTokenRequest;
use CodebarAg\Zendesk\ZendeskConnector;
use Saloon\Exceptions\InvalidStateException;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Http\Auth\AccessTokenAuthenticator;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\OAuth2\GetUserRequest;

beforeEach(function () {
    config(['zendesk.auth.oauth.redirect_uri' => 'https://app.test/zendesk/callback']);
});

/**
 * @return array<string, string>
 */
function authorizationQuery(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return $query;
}

function userTokenResponse(): MockResponse
{
    return MockResponse::make([
        'access_token' => 'user-access-token',
        'refresh_token' => 'user-refresh-token',
        'token_type' => 'bearer',
        'scope' => 'read write',
        'expires_in' => 1800,
        'refresh_token_expires_in' => 2592000,
    ], 201);
}

it('builds the authorization url from the config', function () {
    $oauth = new ZendeskOAuthConnector;
    $url = $oauth->getAuthorizationUrl();

    expect($url)->toStartWith('https://codebar-zendesk.zendesk.com/oauth/authorizations/new?')
        ->and(authorizationQuery($url))->toBe([
            'response_type' => 'code',
            'scope' => 'read write',
            'client_id' => 'test-client',
            'redirect_uri' => 'https://app.test/zendesk/callback',
            'state' => $oauth->getState(),
        ])
        ->and($oauth->getState())->toBeString()->not->toBeEmpty();
});

it('builds the authorization url from runtime values', function () {
    $oauth = new ZendeskOAuthConnector(
        'acme',
        new OAuthCredentials('acme-client', 'acme-secret', ['tickets:read']),
        'https://acme.test/callback',
    );

    $url = $oauth->getAuthorizationUrl(['tickets:write'], 'my-state');

    expect($url)->toStartWith('https://acme.zendesk.com/oauth/authorizations/new?')
        ->and(authorizationQuery($url))->toMatchArray([
            'scope' => 'tickets:read tickets:write',
            'client_id' => 'acme-client',
            'redirect_uri' => 'https://acme.test/callback',
            'state' => 'my-state',
        ]);
});

it('adds the pkce code challenge to the authorization url', function () {
    // Test vector from RFC 7636, appendix B.
    $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';

    $query = authorizationQuery(new ZendeskOAuthConnector()->withCodeVerifier($verifier)->getAuthorizationUrl());

    expect(ZendeskOAuthConnector::codeChallenge($verifier))->toBe('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM')
        ->and($query['code_challenge'])->toBe('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM')
        ->and($query['code_challenge_method'])->toBe('S256');
});

it('generates code verifiers that are valid for pkce', function () {
    $verifier = ZendeskOAuthConnector::generateCodeVerifier();

    expect($verifier)->toMatch('/^[A-Za-z0-9]{64}$/')
        ->and(ZendeskOAuthConnector::generateCodeVerifier())->not->toBe($verifier);
});

it('throws if no redirect uri is configured', function (?string $redirectUri) {
    config(['zendesk.auth.oauth.redirect_uri' => $redirectUri]);

    new ZendeskOAuthConnector()->getAuthorizationUrl();
})->with([null, ''])->throws(ZendeskConfigurationException::class, 'No OAuth redirect URI provided.');

it('exchanges the authorization code for tokens', function () {
    $mockClient = fakeZendesk([
        ExchangeAuthorizationCodeRequest::class => userTokenResponse(),
    ]);

    $authenticator = new ZendeskOAuthConnector()->getAccessToken('the-code', 'state', 'state');

    $pendingRequest = $mockClient->getLastPendingRequest();

    expect($pendingRequest->getMethod()->value)->toBe('POST')
        ->and($pendingRequest->getUrl())->toBe('https://codebar-zendesk.zendesk.com/oauth/tokens')
        ->and($pendingRequest->headers()->get('Content-Type'))->toBe('application/json')
        ->and($pendingRequest->body()->all())->toBe([
            'grant_type' => 'authorization_code',
            'code' => 'the-code',
            'client_id' => 'test-client',
            'client_secret' => 'test-secret',
            'redirect_uri' => 'https://app.test/zendesk/callback',
            'scope' => 'read write',
        ])
        ->and($authenticator)->toBeInstanceOf(AccessTokenAuthenticator::class)
        ->and($authenticator->getAccessToken())->toBe('user-access-token')
        ->and($authenticator->getRefreshToken())->toBe('user-refresh-token')
        ->and($authenticator->getExpiresAt())->not->toBeNull()
        ->and($authenticator->hasExpired())->toBeFalse();
});

it('sends the pkce code verifier and the token lifetime with the code', function () {
    $mockClient = fakeZendesk([
        ExchangeAuthorizationCodeRequest::class => userTokenResponse(),
    ]);

    new ZendeskOAuthConnector(credentials: new OAuthCredentials('test-client', 'test-secret', 'read', 3600))
        ->withCodeVerifier('the-verifier')
        ->getAccessToken('the-code');

    expect($mockClient->getLastPendingRequest()->body()->all())->toMatchArray([
        'scope' => 'read',
        'code_verifier' => 'the-verifier',
        'expires_in' => 3600,
    ]);
});

it('rejects a callback with the wrong state', function () {
    $mockClient = fakeZendesk();

    expect(fn () => new ZendeskOAuthConnector()->getAccessToken('the-code', 'received', 'expected'))
        ->toThrow(InvalidStateException::class);

    $mockClient->assertNothingSent();
});

it('throws when Zendesk rejects the authorization code', function () {
    fakeZendesk([
        ExchangeAuthorizationCodeRequest::class => MockResponse::make(['error' => 'invalid_grant'], 400),
    ]);

    new ZendeskOAuthConnector()->getAccessToken('expired-code');
})->throws(RequestException::class);

it('refreshes tokens and returns the rotated refresh token', function () {
    $mockClient = fakeZendesk([
        RefreshAccessTokenRequest::class => MockResponse::make([
            'access_token' => 'new-access-token',
            'refresh_token' => 'new-refresh-token',
            'token_type' => 'bearer',
            'expires_in' => 1800,
        ], 201),
    ]);

    $authenticator = new ZendeskOAuthConnector()->refreshAccessToken(
        new AccessTokenAuthenticator('old-access-token', 'old-refresh-token'),
    );

    expect($mockClient->getLastPendingRequest()->body()->all())->toBe([
        'grant_type' => 'refresh_token',
        'refresh_token' => 'old-refresh-token',
        'client_id' => 'test-client',
        'client_secret' => 'test-secret',
        'scope' => 'read write',
    ])
        ->and($authenticator->getAccessToken())->toBe('new-access-token')
        ->and($authenticator->getRefreshToken())->toBe('new-refresh-token');
});

it('fetches the user the token belongs to', function () {
    $mockClient = fakeZendesk([
        GetUserRequest::class => MockResponse::make(['user' => ['id' => 42, 'role' => 'agent']]),
    ]);

    $response = new ZendeskOAuthConnector()->getUser(new AccessTokenAuthenticator('user-access-token'));

    $pendingRequest = $mockClient->getLastPendingRequest();

    expect($response->json('user.id'))->toBe(42)
        ->and($pendingRequest->getUrl())->toBe('https://codebar-zendesk.zendesk.com/api/v2/users/me.json')
        ->and($pendingRequest->headers()->get('Authorization'))->toBe('Bearer user-access-token');
});

it('uses the user token on the api connector without requesting a client credentials token', function () {
    $mockClient = fakeZendesk([
        CountTicketsRequest::class => MockResponse::make(['count' => ['value' => 1, 'refreshed_at' => null]]),
    ]);

    $connector = new ZendeskConnector;
    $connector->authenticate(new AccessTokenAuthenticator('user-access-token', 'user-refresh-token'));
    $connector->send(new CountTicketsRequest);

    expect($mockClient->getLastPendingRequest()->headers()->get('Authorization'))->toBe('Bearer user-access-token');
    $mockClient->assertNotSent(CreateAccessTokenRequest::class);
});

it('creates the oauth connector through the facade', function () {
    expect(Zendesk::oauth())->toBeInstanceOf(ZendeskOAuthConnector::class)
        ->and(Zendesk::oauth('acme')->resolveBaseUrl())->toBe('https://acme.zendesk.com');
});
