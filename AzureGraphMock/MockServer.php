<?php

declare(strict_types=1);

namespace axenox\Microsoft365Connector\AzureGraphMock;

use InvalidArgumentException;
use RuntimeException;

/**
 * Uses the same test identity for local OIDC and Graph requests.
 */
final class MockServer
{
    public const HOST = '127.0.0.1:8765';
    public const BASE_URL = 'http://' . self::HOST . '/';
    public const TENANT = '35070000-0000-4000-8000-000000000010';
    public const CLIENT_ID = '35070000-0000-4000-8000-000000000020';
    private const TOKEN_LIFETIME = 3600;

    private string $directory;
    private string $callback;
    private string $clientSecret;

    /**
     * Requires a fixed local callback and a runtime directory outside the webroots.
     */
    public function __construct(string $directory, string $callback, string $clientSecret)
    {
        $resolved = $directory === '' ? false : realpath($directory);
        $root = realpath($_SERVER['DOCUMENT_ROOT']);
        if ($resolved === false || $root === false || !is_dir($resolved) || !is_writable($resolved)) {
            throw new RuntimeException('Set AZURE_GRAPH_MOCK_DIR to a writable private folder.');
        }
        foreach ([$root, dirname(__DIR__, 4)] as $webroot) {
            if (stripos($resolved . DIRECTORY_SEPARATOR, rtrim($webroot, '\\/') . DIRECTORY_SEPARATOR) === 0) {
                throw new RuntimeException('AZURE_GRAPH_MOCK_DIR must be outside the webroots.');
            }
        }
        if (!self::isLocalCallback($callback) || strpos($clientSecret, 'mock-') !== 0 || strlen($clientSecret) < 21) {
            throw new RuntimeException('Set AZURE_GRAPH_MOCK_CALLBACK and a dedicated mock- client secret.');
        }
        $this->directory = $resolved;
        $this->callback = $callback;
        $this->clientSecret = $clientSecret;
    }

    /**
     * Allows only Workbench callback URLs on the local machine.
     */
    public static function isLocalCallback(string $url): bool
    {
        return preg_match(
            '#\Ahttps?://(?:localhost|127\.0\.0\.1)(?::[0-9]{1,5})?(?:/[A-Za-z0-9._~-]+)*/api/oauth2client\z#',
            $url
        ) === 1;
    }

    /**
     * Routes the request by HTTP method and path.
     */
    public function serve(string $method, string $path, array $query, array $post): void
    {
        $tenantPath = '/' . self::TENANT;
        $oauthPath = $tenantPath . '/oauth2/v2.0';
        header('Cache-Control: no-store');
        if ($method === 'GET' && $path === $tenantPath . '/v2.0/.well-known/openid-configuration') {
            $this->sendJson([
                'issuer' => $this->getIssuer(),
                'authorization_endpoint' => rtrim(self::BASE_URL, '/') . $oauthPath . '/authorize',
                'token_endpoint' => rtrim(self::BASE_URL, '/') . $oauthPath . '/token',
                'jwks_uri' => self::BASE_URL . 'jwks',
            ]);
        } elseif ($method === 'GET' && $path === '/jwks') {
            $this->sendJson(['keys' => [$this->buildPublicKey($this->getSigningKey())]]);
        } elseif ($method === 'GET' && $path === $oauthPath . '/authorize') {
            $this->authorize($query);
        } elseif ($method === 'POST' && $path === $oauthPath . '/token') {
            $this->exchangeCode($post);
        } elseif ($method === 'GET' && strpos($path, '/v1.0/') === 0) {
            $this->serveGraph($path, $query);
        } else {
            $this->sendJson(['error' => 'not_found'], 404);
        }
    }

    /**
     * Issues a short-lived code and returns the state unchanged.
     */
    private function authorize(array $query): void
    {
        $state = $query['state'] ?? null;
        $nonce = $query['nonce'] ?? null;
        if (($query['client_id'] ?? null) !== self::CLIENT_ID
            || ($query['redirect_uri'] ?? null) !== $this->callback
            || ($query['response_type'] ?? null) !== 'code'
            || !is_string($state) || $state === '' || strlen($state) > 1024
            || ($nonce !== null && (!is_string($nonce) || strlen($nonce) > 1024))
        ) {
            $this->sendJson(['error' => 'invalid_request'], 400);
            return;
        }
        $codes = $this->readPendingCodes();
        $code = bin2hex(random_bytes(32));
        $codes[hash('sha256', $code)] = ['expires' => time() + 120, 'nonce' => $nonce];
        $this->writeRuntimeFile('codes.json', json_encode(array_slice($codes, -100, null, true), JSON_THROW_ON_ERROR));
        header('Referrer-Policy: no-referrer');
        header('Location: ' . $this->callback . '?' . http_build_query(['code' => $code, 'state' => $state]));
    }

