<?php

declare(strict_types=1);

namespace axenox\Microsoft365Connector\AzureGraphMock;

use axenox\Microsoft365Connector\CommonLogic\Security\Authenticators\MicrosoftOAuth2Authenticator;
use exface\Core\Exceptions\Security\AuthenticationRuntimeError;
use League\OAuth2\Client\Provider\AbstractProvider;

/**
 * Sign in with a synthetic Microsoft 365 account on a local test installation only.
 * 
 * Keep the regular password authenticator enabled. Use the fixed mock `tenant` and `client_id`
 * from the local setup guide, and use only a dedicated `mock-` client secret.
 * 
 * ```json
 * {
 *   "class": "\\axenox\\Microsoft365Connector\\AzureGraphMock\\LocalMicrosoftOAuth2Authenticator",
 *   "id": "AZURE_AD_LOCAL_MOCK",
 *   "create_new_users": false
 * }
 * 
 * ```
 */
final class LocalMicrosoftOAuth2Authenticator extends MicrosoftOAuth2Authenticator
{
    /**
     * {@inheritDoc}
     *
     * Points discovery to the mock without changing the login flow or user mapping.
     *
     * @see MicrosoftOAuth2Authenticator::getOAuthProvider()
     */
    protected function getOAuthProvider(): AbstractProvider
    {
        if (!MockServer::isLocalCallback($this->getRedirectUri())
            || $this->getTenant() !== MockServer::TENANT
            || $this->getClientId() !== MockServer::CLIENT_ID
            || strpos((string) $this->getClientSecret(), 'mock-') !== 0
        ) {
            throw new AuthenticationRuntimeError($this, 'Configure the mock authenticator on a local test installation only.');
        }
        $provider = parent::getOAuthProvider();
        $provider->urlLogin = MockServer::BASE_URL;
        return $provider;
    }
}
