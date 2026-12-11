<?php

namespace CodebarAg\Zendesk\Auth;

use CodebarAg\Zendesk\Concerns\ResolvesSubdomain;
use CodebarAg\Zendesk\Exceptions\ZendeskConfigurationException;
use CodebarAg\Zendesk\Requests\OAuth\ExchangeAuthorizationCodeRequest;
use CodebarAg\Zendesk\Requests\OAuth\RefreshAccessTokenRequest;
use Illuminate\Support\Str;
use Saloon\Helpers\OAuth2\OAuthConfig;
use Saloon\Http\Connector;
use Saloon\Http\Request;
use Saloon\Traits\OAuth2\AuthorizationCodeGrant;

/**
 * Talks to the account host (outside /api/v2): the token endpoint for the client credentials
 * grant, and the authorization code flow for apps that act on behalf of individual Zendesk users.
 */
class ZendeskOAuthConnector extends Connector
{
    use AuthorizationCodeGrant {
        getAuthorizationUrl as protected buildAuthorizationUrl;
    }
    use ResolvesSubdomain;

    protected ?string $codeVerifier = null;

    /**
     * Without arguments, everything is read from config('zendesk').
     */
    public function __construct(
        ?string $subdomain = null,
        protected readonly ?OAuthCredentials $credentials = null,
        protected readonly ?string $redirectUri = null,
    ) {
        $this->subdomain = $subdomain;
    }

    public function resolveBaseUrl(): string
    {
        return 'https://'.$this->resolveSubdomain().'.zendesk.com';
    }

    protected function defaultHeaders(): array
    {
        return [
            'Accept' => 'application/json',
        ];
    }

    /**
     * A random PKCE code verifier. Keep it in the user's session until the callback.
     */
    public static function generateCodeVerifier(): string
    {
        return Str::random(64);
    }

    /**
     * The S256 code challenge that belongs to a code verifier.
     */
    public static function codeChallenge(string $codeVerifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
    }

    /**
     * Use PKCE: the authorization URL carries the code challenge, the token request the verifier.
     */
    public function withCodeVerifier(string $codeVerifier): static
    {
        $this->codeVerifier = $codeVerifier;

        return $this;
    }

    /**
     * The URL to send the user to. Scopes are added to the scopes of the credentials.
     *
     * @param  array<string>  $scopes
     * @param  array<string, mixed>  $additionalQueryParameters
     */
    public function getAuthorizationUrl(array $scopes = [], ?string $state = null, string $scopeSeparator = ' ', array $additionalQueryParameters = []): string
    {
        if ($this->codeVerifier !== null) {
            $additionalQueryParameters = [
                'code_challenge' => self::codeChallenge($this->codeVerifier),
                'code_challenge_method' => 'S256',
                ...$additionalQueryParameters,
            ];
        }

        return $this->buildAuthorizationUrl($scopes, $state, $scopeSeparator, $additionalQueryParameters);
    }

    protected function defaultOauthConfig(): OAuthConfig
    {
        $credentials = $this->credentials();
        $redirectUri = $this->redirectUri ?? config('zendesk.auth.oauth.redirect_uri');

        if (! is_string($redirectUri) || $redirectUri === '') {
            throw new ZendeskConfigurationException('No OAuth redirect URI provided.');
        }

        return OAuthConfig::make()
            ->setClientId($credentials->clientId)
            ->setClientSecret($credentials->clientSecret)
            ->setRedirectUri($redirectUri)
            ->setDefaultScopes(explode(' ', $credentials->scopes))
            ->setAuthorizeEndpoint('/oauth/authorizations/new')
            ->setTokenEndpoint('/oauth/tokens')
            ->setUserEndpoint('/api/v2/users/me.json');
    }

    protected function credentials(): OAuthCredentials
    {
        return $this->credentials ?? OAuthCredentials::fromConfig();
    }

    protected function resolveAccessTokenRequest(string $code, OAuthConfig $oauthConfig): Request
    {
        return new ExchangeAuthorizationCodeRequest(
            credentials: $this->credentials(),
            code: $code,
            redirectUri: $oauthConfig->getRedirectUri(),
            codeVerifier: $this->codeVerifier,
        );
    }

    protected function resolveRefreshTokenRequest(OAuthConfig $oauthConfig, string $refreshToken): Request
    {
        return new RefreshAccessTokenRequest($this->credentials(), $refreshToken);
    }
}