    /**
     * Removes the code before issuing a token so it cannot be reused.
     */
    private function exchangeCode(array $post): void
    {
        $secret = $post['client_secret'] ?? null;
        if (($post['client_id'] ?? null) !== self::CLIENT_ID
            || !is_string($secret) || !hash_equals($this->clientSecret, $secret)
        ) {
            $this->sendJson(['error' => 'invalid_client'], 401);
            return;
        }
        $code = $post['code'] ?? null;
        if (($post['grant_type'] ?? null) !== 'authorization_code'
            || ($post['redirect_uri'] ?? null) !== $this->callback
            || !is_string($code) || !preg_match('/\A[0-9a-f]{64}\z/', $code)
        ) {
            $this->sendJson(['error' => 'invalid_grant'], 400);
            return;
        }
        $codes = $this->readPendingCodes();
        $hash = hash('sha256', $code);
        if (!isset($codes[$hash])) {
            $this->sendJson(['error' => 'invalid_grant'], 400);
            return;
        }
        $nonce = $codes[$hash]['nonce'];
        unset($codes[$hash]);
        $this->writeRuntimeFile('codes.json', json_encode($codes, JSON_THROW_ON_ERROR));
        $this->sendJson([
            'access_token' => bin2hex(random_bytes(32)),
            'token_type' => 'Bearer',
            'expires_in' => self::TOKEN_LIFETIME,
            'id_token' => $this->buildIdToken($this->readFixture(), $nonce),
        ]);
    }

    /**
     * Loads only unexpired codes. A single worker handles all requests.
     *
     * @return array<string,array{expires:int,nonce:?string}>
     */
    private function readPendingCodes(): array
    {
        $path = $this->directory . '/codes.json';
        if (!is_file($path)) {
            return [];
        }
        $now = time();
        return array_filter($this->readJsonFile($path), static fn (array $code): bool => $code['expires'] > $now);
    }

    /**
     * Reads the current profile on each request so the UPN, groups and user ID can change without a restart.
     *
     * A profile may contain an `identity` object. Its values replace the values of the global
     * `identity` (e.g. a different `id` to simulate another Entra account). The merged result
     * is available as `activeIdentity`.
     *
     * @return array<string,mixed>
     */
    private function readFixture(): array
    {
        $path = $this->directory . '/fixture.json';
        $fixture = $this->readJsonFile(is_file($path) ? $path : __DIR__ . '/fixture.json');
        $profile = $fixture['profile'] ?? '';
        if (!is_string($profile) || !isset($fixture['profiles'][$profile])
            || !is_bool($fixture['accountEnabled'] ?? null) || !is_bool($fixture['graphUnavailable'] ?? null)
        ) {
            throw new RuntimeException('Invalid fixture profile or flags.');
        }
        $fixture['activeProfile'] = $fixture['profiles'][$profile];
        $override = $fixture['activeProfile']['identity'] ?? [];
        if (!is_array($override) || array_filter($override, static fn ($value): bool => !is_string($value)) !== []) {
            throw new RuntimeException('Profile identity must be an object with string values.');
        }
        $fixture['activeIdentity'] = array_merge($fixture['identity'], $override);
        if (!is_string($fixture['activeIdentity']['id'] ?? null) || $fixture['activeIdentity']['id'] === '') {
            throw new RuntimeException('Fixture identity needs an id.');
        }
        return $fixture;
    }

