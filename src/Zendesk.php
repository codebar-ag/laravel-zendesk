<?php

namespace CodebarAg\Zendesk;

use CodebarAg\Zendesk\Auth\OAuthCredentials;
use CodebarAg\Zendesk\Auth\ZendeskOAuthConnector;

class Zendesk
{
    public function connector(?string $subdomain = null, ?OAuthCredentials $credentials = null): ZendeskConnector
    {
        return new ZendeskConnector($subdomain, $credentials);
    }

    /**
     * The connector for the OAuth authorization code flow (authorization URL, code exchange, refresh).
     */
    public function oauth(?string $subdomain = null, ?OAuthCredentials $credentials = null, ?string $redirectUri = null): ZendeskOAuthConnector
    {
        return new ZendeskOAuthConnector($subdomain, $credentials, $redirectUri);
    }
}