    /**
     * Signs the ID token with the private key that matches the public key in the JWKS.
     */
    private function buildIdToken(array $fixture, ?string $nonce): string
    {
        $key = $this->getSigningKey();
        $header = ['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $this->buildPublicKey($key)['kid']];
        $now = time();
        $identity = $fixture['activeIdentity'];
        $claims = [
            'iss' => $this->getIssuer(),
            'aud' => self::CLIENT_ID,
            'tid' => self::TENANT,
            'sub' => $identity['id'],
            'oid' => $identity['id'],
            'preferred_username' => $fixture['activeProfile']['userPrincipalName'],
            'email' => $identity['mail'],
            'name' => $identity['displayName'],
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + self::TOKEN_LIFETIME,
            'ver' => '2.0',
        ];
        if (isset($identity['givenName'])) {
            $claims['given_name'] = $identity['givenName'];
        }
        if (isset($identity['surname'])) {
            $claims['family_name'] = $identity['surname'];
        }
        if ($nonce !== null) {
            $claims['nonce'] = $nonce;
        }
        $message = $this->base64Url(json_encode($header, JSON_THROW_ON_ERROR)) . '.'
            . $this->base64Url(json_encode($claims, JSON_THROW_ON_ERROR));
        if (!openssl_sign($message, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Could not sign the mock ID token.');
        }
        return $message . '.' . $this->base64Url($signature);
    }

    /**
     * Creates an RSA test key on first use and saves it for later requests.
     */
    private function getSigningKey(): \OpenSSLAsymmetricKey
    {
        $path = $this->directory . '/signing.pem';
        if (is_file($path)) {
            $pem = file_get_contents($path);
            $key = $pem === false ? false : openssl_pkey_get_private($pem);
            if ($key === false) {
                throw new RuntimeException('Could not read the mock signing key.');
            }
            return $key;
        }
        $options = ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048];
        $key = openssl_pkey_new($options);
        if ($key === false || !openssl_pkey_export($key, $pem, null, $options)) {
            throw new RuntimeException('Could not generate the mock signing key. Check OPENSSL_CONF.');
        }
        $this->writeRuntimeFile('signing.pem', $pem);
        return $key;
    }

    /**
     * Builds the JWKS entry using only the public key.
     *
     * @return array<string,string>
     */
    private function buildPublicKey(\OpenSSLAsymmetricKey $key): array
    {
        $details = openssl_pkey_get_details($key);
        if (!isset($details['rsa']['n'], $details['rsa']['e'])) {
            throw new RuntimeException('Mock signing key is not an RSA key.');
        }
        return [
            'kid' => hash('sha256', $details['rsa']['n']),
            'kty' => 'RSA',
            'use' => 'sig',
            'alg' => 'RS256',
            'n' => $this->base64Url($details['rsa']['n']),
            'e' => $this->base64Url($details['rsa']['e']),
        ];
    }

    /**
     * Returns users or groups and reports a simulated outage separately from an empty result.
     */
    private function serveGraph(string $path, array $query): void
    {
        $fixture = $this->readFixture();
        $filter = $query['$filter'] ?? null;
        $this->writeRuntimeFile('graph.ndjson', json_encode([
            'path' => $path,
            'filter' => $filter,
            'queryOptions' => array_keys($query),
        ], JSON_THROW_ON_ERROR) . PHP_EOL, FILE_APPEND);

        if ($fixture['graphUnavailable']) {
            $this->sendJson(['error' => ['code' => 'ServiceUnavailable', 'message' => 'Simulated Graph outage.']], 503);
            return;
        }
        if (preg_match('~\A/v1\.0/users(?:/(\$count))?/?\z~', $path, $users)) {
            $rows = [
                $fixture['activeIdentity'] + [
                    'userPrincipalName' => $fixture['activeProfile']['userPrincipalName'],
                    'accountEnabled' => $fixture['accountEnabled'],
                ],
                $fixture['otherUser'],
            ];
        } elseif (preg_match('~\A/v1\.0/users/([0-9a-f-]+)/memberOf(?:/(\$count))?/?\z~i', $path, $groups)) {
            if (strcasecmp($groups[1], $fixture['activeIdentity']['id']) === 0) {
                $rows = $fixture['activeProfile']['groups'];
            } elseif (strcasecmp($groups[1], $fixture['otherUser']['id']) === 0) {
                $rows = [];
            } else {
                $this->sendJson(['error' => 'user_not_found'], 404);
                return;
            }
        } else {
            $this->sendJson(['error' => 'not_found'], 404);
            return;
        }

        if ($filter !== null) {
            if (!is_string($filter)) {
                throw new InvalidArgumentException('OData filter must be a string.');
            }
            $rows = array_values(array_filter($rows, ODataFilter::compile($filter)));
        }
        $count = count($rows);
        if (isset($users[1]) || isset($groups[2])) {
            header('Content-Type: text/plain');
            echo $count;
            return;
        }
        $skip = $this->readPageOption($query, '$skip', 0);
        $top = $this->readPageOption($query, '$top', $count);
        $result = ['value' => array_slice($rows, $skip, $top)];
        if (($query['$count'] ?? null) === 'true') {
            $result['@odata.count'] = $count;
        }
        $this->sendJson($result);
    }

    /**
     * Accepts only non-negative integers for paging options.
     */
    private function readPageOption(array $query, string $name, int $default): int
    {
        $value = $query[$name] ?? null;
        if ($value === null) {
            return $default;
        }
        if (!is_string($value) || !ctype_digit($value)) {
            throw new InvalidArgumentException('Invalid OData page option.');
        }
        return (int) $value;
    }

    /**
     * Reads JSON and reports unreadable files or invalid test data.
     *
     * @return array<string,mixed>
     */
    private function readJsonFile(string $path): array
    {
        $data = file_get_contents($path);
        if ($data === false) {
            throw new RuntimeException('Could not read mock data: ' . basename($path));
        }
        return json_decode($data, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Writes private runtime data and rejects incomplete writes.
     */
    private function writeRuntimeFile(string $name, string $contents, int $flags = 0): void
    {
        if (file_put_contents($this->directory . '/' . $name, $contents, LOCK_EX | $flags) !== strlen($contents)) {
            throw new RuntimeException('Could not write mock runtime data: ' . $name);
        }
    }

    /**
     * Provides the same issuer for the discovery document and ID token.
     */
    private function getIssuer(): string
    {
        return self::BASE_URL . self::TENANT . '/v2.0';
    }

    /**
     * Uses URL-safe Base64 without padding for JWT and JWKS values.
     */
    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * Sends a JSON response with the given HTTP status.
     */
    private function sendJson(array $body, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode($body, JSON_THROW_ON_ERROR);
    }
}
