<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Tests\Unit\Client\Auth;

use Mcp\Client\Auth\AccessToken;
use Mcp\Client\Auth\AuthorizationHandlerInterface;
use Mcp\Client\Auth\ClientRegistrar;
use Mcp\Client\Auth\ClientRegistration;
use Mcp\Client\Auth\CredentialStorageInterface;
use Mcp\Client\Auth\CrossAppAccess;
use Mcp\Client\Auth\FileCredentialStorage;
use Mcp\Client\Auth\InMemoryCredentialStorage;
use Mcp\Client\Auth\MetadataDiscovery;
use Mcp\Client\Auth\OAuth;
use Mcp\Client\Auth\OAuthAuthenticator;
use Mcp\Client\Auth\OAuthConfiguration;
use Mcp\Client\Auth\PendingAuthorization;
use Mcp\Client\Auth\PendingAuthorizationStorageInterface;
use Mcp\Client\Auth\RedirectAuthorizationHandler;
use Mcp\Client\Auth\TokenEndpoint;
use Mcp\Client\Auth\TokenEndpointAuthMethod;
use Mcp\Client\Exception\AuthorizationException;
use Mcp\Client\Exception\AuthorizationPendingException;
use Mcp\Client\Exception\OAuthErrorException;
use Mcp\Client\Exception\RuntimeException;
use Mcp\Tests\Unit\Server\Fiber\RecordingLogger;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class OAuthAuthenticatorTest extends TestCase
{
    public const ENDPOINT = 'https://mcp.example.com/mcp';

    #[TestDox('a challenge drives discovery, registration and the code exchange in one pass')]
    public function testCompletesTheFlowFromASingleChallenge(): void
    {
        $server = new FakeOAuthServer();
        $authenticator = $this->authenticator($server);

        $this->assertTrue($authenticator->handleChallenge($this->request(), $server->challenge()));

        $authenticated = $authenticator->authenticate($this->request());
        $this->assertSame('Bearer access-token-1', $authenticated->getHeaderLine('Authorization'));

        $this->assertSame([
            'https://mcp.example.com/.well-known/oauth-protected-resource/mcp',
            'https://auth.example.com/.well-known/oauth-authorization-server',
            'https://auth.example.com/register',
            'https://auth.example.com/token',
        ], $server->requested);
    }

    #[TestDox('the registration names the application type and the grants the client will use')]
    public function testRegistrationBody(): void
    {
        $server = new FakeOAuthServer();
        $this->authenticator($server)->handleChallenge($this->request(), $server->challenge());

        $this->assertSame('native', $server->registration['application_type'] ?? null);
        $this->assertSame(['authorization_code', 'refresh_token'], $server->registration['grant_types'] ?? null);
        $this->assertSame(['http://127.0.0.1:8765/callback'], $server->registration['redirect_uris'] ?? null);
    }

    #[TestDox('the code exchange proves possession of the verifier behind the challenge')]
    public function testPkceVerifierMatchesTheChallenge(): void
    {
        $server = new FakeOAuthServer();
        $this->authenticator($server)->handleChallenge($this->request(), $server->challenge());

        $this->assertSame('S256', $server->authorization['code_challenge_method'] ?? null);
        $this->assertSame(
            $server->authorization['code_challenge'] ?? null,
            rtrim(strtr(base64_encode(hash('sha256', $server->token['code_verifier'] ?? '', true)), '+/', '-_'), '='),
        );
    }

    #[TestDox('the resource the token is for is named consistently in both requests')]
    public function testResourceParameter(): void
    {
        $server = new FakeOAuthServer();
        $this->authenticator($server)->handleChallenge($this->request(), $server->challenge());

        $this->assertSame(self::ENDPOINT, $server->authorization['resource'] ?? null);
        $this->assertSame(self::ENDPOINT, $server->token['resource'] ?? null);
    }

    #[TestDox('the scope named by the challenge is what gets requested')]
    public function testUsesTheChallengedScope(): void
    {
        $server = new FakeOAuthServer();
        $this->authenticator($server)->handleChallenge($this->request(), $server->challenge(['mcp:read']));

        $this->assertSame('mcp:read', $server->authorization['scope'] ?? null);
    }

    #[TestDox('with nothing challenged, the resource\'s own scopes are asked for in full')]
    public function testFallsBackToTheResourceScopes(): void
    {
        $server = new FakeOAuthServer(resourceScopes: ['mcp:read', 'mcp:write']);
        $this->authenticator($server)->handleChallenge($this->request(), $server->challenge());

        $this->assertSame('mcp:read mcp:write', $server->authorization['scope'] ?? null);
    }

    #[TestDox('with no scopes to be had, the parameter is left off entirely')]
    public function testOmitsTheScopeParameter(): void
    {
        $server = new FakeOAuthServer();
        $this->authenticator($server)->handleChallenge($this->request(), $server->challenge());

        $this->assertArrayNotHasKey('scope', $server->authorization);
    }

    #[TestDox('a step-up challenge keeps the scopes already granted alongside the new one')]
    public function testUnionsScopesOnReAuthorization(): void
    {
        $server = new FakeOAuthServer();
        $authenticator = $this->authenticator($server);

        $authenticator->handleChallenge($this->request(), $server->challenge(['mcp:read']));
        $rejected = $authenticator->authenticate($this->request());
        $authenticator->handleChallenge($rejected, $server->challenge(['mcp:write'], 403, 'insufficient_scope'));

        $this->assertSame('mcp:read mcp:write', $server->authorization['scope'] ?? null);
    }

    #[TestDox('a step-up challenge adds its scope to the configured ones instead of refreshing the token')]
    public function testStepUpExtendsTheConfiguredScopes(): void
    {
        $server = new FakeOAuthServer(refreshTokens: true);
        $authenticator = $this->authenticator($server, configuration: OAuth::forApplication('test')->setScopes('mcp:read'));

        $authenticator->handleChallenge($this->request(), $server->challenge(['mcp:admin']));
        $this->assertSame('mcp:read', $server->authorization['scope'] ?? null);

        $rejected = $authenticator->authenticate($this->request());
        $authenticator->handleChallenge($rejected, $server->challenge(['mcp:write'], 403, 'insufficient_scope'));

        $this->assertSame('mcp:read mcp:write', $server->authorization['scope'] ?? null);
        $this->assertSame('authorization_code', $server->token['grant_type'] ?? null);
    }

    #[TestDox('offline_access is requested only where the authorization server offers it')]
    public function testRequestsOfflineAccessWhenSupported(): void
    {
        $server = new FakeOAuthServer(serverScopes: ['mcp:read', 'offline_access'], resourceScopes: ['mcp:read']);
        $this->authenticator($server)->handleChallenge($this->request(), $server->challenge());

        $this->assertSame('mcp:read offline_access', $server->authorization['scope'] ?? null);
    }

    #[TestDox('offline_access is not invented when the authorization server never mentioned it')]
    public function testDoesNotRequestUnsupportedOfflineAccess(): void
    {
        $server = new FakeOAuthServer(serverScopes: ['mcp:read'], resourceScopes: ['mcp:read']);
        $this->authenticator($server)->handleChallenge($this->request(), $server->challenge());

        $this->assertSame('mcp:read', $server->authorization['scope'] ?? null);
    }

    #[TestDox('offline_access refused when the code is exchanged is given up, as when the authorization endpoint refuses it')]
    public function testGivesUpOfflineAccessRefusedAtTheTokenEndpoint(): void
    {
        $server = new FakeOAuthServer(resourceScopes: ['mcp:read'], serverScopes: ['mcp:read', 'offline_access'], refuseOfflineAccess: true);
        $authenticator = $this->authenticator($server);

        $this->assertTrue($authenticator->handleChallenge($this->request(), $server->challenge()));

        $this->assertSame('mcp:read', $server->authorization['scope'] ?? null);
        $this->assertSame('Bearer access-token-1', $authenticator->authenticate($this->request())->getHeaderLine('Authorization'));
    }

    #[TestDox('offline_access refused once is not asked for again on step-up')]
    public function testDoesNotAskAgainForARefusedOfflineAccess(): void
    {
        $server = new FakeOAuthServer(resourceScopes: ['mcp:read'], serverScopes: ['mcp:read', 'mcp:write', 'offline_access'], refuseOfflineAccess: true);
        $authenticator = $this->authenticator($server);

        $authenticator->handleChallenge($this->request(), $server->challenge());
        $rejected = $authenticator->authenticate($this->request());
        $authenticator->handleChallenge($rejected, $server->challenge(['mcp:write'], 403, 'insufficient_scope'));

        $this->assertSame('mcp:read mcp:write', $server->authorization['scope'] ?? null);
        $this->assertCount(3, array_keys($server->requested, 'https://auth.example.com/token', true));
    }

    #[TestDox('offline_access refused once is not asked for again, even when configured')]
    public function testDoesNotAskAgainForARefusedOfflineAccessThatIsConfigured(): void
    {
        $server = new FakeOAuthServer(serverScopes: ['mcp:read', 'mcp:write', 'offline_access'], refuseOfflineAccess: true);
        $authenticator = $this->authenticator($server, configuration: OAuth::forApplication('test')->setScopes('mcp:read', 'offline_access'));

        $authenticator->handleChallenge($this->request(), $server->challenge());
        $rejected = $authenticator->authenticate($this->request());
        $authenticator->handleChallenge($rejected, $server->challenge(['mcp:write'], 403, 'insufficient_scope'));

        $this->assertSame('mcp:read mcp:write', $server->authorization['scope'] ?? null);
        $this->assertCount(3, array_keys($server->requested, 'https://auth.example.com/token', true));
    }

    #[TestDox('a code refused for another reason than offline_access fails the flow instead of starting another one')]
    public function testKeepsOfflineAccessWhenTheCodeIsRefusedForAnotherReason(): void
    {
        $server = new FakeOAuthServer(resourceScopes: ['mcp:read'], serverScopes: ['mcp:read', 'offline_access'], codeError: 'invalid_grant');
        $authenticator = $this->authenticator($server);

        try {
            $authenticator->handleChallenge($this->request(), $server->challenge());
            $this->fail('The refused code should have failed the flow.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('invalid_grant', $e->getMessage());
        }

        $this->assertSame('mcp:read offline_access', $server->authorization['scope'] ?? null);
        $this->assertCount(1, array_keys($server->requested, 'https://auth.example.com/token', true));
    }

    #[TestDox('a stored token is reused even though offline_access was not granted with it')]
    public function testReusesAStoredTokenWithoutOfflineAccess(): void
    {
        $server = new FakeOAuthServer(resourceScopes: ['mcp:read'], serverScopes: ['mcp:read', 'offline_access'], refreshTokens: true, refuseOfflineAccess: true);
        $storage = new InMemoryCredentialStorage();

        $this->authenticator($server, storage: $storage)->handleChallenge($this->request(), $server->challenge());
        $requestsAfterFirstFlow = \count($server->requested);

        $second = $this->authenticator($server, storage: $storage);
        $second->handleChallenge($this->request(), $server->challenge());

        $this->assertSame('Bearer access-token-1', $second->authenticate($this->request())->getHeaderLine('Authorization'));
        $this->assertSame($requestsAfterFirstFlow + 2, \count($server->requested));
    }

    #[TestDox('an expired token is refreshed even though offline_access was not granted with it')]
    public function testRefreshesATokenWithoutOfflineAccess(): void
    {
        $server = new FakeOAuthServer(resourceScopes: ['mcp:read'], serverScopes: ['mcp:read', 'offline_access'], refreshTokens: true);
        $storage = new InMemoryCredentialStorage();
        $storage->saveToken('https://auth.example.com', self::tokenKey(), new AccessToken('expired-token', 'Bearer', time() - 60, 'refresh-token', ['mcp:read']));

        $this->authenticator($server, storage: $storage)->handleChallenge($this->request(), $server->challenge());

        $this->assertSame('refresh_token', $server->token['grant_type'] ?? null);
        $this->assertSame([], $server->authorization);
    }

    #[TestDox('metadata naming an unrelated resource aborts the flow before any token is asked for')]
    public function testRejectsAResourceMismatch(): void
    {
        $server = new FakeOAuthServer(resource: 'https://evil.example.com/mcp');
        $authenticator = $this->authenticator($server);

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('declares the unrelated resource');

        $authenticator->handleChallenge($this->request(), $server->challenge());
    }

    #[TestDox('an authorization response naming the wrong issuer is refused')]
    public function testRejectsAMismatchedIssuer(): void
    {
        $server = new FakeOAuthServer();
        $authenticator = $this->authenticator($server, new StubAuthorizationHandler($server, issuer: 'https://evil.example.com'));

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('names the issuer');

        $authenticator->handleChallenge($this->request(), $server->challenge());
    }

    #[TestDox('a missing issuer is refused when the authorization server said it would send one')]
    public function testRejectsAMissingIssuer(): void
    {
        $server = new FakeOAuthServer();
        $authenticator = $this->authenticator($server, new StubAuthorizationHandler($server, issuer: null));

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('did not carry one');

        $authenticator->handleChallenge($this->request(), $server->challenge());
    }

    #[TestDox('a mismatched state is refused, however the code got back')]
    public function testRejectsAMismatchedState(): void
    {
        $server = new FakeOAuthServer();
        $authenticator = $this->authenticator($server, new StubAuthorizationHandler($server, state: 'not-the-state'));

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('state parameter');

        $authenticator->handleChallenge($this->request(), $server->challenge());
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('forbiddenChallengeProvider')]
    #[TestDox('a 403 that does not ask for more scopes leaves the user out of it')]
    public function testDeclinesAForbiddenResponseWithoutInsufficientScope(array $headers): void
    {
        $server = new FakeOAuthServer();
        $authenticator = $this->authenticator($server);
        $authenticator->handleChallenge($this->request(), $server->challenge());
        $requested = $server->requested;

        $sent = $authenticator->authenticate($this->request());

        $this->assertFalse($authenticator->handleChallenge($sent, new Response(403, $headers)));
        $this->assertSame($requested, $server->requested);
        $this->assertSame('Bearer access-token-1', $authenticator->authenticate($this->request())->getHeaderLine('Authorization'));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function forbiddenChallengeProvider(): iterable
    {
        yield 'no challenge' => [[]];
        yield 'a challenge without an error' => [['WWW-Authenticate' => 'Bearer scope="admin"']];
        yield 'another error' => [['WWW-Authenticate' => 'Bearer error="invalid_token"']];
    }

    #[TestDox('a stored token is reused instead of sending the user through the browser again')]
    public function testReusesAStoredToken(): void
    {
        $server = new FakeOAuthServer();
        $storage = new InMemoryCredentialStorage();

        $this->authenticator($server, storage: $storage)->handleChallenge($this->request(), $server->challenge());
        $requestsAfterFirstFlow = \count($server->requested);

        $second = $this->authenticator($server, storage: $storage);
        $second->handleChallenge($this->request(), $server->challenge());

        $this->assertSame('Bearer access-token-1', $second->authenticate($this->request())->getHeaderLine('Authorization'));
        // Only the two discovery documents; no registration, no authorization, no token.
        $this->assertSame($requestsAfterFirstFlow + 2, \count($server->requested));
    }

    #[TestDox('a token the server has just rejected is not offered back to it')]
    public function testDoesNotReplayARejectedToken(): void
    {
        $server = new FakeOAuthServer();
        $authenticator = $this->authenticator($server);

        $authenticator->handleChallenge($this->request(), $server->challenge());
        $rejected = $authenticator->authenticate($this->request());

        // Same scopes, unexpired, and still in storage -- but the server answered 401
        // to this very token, so reusing it would only earn the same answer.
        $authenticator->handleChallenge($rejected, $server->challenge());

        $this->assertSame('Bearer access-token-2', $authenticator->authenticate($this->request())->getHeaderLine('Authorization'));
    }

    // The transport builds one authenticator per endpoint, but an authenticator is an
    // ordinary object: sharing one across two servers must not carry the first server's
    // token to the second.
    #[TestDox('a token is not attached to a request aimed at a different server')]
    public function testTokenIsBoundToItsResource(): void
    {
        $server = new FakeOAuthServer();
        $authenticator = $this->authenticator($server);

        $authenticator->handleChallenge($this->request(), $server->challenge());

        $elsewhere = (new Psr17Factory())->createRequest('POST', 'https://other.example.com/mcp');

        $this->assertSame('', $authenticator->authenticate($elsewhere)->getHeaderLine('Authorization'));
        $this->assertSame('Bearer access-token-1', $authenticator->authenticate($this->request())->getHeaderLine('Authorization'));
    }

    #[TestDox('the first authorization server is not logged as a change')]
    public function testDoesNotLogTheFirstAuthorizationServerAsAChange(): void
    {
        $server = new FakeOAuthServer();
        $logger = new RecordingLogger();

        $this->authenticator($server, logger: $logger)->handleChallenge($this->request(), $server->challenge());

        $this->assertNotContains('Authorization server changed', $logger->messages);
    }

    #[TestDox('another authorization server is logged as a change and gets a new token')]
    public function testLogsAnotherAuthorizationServerAsAChange(): void
    {
        $server = new FakeOAuthServer();
        $handler = new class($server) implements AuthorizationHandlerInterface {
            public function __construct(private readonly FakeOAuthServer $server)
            {
            }

            public function authorize(string $authorizationUrl, string $redirectUri): array
            {
                return (new StubAuthorizationHandler($this->server, $this->server->authorizationServer))->authorize($authorizationUrl, $redirectUri);
            }
        };
        $logger = new RecordingLogger();
        $authenticator = $this->authenticator($server, $handler, logger: $logger);
        $authenticator->handleChallenge($this->request(), $server->challenge());

        $server->authorizationServer = 'https://new-auth.example.com';
        $authenticator->handleChallenge($this->request(), $server->challenge());

        $changes = array_keys($logger->messages, 'Authorization server changed', true);
        $this->assertCount(1, $changes);
        $this->assertSame(['from' => 'https://auth.example.com', 'to' => 'https://new-auth.example.com'], $logger->contexts[$changes[0]]);
        $this->assertSame('Bearer access-token-2', $authenticator->authenticate($this->request())->getHeaderLine('Authorization'));
    }

    #[TestDox('a failed authorization for another resource does not make the token available to it')]
    public function testFailedAuthorizationKeepsTheTokenBoundToItsResource(): void
    {
        $server = new FakeOAuthServer();
        $handler = new class(new StubAuthorizationHandler($server)) implements AuthorizationHandlerInterface {
            public bool $fails = false;

            public function __construct(private readonly AuthorizationHandlerInterface $handler)
            {
            }

            public function authorize(string $authorizationUrl, string $redirectUri): array
            {
                if ($this->fails) {
                    throw new AuthorizationException('The user canceled the authorization.');
                }

                return $this->handler->authorize($authorizationUrl, $redirectUri);
            }
        };
        $authenticator = $this->authenticator($server, $handler);
        $authenticator->handleChallenge($this->request(), $server->challenge());

        $elsewhere = (new Psr17Factory())->createRequest('POST', 'https://mcp.example.com/other');
        $server->resource = 'https://mcp.example.com/other';
        $handler->fails = true;

        try {
            $authenticator->handleChallenge($elsewhere, $server->challenge());
            $this->fail('The authorization should have failed.');
        } catch (AuthorizationException $e) {
            $this->assertSame('The user canceled the authorization.', $e->getMessage());
        }

        $this->assertSame('', $authenticator->authenticate($elsewhere)->getHeaderLine('Authorization'));
        $this->assertSame('Bearer access-token-1', $authenticator->authenticate($this->request())->getHeaderLine('Authorization'));
    }

    #[TestDox('an error without the state of this request does not count as an answer')]
    public function testRejectsAForgedErrorResponse(): void
    {
        $server = new FakeOAuthServer(serverScopes: ['offline_access']);
        $handler = new class implements AuthorizationHandlerInterface {
            public int $calls = 0;

            public function authorize(string $authorizationUrl, string $redirectUri): array
            {
                ++$this->calls;

                return ['error' => 'invalid_scope'];
            }
        };

        try {
            $this->authenticator($server, $handler)->handleChallenge($this->request(), $server->challenge());
            $this->fail('The authorization should have failed.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('state parameter', $e->getMessage());
        }

        $this->assertSame(1, $handler->calls);
    }

    #[TestDox('an error with the state of this request is reported')]
    public function testReportsAnAuthorizationError(): void
    {
        $server = new FakeOAuthServer();
        $handler = new class implements AuthorizationHandlerInterface {
            public function authorize(string $authorizationUrl, string $redirectUri): array
            {
                parse_str((string) parse_url($authorizationUrl, \PHP_URL_QUERY), $query);

                return ['error' => 'access_denied', 'iss' => 'https://auth.example.com', 'state' => \is_string($query['state'] ?? null) ? $query['state'] : ''];
            }
        };

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('denied the request: access_denied');

        $this->authenticator($server, $handler)->handleChallenge($this->request(), $server->challenge());
    }

    #[TestDox('an authorization response with no state at all is refused')]
    public function testRejectsAMissingState(): void
    {
        $server = new FakeOAuthServer();
        $authenticator = $this->authenticator($server, new StubAuthorizationHandler($server, state: ''));

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('state parameter');

        $authenticator->handleChallenge($this->request(), $server->challenge());
    }

    #[TestDox('an authorization server offering plain HTTP endpoints is not followed')]
    public function testRejectsInsecureEndpoints(): void
    {
        $server = new FakeOAuthServer(insecureEndpoints: true);
        $authenticator = $this->authenticator($server);

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('No usable metadata');

        $authenticator->handleChallenge($this->request(), $server->challenge());
    }

    // A challenge pointing at somebody else's host is asking the client to fetch a URL
    // on the server's behalf, from wherever the client happens to run.
    #[TestDox('a metadata location on another host is ignored, not fetched')]
    public function testIgnoresACrossOriginMetadataUrl(): void
    {
        $server = new FakeOAuthServer();
        $authenticator = $this->authenticator($server);

        $challenge = new Response(401, ['WWW-Authenticate' => 'Bearer resource_metadata="http://169.254.169.254/latest/meta-data/"']);
        $authenticator->handleChallenge($this->request(), $challenge);

        $this->assertNotContains('http://169.254.169.254/latest/meta-data/', $server->requested);
        // The well-known locations are probed instead, so the flow still completes.
        $this->assertContains('https://mcp.example.com/.well-known/oauth-protected-resource/mcp', $server->requested);
    }

    #[TestDox('a metadata location on the same server is followed')]
    public function testFollowsASameOriginMetadataUrl(): void
    {
        $server = new FakeOAuthServer();
        $challenge = new Response(401, ['WWW-Authenticate' => 'Bearer resource_metadata="https://mcp.example.com/custom/location.json"']);

        $this->authenticator($server)->handleChallenge($this->request(), $challenge);

        $this->assertContains('https://mcp.example.com/custom/location.json', $server->requested);
    }

    // Building the well-known URLs out of this identifier and requesting them is already
    // a request made on the server's behalf, so the check has to precede the fetch.
    #[TestDox('an authorization server on a plain-HTTP host is refused before it is contacted')]
    public function testRefusesAnInsecureIssuerWithoutFetchingIt(): void
    {
        $server = new FakeOAuthServer(authorizationServer: 'http://10.0.0.5:8080/internal');
        $authenticator = $this->authenticator($server);

        try {
            $authenticator->handleChallenge($this->request(), $server->challenge());
            $this->fail('The insecure authorization server should have been refused.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('neither an HTTPS URL nor a loopback address', $e->getMessage());
        }

        foreach ($server->requested as $url) {
            $this->assertStringNotContainsString('10.0.0.5', $url, 'The issuer must not be contacted before it is validated.');
        }
    }

    #[TestDox('a client id configured up front is used instead of registering')]
    public function testSkipsRegistrationForAKnownClient(): void
    {
        $server = new FakeOAuthServer();
        $authenticator = $this->authenticator($server, configuration: OAuth::forApplication('test')
            ->setClientCredentials('known-client', 'known-secret')
            ->setExpectedIssuer('https://auth.example.com'));

        $authenticator->handleChallenge($this->request(), $server->challenge());

        $this->assertNotContains('https://auth.example.com/register', $server->requested);
        $this->assertSame('known-client', $server->authorization['client_id'] ?? null);
    }

    #[TestDox('an authorization sent to the browser is finished by another authenticator')]
    public function testFinishesAuthorizationInAnotherRequest(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'mcp-pending-');
        $server = new FakeOAuthServer(resourceScopes: ['mcp:read']);
        $authenticator = $this->authenticator($server, new RedirectAuthorizationHandler(), new FileCredentialStorage($path));

        try {
            try {
                $authenticator->handleChallenge($this->request(), $server->challenge());
                $this->fail('Expected a redirect.');
            } catch (AuthorizationPendingException $e) {
                $server->recordAuthorization($e->authorizationUrl);
            }

            unset($authenticator);
            $saved = json_decode((string) file_get_contents($path), true);
            $this->assertCount(1, $saved['pending']);
            $resumed = $this->authenticator($server, storage: new FileCredentialStorage($path));
            $resumed->finishAuthorization([
                'state' => $server->authorization['state'],
                'iss' => 'https://auth.example.com',
                'code' => 'test-authorization-code',
            ]);

            $this->assertSame('Bearer access-token-1', $resumed->authenticate($this->request())->getHeaderLine('Authorization'));
            $this->assertSame($server->authorization['code_challenge'], rtrim(strtr(base64_encode(hash('sha256', $server->token['code_verifier'], true)), '+/', '-_'), '='));
            $this->assertSame($server->authorization['redirect_uri'], $server->token['redirect_uri']);
            $this->assertSame($server->authorization['resource'], $server->token['resource']);
            $stored = (new FileCredentialStorage($path))->getToken('https://auth.example.com', self::tokenKey());
            $this->assertSame(['mcp:read'], $stored?->scopes);
            $this->assertSame([], json_decode((string) file_get_contents($path), true)['pending']);
        } finally {
            $this->removeStorage($path);
        }
    }

    #[DataProvider('invalidDeferredCallbacks')]
    #[TestDox('a callback that does not match the pending authorization is refused before the code is spent ($_dataName)')]
    public function testRejectsInvalidDeferredCallbacks(array $replacement): void
    {
        $server = new FakeOAuthServer(serverScopes: ['mcp:read', 'offline_access']);
        $storage = new InMemoryCredentialStorage();
        $callback = $this->startPending($server, $storage);
        $resumed = $this->authenticator($server, storage: $storage);

        try {
            $resumed->finishAuthorization(array_filter(array_replace($callback, $replacement), static fn ($value) => null !== $value));
            $this->fail('Expected an invalid callback to be rejected.');
        } catch (AuthorizationException $e) {
            $this->assertNotInstanceOf(AuthorizationPendingException::class, $e);
            $this->assertNotContains('https://auth.example.com/token', $server->requested);
            $this->assertNull($storage->getToken('https://auth.example.com', self::tokenKey()));
        }
    }

    public static function invalidDeferredCallbacks(): iterable
    {
        yield 'unknown state' => [['state' => 'unknown']];
        yield 'empty state' => [['state' => '']];
        yield 'missing state' => [['state' => null]];
        yield 'array state' => [['state' => ['attacker']]];
        yield 'wrong issuer' => [['iss' => 'https://attacker.example.com']];
        yield 'missing issuer' => [['iss' => null]];
        yield 'array issuer' => [['iss' => ['attacker']]];
        yield 'empty code' => [['code' => '']];
        yield 'missing code' => [['code' => null]];
        yield 'array code' => [['code' => ['attacker']]];
        yield 'denied' => [['error' => 'access_denied']];
        yield 'untrusted scope error' => [['iss' => 'https://attacker.example.com', 'error' => 'invalid_scope']];
        yield 'scope error in issuer' => [['iss' => 'https://invalid_scope.example.com']];
    }

    #[TestDox('a callback finishes its authorization only once')]
    public function testDeferredCallbackCanOnlyBeConsumedOnce(): void
    {
        $server = new FakeOAuthServer();
        $storage = new InMemoryCredentialStorage();
        $callback = $this->startPending($server, $storage);
        $this->authenticator($server, storage: $storage)->finishAuthorization($callback);

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('does not match a pending authorization');
        $this->authenticator($server, storage: $storage)->finishAuthorization($callback);
    }

    #[TestDox('an expired pending authorization is not finished')]
    public function testDeferredAuthorizationExpires(): void
    {
        $server = new FakeOAuthServer();
        $storage = new InMemoryCredentialStorage();
        $callback = $this->startPending($server, $storage);
        $pending = $storage->consumePendingAuthorization($callback['state']);
        $this->assertNotNull($pending);
        $data = $pending->jsonSerialize();
        $data['expires_at'] = time() - 1;
        $storage->savePendingAuthorization(PendingAuthorization::fromArray($data));

        $this->expectException(AuthorizationException::class);
        $this->authenticator($server, storage: $storage)->finishAuthorization($callback);
    }

    #[TestDox('a callback is not finished with the storage of another user')]
    public function testCallbackCannotBeCompletedWithAnotherUsersStorage(): void
    {
        $server = new FakeOAuthServer();
        $callback = $this->startPending($server, new InMemoryCredentialStorage());

        $this->expectException(AuthorizationException::class);
        $this->authenticator($server, storage: new InMemoryCredentialStorage())->finishAuthorization($callback);
    }

    #[DataProvider('offlineAccessRefusals')]
    #[TestDox('a refused offline_access starts the authorization again without it ($_dataName)')]
    public function testDeferredOfflineAccessFallback(bool $atCallback): void
    {
        $server = new FakeOAuthServer(resourceScopes: ['mcp:read'], serverScopes: ['mcp:read', 'offline_access'], refuseOfflineAccess: !$atCallback);
        $storage = new InMemoryCredentialStorage();
        $callback = $this->startPending($server, $storage);

        if ($atCallback) {
            $callback['error'] = 'invalid_scope';
            unset($callback['code']);
        }

        try {
            $this->authenticator($server, new RedirectAuthorizationHandler(), $storage)->finishAuthorization($callback);
            $this->fail('Expected a new redirect without offline_access.');
        } catch (AuthorizationPendingException $e) {
            $server->recordAuthorization($e->authorizationUrl);
        }

        $this->assertSame('mcp:read', $server->authorization['scope']);
        $this->assertNotSame($callback['state'], $server->authorization['state']);
        $resumed = $this->authenticator($server, storage: $storage);
        $resumed->finishAuthorization(['code' => 'new-code', 'state' => $server->authorization['state'], 'iss' => 'https://auth.example.com']);
        $this->assertSame('Bearer access-token-1', $resumed->authenticate($this->request())->getHeaderLine('Authorization'));
    }

    public static function offlineAccessRefusals(): iterable
    {
        yield 'authorization endpoint' => [true];
        yield 'token endpoint' => [false];
    }

    #[TestDox('a handler that returns the callback still reports a refusal')]
    public function testSynchronousAuthorizationPreservesErrorResponses(): void
    {
        $server = new FakeOAuthServer();
        $handler = $this->createStub(AuthorizationHandlerInterface::class);
        $handler->method('authorize')->willReturnCallback(static function (string $url): array {
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);

            return ['error' => 'access_denied', 'state' => $query['state'], 'iss' => 'https://auth.example.com'];
        });

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('The authorization server denied the request: access_denied');
        $this->authenticator($server, $handler)->handleChallenge($this->request(), $server->challenge());
    }

    #[TestDox('a storage without pending authorizations still works with a handler that returns the callback')]
    public function testSynchronousAuthorizationSupportsExistingCredentialStorage(): void
    {
        $server = new FakeOAuthServer();
        $storage = $this->createMock(CredentialStorageInterface::class);
        $storage->method('synchronize')->willReturnCallback(static fn (callable $operation): mixed => $operation());
        $storage->expects($this->once())->method('saveToken')->with('https://auth.example.com', self::tokenKey(), $this->isInstanceOf(AccessToken::class));

        $authenticator = $this->authenticator($server, storage: $storage);
        $this->assertTrue($authenticator->handleChallenge($this->request(), $server->challenge()));
        $this->assertSame('Bearer access-token-1', $authenticator->authenticate($this->request())->getHeaderLine('Authorization'));
    }

    #[TestDox('the redirect handler needs a storage that keeps pending authorizations')]
    public function testDeferredAuthorizationRequiresPendingStorage(): void
    {
        $server = new FakeOAuthServer();
        $storage = $this->createStub(CredentialStorageInterface::class);
        $storage->method('synchronize')->willReturnCallback(static fn (callable $operation): mixed => $operation());
        $authenticator = $this->authenticator($server, new RedirectAuthorizationHandler(), $storage);

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('requires PendingAuthorizationStorageInterface');
        $authenticator->handleChallenge($this->request(), $server->challenge());
    }

    #[TestDox('the secret of a configured client stays out of a pending authorization')]
    public function testDeferredAuthorizationDoesNotStoreTheClientSecret(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'mcp-pending-');
        $server = new FakeOAuthServer(tokenEndpointAuthMethods: ['client_secret_post']);
        $configuration = OAuth::forApplication('test')->setClientCredentials('known-client', 'known-secret')->setExpectedIssuer('https://auth.example.com');

        try {
            $callback = $this->startPending($server, new FileCredentialStorage($path), $configuration);
            $this->assertStringNotContainsString('known-secret', (string) file_get_contents($path));

            $this->authenticator($server, storage: new FileCredentialStorage($path), configuration: $configuration)->finishAuthorization($callback);
            $this->assertSame('known-client', $server->token['client_id'] ?? null);
            $this->assertSame('known-secret', $server->token['client_secret'] ?? null);
        } finally {
            $this->removeStorage($path);
        }
    }

    #[TestDox('a pending authorization is not finished with an authorization server other than the expected one')]
    public function testDeferredAuthorizationChecksTheExpectedIssuer(): void
    {
        $server = new FakeOAuthServer();
        $storage = new InMemoryCredentialStorage();
        $callback = $this->startPending($server, $storage);
        $configuration = OAuth::forApplication('test')->setClientCredentials('known-client')->setExpectedIssuer('https://other.example.com');

        try {
            $this->authenticator($server, storage: $storage, configuration: $configuration)->finishAuthorization($callback);
            $this->fail('Expected the pending authorization to be refused.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('only "https://other.example.com" is expected', $e->getMessage());
            $this->assertNotContains('https://auth.example.com/token', $server->requested);
        }
    }

    #[TestDox('a pending authorization started with another client is not finished')]
    public function testDeferredAuthorizationRefusesAnotherClient(): void
    {
        $server = new FakeOAuthServer();
        $storage = new InMemoryCredentialStorage();
        $callback = $this->startPending($server, $storage, OAuth::forApplication('test')->setClientCredentials('known-client')->setExpectedIssuer('https://auth.example.com'));
        $configuration = OAuth::forApplication('test')->setClientCredentials('other-client')->setExpectedIssuer('https://auth.example.com');

        try {
            $this->authenticator($server, storage: $storage, configuration: $configuration)->finishAuthorization($callback);
            $this->fail('Expected the pending authorization to be refused.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('"known-client"', $e->getMessage());
            $this->assertNotContains('https://auth.example.com/token', $server->requested);
        }
    }

    #[TestDox('a pending authorization is finished with its client after another flow registered a new one')]
    public function testDeferredAuthorizationKeepsItsClientAfterAReRegistration(): void
    {
        $server = new FakeOAuthServer();
        $storage = new InMemoryCredentialStorage();
        $callback = $this->startPending($server, $storage);
        $storage->saveClientRegistration('https://auth.example.com', new ClientRegistration('newer-client', 'newer-secret', TokenEndpointAuthMethod::ClientSecretPost, true, scopes: ['mcp:read', 'mcp:write']));

        $authenticator = $this->authenticator($server, storage: $storage);
        $authenticator->finishAuthorization($callback);

        $this->assertSame('registered-client', $server->token['client_id'] ?? null);
        $this->assertSame('newer-client', $storage->getClientRegistration('https://auth.example.com')?->clientId);
    }

    #[TestDox('the token of a pending authorization finished after a re-registration is not used by the new client')]
    public function testTheNewClientDoesNotUseTheTokenOfTheReplacedOne(): void
    {
        $server = new FakeOAuthServer(refreshTokens: true);
        $storage = new InMemoryCredentialStorage();
        $callback = $this->startPending($server, $storage);
        $storage->saveClientRegistration('https://auth.example.com', new ClientRegistration('newer-client', 'newer-secret', TokenEndpointAuthMethod::ClientSecretPost, true, scopes: ['mcp:read', 'mcp:write']));
        $this->authenticator($server, storage: $storage)->finishAuthorization($callback);
        $this->assertSame('registered-client', $storage->getToken('https://auth.example.com', self::tokenKey())?->clientId);
        $server->authorization = [];

        $authenticator = $this->authenticator($server, storage: $storage);
        $authenticator->handleChallenge($this->request(), $server->challenge());

        $this->assertNotSame([], $server->authorization);
        $this->assertSame('newer-client', $server->token['client_id'] ?? null);
        $this->assertSame('newer-client', $storage->getToken('https://auth.example.com', self::tokenKey())?->clientId);
    }

    #[TestDox('a stored refresh token of another client is not spent')]
    public function testDoesNotRefreshATokenOfAnotherRegistration(): void
    {
        $server = new FakeOAuthServer(refreshTokens: true);
        $storage = new InMemoryCredentialStorage();
        $storage->saveClientRegistration('https://auth.example.com', new ClientRegistration('newer-client', 'newer-secret', TokenEndpointAuthMethod::ClientSecretPost, true, scopes: ['mcp:read', 'mcp:write']));
        $storage->saveToken('https://auth.example.com', self::tokenKey(), new AccessToken('expired', 'Bearer', time() - 60, 'older-refresh-token', [], 'older-client'));

        $this->authenticator($server, storage: $storage)->handleChallenge($this->request(), $server->challenge());

        $this->assertSame('authorization_code', $server->token['grant_type'] ?? null);
        $this->assertNotSame([], $server->authorization);
    }

    #[TestDox('a stored token without a client is used as before')]
    public function testUsesAStoredTokenOfAnUnknownClient(): void
    {
        $server = new FakeOAuthServer();
        $storage = new InMemoryCredentialStorage();
        $storage->saveToken('https://auth.example.com', self::tokenKey(), new AccessToken('stored', 'Bearer', time() + 3600));

        $authenticator = $this->authenticator($server, storage: $storage);
        $authenticator->handleChallenge($this->request(), $server->challenge());

        $this->assertSame([], $server->authorization);
        $this->assertSame('Bearer stored', $authenticator->authenticate($this->request())->getHeaderLine('Authorization'));
    }

    #[TestDox('a refused callback keeps the registration of another flow')]
    public function testDeferredAuthorizationKeepsANewerRegistrationOnInvalidClient(): void
    {
        $server = new FakeOAuthServer();
        $storage = new InMemoryCredentialStorage();
        $callback = $this->startPending($server, $storage);
        $storage->saveClientRegistration('https://auth.example.com', new ClientRegistration('newer-client', 'newer-secret', TokenEndpointAuthMethod::ClientSecretPost, true));
        $server->unknownClient = 'registered-client';

        try {
            $this->authenticator($server, storage: $storage)->finishAuthorization($callback);
            $this->fail('Expected invalid_client.');
        } catch (OAuthErrorException $e) {
            $this->assertSame('invalid_client', $e->error);
        }

        $this->assertSame('newer-client', $storage->getClientRegistration('https://auth.example.com')?->clientId);
    }

    #[TestDox('a refused callback checks and drops the registration under the storage lock')]
    public function testDeferredAuthorizationForgetsUnderTheLock(): void
    {
        $server = new FakeOAuthServer();
        $storage = new class implements PendingAuthorizationStorageInterface {
            /** @var array<string, bool> */
            public array $synchronized = [];

            private readonly InMemoryCredentialStorage $storage;

            private bool $locked = false;

            public function __construct()
            {
                $this->storage = new InMemoryCredentialStorage();
            }

            public function savePendingAuthorization(PendingAuthorization $authorization): void
            {
                $this->storage->savePendingAuthorization($authorization);
            }

            public function consumePendingAuthorization(string $state): ?PendingAuthorization
            {
                return $this->storage->consumePendingAuthorization($state);
            }

            public function getClientRegistration(string $issuer): ?ClientRegistration
            {
                $this->synchronized['get'] = $this->locked;

                return $this->storage->getClientRegistration($issuer);
            }

            public function saveClientRegistration(string $issuer, ClientRegistration $registration): void
            {
                $this->storage->saveClientRegistration($issuer, $registration);
            }

            public function getToken(string $issuer, string $resource): ?AccessToken
            {
                return $this->storage->getToken($issuer, $resource);
            }

            public function saveToken(string $issuer, string $resource, AccessToken $token): void
            {
                $this->storage->saveToken($issuer, $resource, $token);
            }

            public function forget(?string $issuer = null): void
            {
                $this->synchronized['forget'] = $this->locked;
                $this->storage->forget($issuer);
            }

            public function synchronize(callable $operation): mixed
            {
                $this->locked = true;

                try {
                    return $operation();
                } finally {
                    $this->locked = false;
                }
            }
        };
        $callback = $this->startPending($server, $storage);
        $server->unknownClient = 'registered-client';

        try {
            $this->authenticator($server, storage: $storage)->finishAuthorization($callback);
            $this->fail('Expected invalid_client.');
        } catch (OAuthErrorException $e) {
            $this->assertSame('invalid_client', $e->error);
        }

        $this->assertSame(['get' => true, 'forget' => true], $storage->synchronized);
        $this->assertNull($storage->getClientRegistration('https://auth.example.com'));
    }

    #[TestDox('a registration the authorization server forgot is dropped when the callback is refused')]
    public function testDeferredAuthorizationForgetsARefusedRegistration(): void
    {
        $server = new FakeOAuthServer();
        $storage = new InMemoryCredentialStorage();
        $callback = $this->startPending($server, $storage);
        $server->unknownClient = 'registered-client';

        try {
            $this->authenticator($server, storage: $storage)->finishAuthorization($callback);
            $this->fail('Expected invalid_client.');
        } catch (OAuthErrorException $e) {
            $this->assertSame('invalid_client', $e->error);
        }

        $this->assertNull($storage->getClientRegistration('https://auth.example.com'));
    }

    /**
     * @return array<string, string>
     */
    private function startPending(FakeOAuthServer $server, CredentialStorageInterface $storage, ?OAuth $configuration = null): array
    {
        try {
            $this->authenticator($server, new RedirectAuthorizationHandler(), $storage, $configuration)->handleChallenge($this->request(), $server->challenge());
            $this->fail('Expected an authorization redirect.');
        } catch (AuthorizationPendingException $e) {
            $server->recordAuthorization($e->authorizationUrl);
        }

        return ['code' => 'test-code', 'state' => $server->authorization['state'], 'iss' => 'https://auth.example.com'];
    }

    private function removeStorage(string $path): void
    {
        $lockPrefix = \dirname($path).'/.'.basename($path);

        foreach ([$path, $lockPrefix.'.lock', $lockPrefix.'.refresh.lock'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function loopbackIssuerProvider(): iterable
    {
        yield 'an IPv4 address' => ['http://127.0.0.1:9000'];
        yield 'another IPv4 loopback address' => ['http://127.1.2.3:9000'];
        yield 'an IPv6 address' => ['http://[::1]:9000'];
        yield 'localhost' => ['http://localhost:9000'];
        yield 'a name below localhost' => ['http://admin.localhost:9000'];
        yield 'https on loopback' => ['https://127.0.0.1:9000'];
    }

    #[DataProvider('loopbackIssuerProvider')]
    #[TestDox('a remote server can not make the client request its own loopback: $_dataName')]
    public function testRefusesALoopbackIssuerOfARemoteServer(string $issuer): void
    {
        $server = new FakeOAuthServer(authorizationServer: $issuer);

        try {
            $this->authenticator($server)->handleChallenge($this->request(), $server->challenge());
            $this->fail('The loopback authorization server was not refused.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('loopback', $e->getMessage());
        }

        $this->assertSame([], array_filter($server->requested, static fn (string $url): bool => str_starts_with($url, $issuer)));
    }

    #[TestWith(['https://169.254.169.254'])]
    #[TestWith(['https://10.0.0.5'])]
    #[TestWith(['https://[fd00::1]'])]
    #[TestDox('a remote server can not make the client request an address of a private network')]
    public function testRefusesAPrivateNetworkIssuerOfARemoteServer(string $issuer): void
    {
        $server = new FakeOAuthServer(authorizationServer: $issuer);

        try {
            $this->authenticator($server)->handleChallenge($this->request(), $server->challenge());
            $this->fail('The authorization server in a private network was not refused.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('private network', $e->getMessage());
        }

        $this->assertSame([], array_filter($server->requested, static fn (string $url): bool => str_starts_with($url, $issuer)));
    }

    #[TestDox('an application can allow an authorization server in a private network with the expected issuer')]
    public function testExpectedIssuerAllowsAPrivateNetworkIssuer(): void
    {
        $server = new FakeOAuthServer(authorizationServer: 'https://10.0.0.5');
        $configuration = OAuth::forApplication('test')->setExpectedIssuer('https://10.0.0.5');

        try {
            $this->authenticator($server, configuration: $configuration)->handleChallenge($this->request(), $server->challenge());
            $this->fail('The fake server has no metadata for this issuer.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('No usable metadata', $e->getMessage());
        }

        $this->assertNotSame([], array_filter($server->requested, static fn (string $url): bool => str_contains($url, '10.0.0.5')));
    }

    #[TestDox('another type of token from the identity provider is not presented as a grant')]
    public function testCrossAppAccessRefusesAnotherTokenType(): void
    {
        $server = new FakeOAuthServer(issuedTokenType: 'urn:ietf:params:oauth:token-type:access_token');
        $oauth = OAuth::forApplication('test')
            ->setClientCredentials('known-client', 'known-secret')
            ->setExpectedIssuer('https://auth.example.com')
            ->setCrossAppAccess(new CrossAppAccess('https://idp.example.com/token', 'an-id-token'));

        try {
            $this->authenticator($server, configuration: $oauth)->handleChallenge($this->request(), $server->challenge());
            $this->fail('The other type of token was presented as a grant.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('returned no authorization grant', $e->getMessage());
        }

        $this->assertNotContains('https://auth.example.com/token', $server->requested);
    }

    #[TestDox('an authorization endpoint on another origin needs iss, so a relayed code can not leave the real server')]
    public function testRefusesAnAuthorizationEndpointOnAnotherOriginWithoutIss(): void
    {
        $server = new FakeOAuthServer(authorizationEndpoint: 'https://login.example.com/authorize', announcesIssuer: false);

        try {
            $this->authenticator($server)->handleChallenge($this->request(), $server->challenge());
            $this->fail('The authorization endpoint on another origin was not refused.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('setExpectedIssuer', $e->getMessage());
        }

        $this->assertNotContains('https://auth.example.com/register', $server->requested);
        $this->assertSame([], $server->authorization);
    }

    #[TestDox('an authorization endpoint on another origin is fine with iss')]
    public function testAcceptsAnAuthorizationEndpointOnAnotherOriginWithIss(): void
    {
        $server = new FakeOAuthServer(authorizationEndpoint: 'https://login.example.com/authorize');

        $this->assertTrue($this->authenticator($server)->handleChallenge($this->request(), $server->challenge()));
    }

    #[TestDox('an authorization endpoint on another origin is fine with an expected issuer')]
    public function testAcceptsAnAuthorizationEndpointOnAnotherOriginWithAnExpectedIssuer(): void
    {
        $server = new FakeOAuthServer(authorizationEndpoint: 'https://login.example.com/authorize', announcesIssuer: false);
        $configuration = OAuth::forApplication('test')->setExpectedIssuer('https://auth.example.com');

        $this->assertTrue($this->authenticator($server, configuration: $configuration)->handleChallenge($this->request(), $server->challenge()));
    }

    #[TestDox('an authorization endpoint on the origin of the issuer needs no iss')]
    public function testAcceptsAnAuthorizationEndpointOnTheSameOriginWithoutIss(): void
    {
        $server = new FakeOAuthServer(announcesIssuer: false);

        $this->assertTrue($this->authenticator($server)->handleChallenge($this->request(), $server->challenge()));
    }

    #[TestDox('an application can allow a loopback authorization server with the expected issuer')]
    public function testExpectedIssuerAllowsALoopbackIssuer(): void
    {
        $server = new FakeOAuthServer(authorizationServer: 'http://127.0.0.1:2375');
        $configuration = OAuth::forApplication('test')->setClientCredentials('known-client')->setExpectedIssuer('http://127.0.0.1:2375');

        try {
            $this->authenticator($server, configuration: $configuration)->handleChallenge($this->request(), $server->challenge());
            $this->fail('The fake server has no metadata for this issuer.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('No usable metadata', $e->getMessage());
        }

        $this->assertNotSame([], array_filter($server->requested, static fn (string $url): bool => str_contains($url, '127.0.0.1')));
    }

    #[TestDox('a server on plain http is refused before anything is fetched')]
    public function testRefusesAnInsecureServer(): void
    {
        $server = new FakeOAuthServer();
        $request = (new Psr17Factory())->createRequest('POST', 'http://mcp.example.com/mcp');

        try {
            $this->authenticator($server)->handleChallenge($request, $server->challenge());
            $this->fail('The insecure server was not refused.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('http://mcp.example.com/mcp', $e->getMessage());
        }

        $this->assertSame([], $server->requested);
    }

    #[TestDox('legacy discovery does not make a server on plain http acceptable')]
    public function testLegacyDiscoveryRefusesAnInsecureServer(): void
    {
        $server = new FakeOAuthServer();
        $request = (new Psr17Factory())->createRequest('POST', 'http://mcp.example.com/mcp');
        $authenticator = $this->authenticator($server, configuration: OAuth::forApplication('test')->setLegacyDiscovery(true));

        $this->expectException(AuthorizationException::class);

        $authenticator->handleChallenge($request, $server->challenge());
    }

    #[TestDox('a server without an authorization endpoint is refused before the browser opens')]
    public function testRefusesAMissingAuthorizationEndpoint(): void
    {
        $server = new FakeOAuthServer(hasAuthorizationEndpoint: false);

        try {
            $this->authenticator($server)->handleChallenge($this->request(), $server->challenge());
            $this->fail('The missing authorization endpoint was not refused.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('no authorization endpoint', $e->getMessage());
        }

        $this->assertSame([], $server->authorization);
        $this->assertNotContains('https://auth.example.com/token', $server->requested);
    }

    #[TestDox('a client secret never reaches an authorization server other than the expected one')]
    public function testRefusesAnUnexpectedIssuer(): void
    {
        $server = new FakeOAuthServer();
        $authenticator = $this->authenticator($server, configuration: OAuth::forApplication('test')
            ->setClientCredentials('known-client', 'known-secret')
            ->setExpectedIssuer('https://trusted.example.com'));

        try {
            $authenticator->handleChallenge($this->request(), $server->challenge());
            $this->fail('The unexpected issuer was not refused.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('https://trusted.example.com', $e->getMessage());
        }

        $this->assertSame([], $server->authorization);
        $this->assertSame([], $server->token);
        $this->assertNotContains('https://auth.example.com/token', $server->requested);
    }

    #[TestDox('a step-up challenge authorizes again, even if the token reports no scopes to compare')]
    public function testStepUpDoesNotRefreshATokenWithoutReportedScopes(): void
    {
        $server = new FakeOAuthServer(refreshTokens: true);
        $storage = new InMemoryCredentialStorage();
        $authenticator = $this->authenticator($server, storage: $storage);

        $authenticator->handleChallenge($this->request(), $server->challenge());
        $rejected = $authenticator->authenticate($this->request());
        $authenticator->handleChallenge($rejected, $server->challenge(['admin'], 403, 'insufficient_scope'));

        $this->assertSame('authorization_code', $server->token['grant_type'] ?? null);
        $this->assertSame('admin', $server->authorization['scope'] ?? null);
    }

    #[TestDox('a refreshed token keeps the stored scopes when the response names none')]
    public function testRefreshKeepsTheStoredScopes(): void
    {
        $server = new FakeOAuthServer(refreshTokens: true);
        $storage = new InMemoryCredentialStorage();
        $storage->saveToken('https://auth.example.com', self::tokenKey(), new AccessToken('expired', 'Bearer', time() - 60, 'a-refresh-token', ['mcp:read', 'mcp:write']));

        $this->authenticator($server, storage: $storage)->handleChallenge($this->request(), $server->challenge(['mcp:read']));

        $this->assertSame('refresh_token', $server->token['grant_type'] ?? null);
        $this->assertSame(['mcp:read', 'mcp:write'], $storage->getToken('https://auth.example.com', self::tokenKey())?->scopes);
    }

    #[TestDox('a refresh does not record scopes the authorization server did not grant')]
    public function testRefreshDoesNotInventScopes(): void
    {
        $server = new FakeOAuthServer(refreshTokens: true);
        $storage = new InMemoryCredentialStorage();
        $storage->saveToken('https://auth.example.com', self::tokenKey(), new AccessToken('expired', 'Bearer', time() - 60, 'a-refresh-token'));

        $this->authenticator($server, storage: $storage)->handleChallenge($this->request(), $server->challenge(['admin']));

        $this->assertSame('refresh_token', $server->token['grant_type'] ?? null);
        $this->assertSame([], $storage->getToken('https://auth.example.com', self::tokenKey())?->scopes);
    }

    #[TestDox('a new redirect URI gets a new registration, as the old one would be refused')]
    public function testRegistersAgainForAnotherRedirectUri(): void
    {
        $server = new FakeOAuthServer();
        $storage = new InMemoryCredentialStorage();
        $storage->saveClientRegistration('https://auth.example.com', new ClientRegistration('old-client', dynamic: true, redirectUris: ['http://127.0.0.1:9999/callback']));

        $this->authenticator($server, storage: $storage)->handleChallenge($this->request(), $server->challenge());

        $this->assertSame('registered-client', $server->authorization['client_id'] ?? null);
        $this->assertSame([OAuth::DEFAULT_REDIRECT_URI], $storage->getClientRegistration('https://auth.example.com')?->redirectUris);
    }

    #[TestDox('a registration for the same redirect URI is reused')]
    public function testReusesARegistrationForTheSameRedirectUri(): void
    {
        $server = new FakeOAuthServer();
        $storage = new InMemoryCredentialStorage();
        $storage->saveClientRegistration('https://auth.example.com', new ClientRegistration('stored-client', dynamic: true, redirectUris: [OAuth::DEFAULT_REDIRECT_URI]));

        $this->authenticator($server, storage: $storage)->handleChallenge($this->request(), $server->challenge());

        $this->assertNotContains('https://auth.example.com/register', $server->requested);
        $this->assertSame('stored-client', $server->authorization['client_id'] ?? null);
    }

    #[TestDox('a registered client the authorization server no longer knows registers again')]
    public function testRegistersAgainWhenTheClientIsUnknown(): void
    {
        $server = new FakeOAuthServer(refreshTokens: true);
        $server->unknownClient = 'forgotten-client';
        $storage = new InMemoryCredentialStorage();
        $storage->saveClientRegistration('https://auth.example.com', new ClientRegistration('forgotten-client', dynamic: true));
        $storage->saveToken('https://auth.example.com', self::tokenKey(), new AccessToken('expired', 'Bearer', time() - 60, 'a-refresh-token'));

        $authenticator = $this->authenticator($server, storage: $storage);
        $authenticator->handleChallenge($this->request(), $server->challenge());

        $this->assertContains('https://auth.example.com/register', $server->requested);
        $this->assertSame('registered-client', $server->token['client_id'] ?? null);
        $this->assertSame('authorization_code', $server->token['grant_type'] ?? null);
        $this->assertSame('registered-client', $storage->getClientRegistration('https://auth.example.com')?->clientId);
        $this->assertSame('Bearer access-token-1', $authenticator->authenticate($this->request())->getHeaderLine('Authorization'));
    }

    #[TestDox('a code the unknown client cannot exchange fails once, and the next attempt registers again')]
    public function testDropsAnUnknownClientAfterTheCodeExchange(): void
    {
        $server = new FakeOAuthServer();
        $server->unknownClient = 'forgotten-client';
        $storage = new InMemoryCredentialStorage();
        $storage->saveClientRegistration('https://auth.example.com', new ClientRegistration('forgotten-client', dynamic: true));
        $authenticator = $this->authenticator($server, storage: $storage);

        try {
            $authenticator->handleChallenge($this->request(), $server->challenge());
            $this->fail('The unknown client should have failed.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('invalid_client', $e->getMessage());
        }

        $this->assertNotContains('https://auth.example.com/register', $server->requested);
        $this->assertNull($storage->getClientRegistration('https://auth.example.com'));

        $authenticator->handleChallenge($this->request(), $server->challenge());

        $this->assertSame('registered-client', $server->token['client_id'] ?? null);
    }

    #[TestDox('an unknown client on a refresh keeps the client another worker registered meanwhile')]
    public function testRefreshKeepsAClientRegisteredByAnotherWorker(): void
    {
        $server = new FakeOAuthServer(refreshTokens: true);
        $server->unknownClient = 'forgotten-client';
        $storage = $this->storageWithAnotherWorkerRegistering();
        $storage->saveToken('https://auth.example.com', self::tokenKey(), new AccessToken('expired', 'Bearer', time() - 60, 'a-refresh-token'));

        $this->authenticator($server, storage: $storage)->handleChallenge($this->request(), $server->challenge());

        $this->assertSame([], $server->registration);
        $this->assertSame('other-worker-client', $server->token['client_id'] ?? null);
        $this->assertSame('other-worker-client', $storage->getClientRegistration('https://auth.example.com')?->clientId);
    }

    #[TestDox('an unknown client on the code exchange keeps the client another worker registered meanwhile')]
    public function testCodeExchangeKeepsAClientRegisteredByAnotherWorker(): void
    {
        $server = new FakeOAuthServer();
        $server->unknownClient = 'forgotten-client';
        $storage = $this->storageWithAnotherWorkerRegistering();

        try {
            $this->authenticator($server, storage: $storage)->handleChallenge($this->request(), $server->challenge());
            $this->fail('The unknown client should have failed.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('invalid_client', $e->getMessage());
        }

        $this->assertSame('other-worker-client', $storage->getClientRegistration('https://auth.example.com')?->clientId);
    }

    #[TestDox('a client that was not registered dynamically is not replaced when it is unknown')]
    public function testDoesNotReplaceAConfiguredClient(): void
    {
        $server = new FakeOAuthServer();
        $server->unknownClient = 'known-client';
        $authenticator = $this->authenticator($server, configuration: OAuth::forApplication('test')->setClientCredentials('known-client')->setExpectedIssuer('https://auth.example.com'));

        try {
            $authenticator->handleChallenge($this->request(), $server->challenge());
            $this->fail('The unknown client should have failed.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('invalid_client', $e->getMessage());
        }

        $this->assertNotContains('https://auth.example.com/register', $server->requested);
    }

    #[TestDox('a configured client the token endpoint refuses on a refresh fails before the user signs in')]
    public function testConfiguredClientRefusedOnRefreshFailsFast(): void
    {
        $server = new FakeOAuthServer(refreshTokens: true);
        $server->unknownClient = 'known-client';
        $storage = new InMemoryCredentialStorage();
        $storage->saveToken('https://auth.example.com', self::tokenKey(clientId: 'known-client'), new AccessToken('expired', 'Bearer', time() - 60, 'refresh'));
        $configuration = OAuth::forApplication('test')->setClientCredentials('known-client')->setExpectedIssuer('https://auth.example.com');

        try {
            $this->authenticator($server, storage: $storage, configuration: $configuration)->handleChallenge($this->request(), $server->challenge());
            $this->fail('The refused client should have failed.');
        } catch (OAuthErrorException $e) {
            $this->assertSame('invalid_client', $e->error);
            $this->assertStringContainsString('setClientCredentials()', $e->getMessage());
        }

        $this->assertSame([], $server->authorization);
        $this->assertNotNull($storage->getToken('https://auth.example.com', self::tokenKey(clientId: 'known-client')));
    }

    #[TestDox('an error that only mentions a refused scope in its text does not send the user back')]
    public function testErrorDescriptionDoesNotTriggerTheOfflineAccessFallback(): void
    {
        $server = new FakeOAuthServer(serverScopes: ['offline_access']);
        $handler = new class implements AuthorizationHandlerInterface {
            public int $calls = 0;

            public function authorize(string $authorizationUrl, string $redirectUri): array
            {
                ++$this->calls;
                parse_str((string) parse_url($authorizationUrl, \PHP_URL_QUERY), $query);

                return ['error' => 'access_denied', 'error_description' => 'not_allowed', 'iss' => 'https://auth.example.com', 'state' => \is_string($query['state'] ?? null) ? $query['state'] : ''];
            }
        };

        try {
            $this->authenticator($server, $handler)->handleChallenge($this->request(), $server->challenge());
            $this->fail('The denied authorization should have failed.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('access_denied', $e->getMessage());
        }

        $this->assertSame(1, $handler->calls);
    }

    #[TestDox('an offline_access refused at the authorization endpoint is given up')]
    public function testGivesUpOfflineAccessRefusedAtTheAuthorizationEndpoint(): void
    {
        $server = new FakeOAuthServer(serverScopes: ['offline_access']);
        $handler = new class(new StubAuthorizationHandler($server)) implements AuthorizationHandlerInterface {
            public int $calls = 0;

            public function __construct(private readonly AuthorizationHandlerInterface $handler)
            {
            }

            public function authorize(string $authorizationUrl, string $redirectUri): array
            {
                if (1 === ++$this->calls) {
                    parse_str((string) parse_url($authorizationUrl, \PHP_URL_QUERY), $query);

                    return ['error' => 'invalid_scope', 'iss' => 'https://auth.example.com', 'state' => \is_string($query['state'] ?? null) ? $query['state'] : ''];
                }

                return $this->handler->authorize($authorizationUrl, $redirectUri);
            }
        };

        $this->authenticator($server, $handler)->handleChallenge($this->request(), $server->challenge());

        $this->assertSame(2, $handler->calls);
        $this->assertArrayNotHasKey('scope', $server->authorization);
    }

    #[TestDox('a scope and a code of "0" reach the authorization server')]
    public function testKeepsAScopeAndACodeOfZero(): void
    {
        $server = new FakeOAuthServer();
        $handler = new class($server) implements AuthorizationHandlerInterface {
            public function __construct(private readonly FakeOAuthServer $server)
            {
            }

            public function authorize(string $authorizationUrl, string $redirectUri): array
            {
                $this->server->recordAuthorization($authorizationUrl);
                parse_str((string) parse_url($authorizationUrl, \PHP_URL_QUERY), $query);

                return ['code' => '0', 'state' => \is_string($query['state'] ?? null) ? $query['state'] : '', 'iss' => 'https://auth.example.com'];
            }
        };

        $this->authenticator($server, $handler)->handleChallenge($this->request(), $server->challenge(['0']));

        $this->assertSame('0', $server->authorization['scope'] ?? null);
        $this->assertSame('0', $server->token['code'] ?? null);
    }

    #[TestDox('a token that is about to expire is refreshed before the request is sent')]
    public function testRefreshesBeforeSending(): void
    {
        $server = new FakeOAuthServer(refreshTokens: true);
        $storage = new InMemoryCredentialStorage();
        $authenticator = $this->authenticator($server, storage: $storage);
        $authenticator->handleChallenge($this->request(), $server->challenge());
        self::ageToken($authenticator, $storage);

        $request = $authenticator->authenticate($this->request());

        $this->assertSame('refresh_token', $server->token['grant_type'] ?? null);
        $this->assertSame('Bearer access-token-2', $request->getHeaderLine('Authorization'));
    }

    #[TestDox('a refused refresh before sending keeps the token until it expires, and leaves the rest to the server\'s challenge')]
    public function testRefusedRefreshBeforeSendingKeepsTheToken(): void
    {
        $server = new FakeOAuthServer(refreshTokens: true);
        $storage = new InMemoryCredentialStorage();
        $authenticator = $this->authenticator($server, storage: $storage);
        $authenticator->handleChallenge($this->request(), $server->challenge());
        self::ageToken($authenticator, $storage);
        $server->refreshAnswer = new Response(400, [], (string) json_encode(['error' => 'invalid_client']));

        $request = $authenticator->authenticate($this->request());

        $this->assertSame('refresh_token', $server->token['grant_type'] ?? null);
        $this->assertSame('Bearer access-token-1', $request->getHeaderLine('Authorization'));
    }

    #[TestWith([400, 'invalid_grant'])]
    #[TestWith([503, 'temporarily_unavailable'])]
    #[TestDox('a failed refresh before sending is not tried again for the same token: $_dataName')]
    public function testFailedRefreshBeforeSendingIsNotRepeated(int $status, string $error): void
    {
        $server = new FakeOAuthServer(refreshTokens: true);
        $storage = new InMemoryCredentialStorage();
        $authenticator = $this->authenticator($server, storage: $storage);
        $authenticator->handleChallenge($this->request(), $server->challenge());
        self::ageToken($authenticator, $storage);
        $server->refreshAnswer = new Response($status, [], (string) json_encode(['error' => $error]));
        $tokenRequests = \count(array_filter($server->requested, static fn (string $url): bool => str_ends_with($url, '/token')));

        $authenticator->authenticate($this->request());
        $request = $authenticator->authenticate($this->request());

        $this->assertCount($tokenRequests + 1, array_filter($server->requested, static fn (string $url): bool => str_ends_with($url, '/token')));
        $this->assertSame('Bearer access-token-1', $request->getHeaderLine('Authorization'));
    }

    #[TestDox('a token that lives shorter than the leeway is refreshed before sending at most once')]
    public function testShortLivedTokensAreNotRefreshedBeforeEveryRequest(): void
    {
        $server = new FakeOAuthServer(refreshTokens: true);
        $server->expiresIn = 20;
        $authenticator = $this->authenticator($server);
        $authenticator->handleChallenge($this->request(), $server->challenge());
        $tokenRequests = \count(array_filter($server->requested, static fn (string $url): bool => str_ends_with($url, '/token')));

        for ($i = 0; $i < 3; ++$i) {
            $request = $authenticator->authenticate($this->request());
        }

        $this->assertCount($tokenRequests, array_filter($server->requested, static fn (string $url): bool => str_ends_with($url, '/token')));
        $this->assertSame('Bearer access-token-1', $request->getHeaderLine('Authorization'));
    }

    #[TestDox('a storage failure during the refresh before sending keeps the token until it expires')]
    public function testStorageFailureBeforeSendingKeepsTheToken(): void
    {
        $server = new FakeOAuthServer(refreshTokens: true);
        $storage = new class implements CredentialStorageInterface {
            public bool $broken = false;

            private readonly InMemoryCredentialStorage $storage;

            public function __construct()
            {
                $this->storage = new InMemoryCredentialStorage();
            }

            public function getClientRegistration(string $issuer): ?ClientRegistration
            {
                return $this->storage->getClientRegistration($issuer);
            }

            public function saveClientRegistration(string $issuer, ClientRegistration $registration): void
            {
                $this->storage->saveClientRegistration($issuer, $registration);
            }

            public function getToken(string $issuer, string $resource): ?AccessToken
            {
                return $this->storage->getToken($issuer, $resource);
            }

            public function saveToken(string $issuer, string $resource, AccessToken $token): void
            {
                $this->storage->saveToken($issuer, $resource, $token);
            }

            public function forget(?string $issuer = null): void
            {
                $this->storage->forget($issuer);
            }

            public function synchronize(callable $operation): mixed
            {
                if ($this->broken) {
                    throw new RuntimeException('Could not open the credential lock file.');
                }

                return $this->storage->synchronize($operation);
            }
        };
        $authenticator = $this->authenticator($server, storage: $storage);
        $authenticator->handleChallenge($this->request(), $server->challenge());
        self::ageToken($authenticator, $storage);
        $storage->broken = true;

        $request = $authenticator->authenticate($this->request());

        $this->assertSame('Bearer access-token-1', $request->getHeaderLine('Authorization'));
    }

    #[TestDox('a storage failure while looking up the client of a stored token keeps the token until it expires')]
    public function testRegistrationLookupFailureBeforeSendingKeepsTheToken(): void
    {
        $server = new FakeOAuthServer(refreshTokens: true);
        $storage = new class implements CredentialStorageInterface {
            public bool $broken = false;

            private readonly InMemoryCredentialStorage $storage;

            public function __construct()
            {
                $this->storage = new InMemoryCredentialStorage();
            }

            public function getClientRegistration(string $issuer): ?ClientRegistration
            {
                if ($this->broken) {
                    throw new RuntimeException('Could not read the keychain.');
                }

                return $this->storage->getClientRegistration($issuer);
            }

            public function saveClientRegistration(string $issuer, ClientRegistration $registration): void
            {
                $this->storage->saveClientRegistration($issuer, $registration);
            }

            public function getToken(string $issuer, string $resource): ?AccessToken
            {
                return $this->storage->getToken($issuer, $resource);
            }

            public function saveToken(string $issuer, string $resource, AccessToken $token): void
            {
                $this->storage->saveToken($issuer, $resource, $token);
            }

            public function forget(?string $issuer = null): void
            {
                $this->storage->forget($issuer);
            }

            public function synchronize(callable $operation): mixed
            {
                return $this->storage->synchronize($operation);
            }
        };
        $storage->saveToken('https://auth.example.com', self::tokenKey(), new AccessToken('stored', 'Bearer', time() + 3600, 'a-refresh-token'));
        $authenticator = $this->authenticator($server, storage: $storage);
        $authenticator->handleChallenge($this->request(), $server->challenge());

        // The stored token was reused without resolving a client; let it come close to its expiry.
        (new \ReflectionProperty($authenticator, 'token'))->setValue($authenticator, new AccessToken('stored', 'Bearer', time() + 10, 'a-refresh-token'));
        $storage->broken = true;

        $request = $authenticator->authenticate($this->request());

        $this->assertSame('Bearer stored', $request->getHeaderLine('Authorization'));
    }

    #[TestDox('a token without a refresh token is sent until it expires, without a token request')]
    public function testNoRefreshBeforeSendingWithoutARefreshToken(): void
    {
        $server = new FakeOAuthServer();
        $storage = new InMemoryCredentialStorage();
        $authenticator = $this->authenticator($server, storage: $storage);
        $authenticator->handleChallenge($this->request(), $server->challenge());
        self::ageToken($authenticator, $storage);
        $requests = \count($server->requested);

        $request = $authenticator->authenticate($this->request());

        $this->assertSame('Bearer access-token-1', $request->getHeaderLine('Authorization'));
        $this->assertCount($requests, $server->requested);
    }

    #[TestWith([null, 'refresh_token'])]
    #[TestWith([['authorization_code', 'refresh_token'], 'refresh_token'])]
    #[TestWith([['authorization_code'], 'authorization_code'])]
    #[TestDox('a refresh token is only left unused if the server lists its grants without refresh_token')]
    public function testUsesARefreshTokenUnlessTheGrantIsNotListed(?array $grantTypes, string $expectedGrant): void
    {
        $server = new FakeOAuthServer(refreshTokens: true);
        $server->grantTypes = $grantTypes;
        $storage = new InMemoryCredentialStorage();
        $storage->saveToken('https://auth.example.com', self::tokenKey(), new AccessToken('expired', 'Bearer', time() - 60, 'a-refresh-token'));

        $this->authenticator($server, storage: $storage)->handleChallenge($this->request(), $server->challenge());

        $this->assertSame($expectedGrant, $server->token['grant_type'] ?? null);
    }

    #[TestDox('a token that lives no longer than the expiry margin is still sent')]
    public function testSendsAShortLivedToken(): void
    {
        $server = new FakeOAuthServer();
        $server->expiresIn = 30;
        $authenticator = $this->authenticator($server);

        $authenticator->handleChallenge($this->request(), $server->challenge());

        $this->assertSame('Bearer access-token-1', $authenticator->authenticate($this->request())->getHeaderLine('Authorization'));
    }

    #[TestDox('a stored token that is about to expire is refreshed instead of reused')]
    public function testRefreshesAStoredTokenThatIsAboutToExpire(): void
    {
        $server = new FakeOAuthServer(refreshTokens: true);
        $storage = new InMemoryCredentialStorage();
        $storage->saveToken('https://auth.example.com', self::tokenKey(), new AccessToken('expiring', 'Bearer', time() + 10, 'a-refresh-token'));

        $this->authenticator($server, storage: $storage)->handleChallenge($this->request(), $server->challenge());

        $this->assertSame('refresh_token', $server->token['grant_type'] ?? null);
    }

    #[TestDox('a token stored by another client configuration in the same storage is not taken over')]
    public function testDoesNotTakeOverATokenOfAnotherClient(): void
    {
        $server = new FakeOAuthServer();
        $storage = new InMemoryCredentialStorage();
        $this->authenticator($server, storage: $storage)->handleChallenge($this->request(), $server->challenge(['mcp:read']));
        $this->assertSame('registered-client', $server->authorization['client_id'] ?? null);

        $configured = $this->authenticator($server, storage: $storage, configuration: OAuth::forApplication('test')
            ->setClientCredentials('known-client')
            ->setExpectedIssuer('https://auth.example.com'));
        $configured->handleChallenge($this->request(), $server->challenge(['mcp:read']));

        $this->assertSame('known-client', $server->authorization['client_id'] ?? null);
        $this->assertNotNull($storage->getToken('https://auth.example.com', self::tokenKey()));
        $this->assertNotNull($storage->getToken('https://auth.example.com', self::tokenKey(clientId: 'known-client')));
    }

    #[TestDox('a service account does not take over a token stored for a user of the same client')]
    public function testServiceAccountDoesNotTakeOverAUserToken(): void
    {
        $server = new FakeOAuthServer();
        $storage = new InMemoryCredentialStorage();
        $storage->saveToken('https://auth.example.com', self::tokenKey(clientId: 'known-client'), new AccessToken('user-token', 'Bearer', time() + 3600, null, ['mcp:read']));

        $serviceAccount = $this->authenticator($server, storage: $storage, configuration: OAuth::forServiceAccount('test', 'known-client', 'secret')
            ->setExpectedIssuer('https://auth.example.com'));
        $serviceAccount->handleChallenge($this->request(), $server->challenge(['mcp:read']));

        $this->assertSame('client_credentials', $server->token['grant_type'] ?? null);
        $this->assertNotSame('Bearer user-token', $serviceAccount->authenticate($this->request())->getHeaderLine('Authorization'));
    }

    #[TestDox('a step-up keeps the scopes of a stored token')]
    public function testStepUpKeepsTheScopesOfAStoredToken(): void
    {
        $server = new FakeOAuthServer();
        $storage = new InMemoryCredentialStorage();
        $storage->saveToken('https://auth.example.com', self::tokenKey(), new AccessToken('stored', 'Bearer', time() + 3600, null, ['mcp:read']));
        $authenticator = $this->authenticator($server, storage: $storage);

        $authenticator->handleChallenge($this->request(), $server->challenge(['mcp:read']));
        $rejected = $authenticator->authenticate($this->request());
        $authenticator->handleChallenge($rejected, $server->challenge(['mcp:write'], 403, 'insufficient_scope'));

        $this->assertSame('mcp:read mcp:write', $server->authorization['scope'] ?? null);
    }

    #[TestDox('a stored offline_access does not override turning it off')]
    public function testStoredOfflineAccessIsNotRequestedWhenTurnedOff(): void
    {
        $server = new FakeOAuthServer(serverScopes: ['offline_access']);
        $storage = new InMemoryCredentialStorage();
        $storage->saveToken('https://auth.example.com', self::tokenKey(), new AccessToken('stored', 'Bearer', time() + 3600, null, ['mcp:read', 'offline_access']));
        $authenticator = $this->authenticator($server, storage: $storage, configuration: OAuth::forApplication('test')->setOfflineAccess(false));

        $authenticator->handleChallenge((new Psr17Factory())->createRequest('POST', self::ENDPOINT)->withHeader('Authorization', 'Bearer stored'), $server->challenge(['mcp:write'], 403, 'insufficient_scope'));

        $this->assertSame('mcp:read mcp:write', $server->authorization['scope'] ?? null);
    }

    #[TestDox('the scopes of one resource are not requested for another')]
    public function testDoesNotCarryScopesToAnotherResource(): void
    {
        $server = new FakeOAuthServer();
        $authenticator = $this->authenticator($server);
        $authenticator->handleChallenge($this->request(), $server->challenge(['mcp:read']));

        $server->resource = 'https://mcp.example.com/other';
        $authenticator->handleChallenge((new Psr17Factory())->createRequest('POST', 'https://mcp.example.com/other'), $server->challenge(['other:read']));

        $this->assertSame('other:read', $server->authorization['scope'] ?? null);
    }

    #[TestDox('an error naming another issuer does not count as an answer')]
    public function testRejectsAnErrorFromAnotherIssuer(): void
    {
        $server = new FakeOAuthServer(serverScopes: ['offline_access']);
        $handler = new class implements AuthorizationHandlerInterface {
            public int $calls = 0;

            public function authorize(string $authorizationUrl, string $redirectUri): array
            {
                ++$this->calls;
                parse_str((string) parse_url($authorizationUrl, \PHP_URL_QUERY), $query);

                return ['error' => 'invalid_scope', 'iss' => 'https://other.example.com', 'state' => \is_string($query['state'] ?? null) ? $query['state'] : ''];
            }
        };

        try {
            $this->authenticator($server, $handler)->handleChallenge($this->request(), $server->challenge());
            $this->fail('The authorization should have failed.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('names the issuer', $e->getMessage());
        }

        $this->assertSame(1, $handler->calls);
    }

    #[TestDox('a new authorization without a step-up does not add the scopes of a stored token')]
    public function testOnlyAStepUpKeepsTheScopesOfAStoredToken(): void
    {
        $server = new FakeOAuthServer();
        $storage = new InMemoryCredentialStorage();
        $storage->saveToken('https://auth.example.com', self::tokenKey(), new AccessToken('expired', 'Bearer', time() - 60, null, ['openid', 'mcp:read']));

        $this->authenticator($server, storage: $storage, configuration: OAuth::forApplication('test')->setScopes('openid'))->handleChallenge($this->request(), $server->challenge());

        $this->assertSame('openid', $server->authorization['scope'] ?? null);
    }

    #[TestDox('a token another process refreshed in the meantime is used, without spending its refresh token')]
    public function testUsesATokenRefreshedByAnotherProcess(): void
    {
        $server = new FakeOAuthServer(refreshTokens: true);
        $storage = $this->storageWithAnotherProcess(new AccessToken('from-other-process', 'Bearer', time() + 3600, 'rotated'));
        $authenticator = $this->authenticator($server, storage: $storage);

        $authenticator->handleChallenge($this->request(), $server->challenge());

        $this->assertSame('Bearer from-other-process', $authenticator->authenticate($this->request())->getHeaderLine('Authorization'));
        $this->assertSame([], $server->token);
    }

    #[TestDox('a refresh spends the refresh token another process stored in the meantime')]
    public function testSpendsTheRefreshTokenOfAnotherProcess(): void
    {
        $server = new FakeOAuthServer(refreshTokens: true);
        $storage = $this->storageWithAnotherProcess(new AccessToken('also-expired', 'Bearer', time() - 60, 'rotated'));

        $this->authenticator($server, storage: $storage)->handleChallenge($this->request(), $server->challenge());

        $this->assertSame('rotated', $server->token['refresh_token'] ?? null);
    }

    #[TestDox('a refreshed token is stored before another process can start its refresh')]
    public function testStoresARefreshedTokenWhileSynchronized(): void
    {
        $server = new FakeOAuthServer(refreshTokens: true);
        $storage = $this->storageWithAnotherProcess(new AccessToken('also-expired', 'Bearer', time() - 60, 'rotated'));

        $this->authenticator($server, storage: $storage)->handleChallenge($this->request(), $server->challenge());

        $this->assertSame([true], $storage->savedWhileSynchronized);
    }

    #[TestDox('offline_access named by the resource is not requested when turned off')]
    public function testTurningOffOfflineAccessBeatsTheResource(): void
    {
        $server = new FakeOAuthServer(resourceScopes: ['mcp:read', 'offline_access'], serverScopes: ['mcp:read', 'offline_access']);

        $this->authenticator($server, configuration: OAuth::forApplication('test')->setOfflineAccess(false))->handleChallenge($this->request(), $server->challenge());

        $this->assertSame('mcp:read', $server->authorization['scope'] ?? null);
    }

    #[TestDox('offline_access named by a challenge is not requested when turned off')]
    public function testTurningOffOfflineAccessBeatsTheChallenge(): void
    {
        $server = new FakeOAuthServer(serverScopes: ['mcp:read', 'offline_access']);

        $this->authenticator($server, configuration: OAuth::forApplication('test')->setOfflineAccess(false))->handleChallenge($this->request(), $server->challenge(['mcp:read', 'offline_access']));

        $this->assertSame('mcp:read', $server->authorization['scope'] ?? null);
    }

    #[TestDox('offline_access named by the resource is not requested if the authorization server does not list it')]
    public function testOfflineAccessNeedsTheAuthorizationServerToListIt(): void
    {
        $server = new FakeOAuthServer(resourceScopes: ['mcp:read', 'offline_access'], serverScopes: ['mcp:read']);

        $this->authenticator($server)->handleChallenge($this->request(), $server->challenge());

        $this->assertSame('mcp:read', $server->authorization['scope'] ?? null);
    }

    #[TestDox('offline_access asked for explicitly is requested, unless it is turned off')]
    public function testExplicitOfflineAccess(): void
    {
        $server = new FakeOAuthServer(serverScopes: ['mcp:read']);
        $this->authenticator($server, configuration: OAuth::forApplication('test')->setScopes('offline_access'))->handleChallenge($this->request(), $server->challenge());
        $this->assertSame('offline_access', $server->authorization['scope'] ?? null);

        $server = new FakeOAuthServer(serverScopes: ['mcp:read']);
        $this->authenticator($server, configuration: OAuth::forApplication('test')->setScopes('offline_access', 'mcp:read')->setOfflineAccess(false))->handleChallenge($this->request(), $server->challenge());
        $this->assertSame('mcp:read', $server->authorization['scope'] ?? null);
    }

    #[TestDox('an insufficient_scope for scopes the token already holds does not send the user back')]
    public function testDoesNotAuthorizeAgainForScopesItAlreadyAskedFor(): void
    {
        $server = new FakeOAuthServer();
        $authenticator = $this->authenticator($server);
        $authenticator->handleChallenge($this->request(), $server->challenge(['mcp:read']));
        $server->authorization = [];

        $retry = $authenticator->handleChallenge($authenticator->authenticate($this->request()), $server->challenge(['mcp:read'], 403, 'insufficient_scope'));

        $this->assertFalse($retry);
        $this->assertSame([], $server->authorization);
    }

    #[TestDox('an insufficient_scope for a new scope still sends the user back')]
    public function testAuthorizesAgainForANewScope(): void
    {
        $server = new FakeOAuthServer();
        $authenticator = $this->authenticator($server);
        $authenticator->handleChallenge($this->request(), $server->challenge(['mcp:read']));

        $retry = $authenticator->handleChallenge($authenticator->authenticate($this->request()), $server->challenge(['mcp:write'], 403, 'insufficient_scope'));

        $this->assertTrue($retry);
        $this->assertSame('mcp:read mcp:write', $server->authorization['scope'] ?? null);
    }

    #[TestWith([503, ''])]
    #[TestWith([500, '{"error":"server_error"}'])]
    #[TestWith([429, ''])]
    #[TestWith([400, '{"error":"temporarily_unavailable"}'])]
    #[TestDox('an outage of the token endpoint keeps the refresh token and does not send the user to the browser')]
    public function testAnOutageDoesNotStartANewAuthorization(int $status, string $body): void
    {
        $server = new FakeOAuthServer(refreshTokens: true);
        $server->refreshAnswer = new Response($status, [], $body);
        $storage = new InMemoryCredentialStorage();
        $storage->saveToken('https://auth.example.com', self::tokenKey(), new AccessToken('expired', 'Bearer', time() - 60, 'still-good'));

        try {
            $this->authenticator($server, storage: $storage)->handleChallenge($this->request(), $server->challenge());
            $this->fail('The outage should have been reported.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString((string) $status, $e->getMessage());
        }

        $this->assertSame([], $server->authorization);
        $this->assertSame('still-good', $storage->getToken('https://auth.example.com', self::tokenKey())?->refreshToken);
    }

    #[TestWith(['invalid_grant'])]
    #[TestWith(['unsupported_grant_type'])]
    #[TestDox('a refused refresh token starts a new authorization')]
    public function testARefusedRefreshTokenStartsANewAuthorization(string $error): void
    {
        $server = new FakeOAuthServer(refreshTokens: true);
        $server->refreshAnswer = new Response(400, [], (string) json_encode(['error' => $error]));
        $storage = new InMemoryCredentialStorage();
        $storage->saveToken('https://auth.example.com', self::tokenKey(), new AccessToken('expired', 'Bearer', time() - 60, 'revoked'));

        $this->authenticator($server, storage: $storage)->handleChallenge($this->request(), $server->challenge());

        $this->assertNotSame([], $server->authorization);
    }

    #[TestDox('an insufficient_scope without scopes asks for the scopes of the resource')]
    public function testHintlessStepUpUsesTheResourceScopes(): void
    {
        $server = new FakeOAuthServer(resourceScopes: ['mcp:read', 'mcp:write']);
        $authenticator = $this->authenticator($server);
        $authenticator->handleChallenge($this->request(), $server->challenge(['mcp:read']));

        $retry = $authenticator->handleChallenge($authenticator->authenticate($this->request()), $server->challenge([], 403, 'insufficient_scope'));

        $this->assertTrue($retry);
        $this->assertSame('mcp:read mcp:write', $server->authorization['scope'] ?? null);
    }

    #[TestDox('an insufficient_scope without scopes does not send the user back for scopes the token holds')]
    public function testHintlessStepUpStopsWhenNothingIsMissing(): void
    {
        $server = new FakeOAuthServer(resourceScopes: ['mcp:read']);
        $authenticator = $this->authenticator($server);
        $authenticator->handleChallenge($this->request(), $server->challenge());
        $server->authorization = [];

        $retry = $authenticator->handleChallenge($authenticator->authenticate($this->request()), $server->challenge([], 403, 'insufficient_scope'));

        $this->assertFalse($retry);
        $this->assertSame([], $server->authorization);
    }

    #[TestDox('an authorization endpoint with an explicit default port is on the same origin')]
    public function testExplicitDefaultPortOfTheAuthorizationEndpoint(): void
    {
        $server = new FakeOAuthServer(authorizationEndpoint: 'https://auth.example.com:443/authorize', announcesIssuer: false);

        $this->assertTrue($this->authenticator($server)->handleChallenge($this->request(), $server->challenge()));
    }

    #[TestDox('a metadata URL with an explicit default port is on the same origin')]
    public function testExplicitDefaultPortOfTheMetadataUrl(): void
    {
        $server = new FakeOAuthServer();
        $challenge = new Response(401, ['WWW-Authenticate' => 'Bearer resource_metadata="https://mcp.example.com:443/custom/location.json"']);

        $this->authenticator($server)->handleChallenge($this->request(), $challenge);

        $this->assertSame('https://mcp.example.com/custom/location.json', $server->requested[0] ?? null);
    }

    #[TestDox('a registration covers the scopes the resource may ask for later')]
    public function testRegistersTheScopesOfTheResource(): void
    {
        $server = new FakeOAuthServer(resourceScopes: ['mcp:read', 'mcp:write', 'offline_access']);

        $this->authenticator($server)->handleChallenge($this->request(), $server->challenge(['mcp:read']));

        $this->assertSame('mcp:read', $server->authorization['scope'] ?? null);
        $this->assertSame('mcp:read mcp:write', $server->registration['scope'] ?? null);
    }

    #[TestDox('a client registered by another process in the meantime is used instead of registering again')]
    public function testUsesAClientRegisteredByAnotherProcess(): void
    {
        $server = new FakeOAuthServer();
        $storage = new class implements CredentialStorageInterface {
            private readonly InMemoryCredentialStorage $storage;

            public function __construct()
            {
                $this->storage = new InMemoryCredentialStorage();
            }

            public function getClientRegistration(string $issuer): ?ClientRegistration
            {
                return $this->storage->getClientRegistration($issuer);
            }

            public function saveClientRegistration(string $issuer, ClientRegistration $registration): void
            {
                $this->storage->saveClientRegistration($issuer, $registration);
            }

            public function getToken(string $issuer, string $resource): ?AccessToken
            {
                return $this->storage->getToken($issuer, $resource);
            }

            public function saveToken(string $issuer, string $resource, AccessToken $token): void
            {
                $this->storage->saveToken($issuer, $resource, $token);
            }

            public function forget(?string $issuer = null): void
            {
                $this->storage->forget($issuer);
            }

            public function synchronize(callable $operation): mixed
            {
                if (null === $this->storage->getClientRegistration('https://auth.example.com')) {
                    $this->storage->saveClientRegistration('https://auth.example.com', new ClientRegistration('other-process-client', null, TokenEndpointAuthMethod::None, true, null, ['http://127.0.0.1:8765/callback']));
                }

                return $operation();
            }
        };

        $this->authenticator($server, storage: $storage)->handleChallenge($this->request(), $server->challenge());

        $this->assertSame([], $server->registration);
        $this->assertSame('other-process-client', $server->authorization['client_id'] ?? null);
    }

    #[TestDox('a step-up beyond the registered scopes registers the client again')]
    public function testRegistersAgainForScopesBeyondTheRegistration(): void
    {
        $server = new FakeOAuthServer();
        $authenticator = $this->authenticator($server);
        $authenticator->handleChallenge($this->request(), $server->challenge(['mcp:read']));
        $this->assertSame('mcp:read', $server->registration['scope'] ?? null);

        $authenticator->handleChallenge($authenticator->authenticate($this->request()), $server->challenge(['mcp:write'], 403, 'insufficient_scope'));

        $this->assertSame('mcp:read mcp:write', $server->registration['scope'] ?? null);
        $this->assertSame('mcp:read mcp:write', $server->authorization['scope'] ?? null);
    }

    #[TestDox('a registration that covers the scopes of a step-up is kept')]
    public function testKeepsARegistrationThatCoversTheStepUp(): void
    {
        $server = new FakeOAuthServer(resourceScopes: ['mcp:read', 'mcp:write']);
        $authenticator = $this->authenticator($server);
        $authenticator->handleChallenge($this->request(), $server->challenge(['mcp:read']));
        $server->registration = [];

        $authenticator->handleChallenge($authenticator->authenticate($this->request()), $server->challenge(['mcp:write'], 403, 'insufficient_scope'));

        $this->assertSame([], $server->registration);
        $this->assertSame('mcp:read mcp:write', $server->authorization['scope'] ?? null);
    }

    #[TestDox('the expected issuer is chosen wherever the resource lists it')]
    public function testChoosesTheExpectedIssuerFromTheList(): void
    {
        $server = new FakeOAuthServer();
        $server->otherAuthorizationServers = ['https://other.example.com'];
        $authenticator = $this->authenticator($server, configuration: OAuth::forApplication('test')
            ->setClientCredentials('known-client')
            ->setExpectedIssuer('https://auth.example.com'));

        $this->assertTrue($authenticator->handleChallenge($this->request(), $server->challenge()));

        $this->assertSame('Bearer access-token-1', $authenticator->authenticate($this->request())->getHeaderLine('Authorization'));
        $this->assertSame([], array_filter($server->requested, static fn (string $url): bool => str_contains($url, 'other.example.com')));
    }

    #[TestDox('an authorization server that is not expected is not even contacted')]
    public function testDoesNotContactAnUnexpectedIssuer(): void
    {
        $server = new FakeOAuthServer();
        $authenticator = $this->authenticator($server, configuration: OAuth::forApplication('test')
            ->setClientCredentials('known-client')
            ->setExpectedIssuer('https://trusted.example.com'));

        try {
            $authenticator->handleChallenge($this->request(), $server->challenge());
            $this->fail('The unexpected issuer was not refused.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('https://trusted.example.com', $e->getMessage());
        }

        $this->assertSame(['https://mcp.example.com/.well-known/oauth-protected-resource/mcp'], $server->requested);
    }

    #[TestDox('an expected issuer also binds a client without a secret')]
    public function testExpectedIssuerBindsAPublicClient(): void
    {
        $server = new FakeOAuthServer();
        $authenticator = $this->authenticator($server, configuration: OAuth::forApplication('test')
            ->setClientCredentials('known-client')
            ->setExpectedIssuer('https://trusted.example.com'));

        $this->expectException(AuthorizationException::class);

        $authenticator->handleChallenge($this->request(), $server->challenge());
    }

    #[TestDox('a client metadata URL is the client id where the server supports it')]
    public function testUsesTheClientMetadataUrlAsClientId(): void
    {
        $server = new FakeOAuthServer(clientMetadataDocuments: true);
        $authenticator = $this->authenticator($server, configuration: OAuth::forApplication('test')
            ->setClientMetadataUrl('https://app.example.com/client.json'));

        $authenticator->handleChallenge($this->request(), $server->challenge());

        $this->assertNotContains('https://auth.example.com/register', $server->requested);
        $this->assertSame('https://app.example.com/client.json', $server->authorization['client_id'] ?? null);
        $this->assertSame('https://app.example.com/client.json', $server->token['client_id'] ?? null);
    }

    #[TestDox('a client metadata URL is ignored where the server does not support it')]
    public function testRegistersWithoutClientMetadataSupport(): void
    {
        $server = new FakeOAuthServer();
        $authenticator = $this->authenticator($server, configuration: OAuth::forApplication('test')
            ->setClientMetadataUrl('https://app.example.com/client.json'));

        $authenticator->handleChallenge($this->request(), $server->challenge());

        $this->assertContains('https://auth.example.com/register', $server->requested);
        $this->assertNotSame('https://app.example.com/client.json', $server->authorization['client_id'] ?? null);
    }

    #[TestDox('a client metadata URL the token endpoint refuses on a refresh names the document')]
    public function testClientMetadataUrlRefusedOnRefreshNamesTheDocument(): void
    {
        $server = new FakeOAuthServer(refreshTokens: true, clientMetadataDocuments: true);
        $server->unknownClient = 'https://app.example.com/client.json';
        $storage = new InMemoryCredentialStorage();
        $storage->saveToken('https://auth.example.com', self::tokenKey(clientId: 'https://app.example.com/client.json'), new AccessToken('expired', 'Bearer', time() - 60, 'refresh'));
        $configuration = OAuth::forApplication('test')->setClientMetadataUrl('https://app.example.com/client.json');

        try {
            $this->authenticator($server, storage: $storage, configuration: $configuration)->handleChallenge($this->request(), $server->challenge());
            $this->fail('The refused client should have failed.');
        } catch (OAuthErrorException $e) {
            $this->assertSame('invalid_client', $e->error);
            $this->assertStringContainsString('client metadata document', $e->getMessage());
            $this->assertStringNotContainsString('setClientCredentials()', $e->getMessage());
        }
    }

    #[TestDox('a configured client id wins over a client metadata URL')]
    public function testConfiguredClientIdWinsOverTheClientMetadataUrl(): void
    {
        $server = new FakeOAuthServer(clientMetadataDocuments: true);
        $authenticator = $this->authenticator($server, configuration: OAuth::forApplication('test')
            ->setClientCredentials('known-client')
            ->setExpectedIssuer('https://auth.example.com')
            ->setClientMetadataUrl('https://app.example.com/client.json'));

        $authenticator->handleChallenge($this->request(), $server->challenge());

        $this->assertSame('known-client', $server->authorization['client_id'] ?? null);
    }

    #[TestDox('a service account gets a token without registering or a browser')]
    public function testClientCredentialsGrant(): void
    {
        $server = new FakeOAuthServer();
        $authenticator = $this->authenticator($server, configuration: OAuth::forServiceAccount('job', 'job-client', 'job-secret')->setExpectedIssuer('https://auth.example.com'));

        $this->assertTrue($authenticator->handleChallenge($this->request(), $server->challenge(['mcp:read'])));

        $this->assertSame('client_credentials', $server->token['grant_type'] ?? null);
        $this->assertSame('mcp:read', $server->token['scope'] ?? null);
        $this->assertSame(self::ENDPOINT, $server->token['resource'] ?? null);
        $this->assertSame([], $server->authorization);
        $this->assertNotContains('https://auth.example.com/register', $server->requested);
    }

    #[TestDox('a service account never asks for scopes beyond the configured ones, whatever the server demands')]
    public function testServiceAccountKeepsToTheConfiguredScopes(): void
    {
        $server = new FakeOAuthServer();
        $authenticator = $this->authenticator($server, configuration: OAuth::forServiceAccount('job', 'job-client', 'job-secret')
            ->setExpectedIssuer('https://auth.example.com')
            ->setScopes('mcp:read'));
        $authenticator->handleChallenge($this->request(), $server->challenge(['mcp:read']));
        $server->token = [];

        $retry = $authenticator->handleChallenge($authenticator->authenticate($this->request()), $server->challenge(['admin'], 403, 'insufficient_scope'));

        $this->assertFalse($retry);
        $this->assertSame([], $server->token);
    }

    /**
     * @return iterable<string, array{string[]}>
     */
    public static function broaderStoredScopesProvider(): iterable
    {
        yield 'a scope beyond the configured ones' => [['mcp:read', 'admin']];
        yield 'no reported scopes, which cover anything' => [[]];
    }

    /**
     * @param string[] $storedScopes
     */
    #[DataProvider('broaderStoredScopesProvider')]
    #[TestDox('a service account does not take over a stored token that may exceed its configured scopes: $_dataName')]
    public function testServiceAccountIgnoresABroaderStoredToken(array $storedScopes): void
    {
        $server = new FakeOAuthServer();
        $storage = new InMemoryCredentialStorage();
        $storage->saveToken('https://auth.example.com', self::tokenKey('client_credentials', 'job-client'), new AccessToken('broader', 'Bearer', time() + 3600, null, $storedScopes));
        $authenticator = $this->authenticator($server, storage: $storage, configuration: OAuth::forServiceAccount('job', 'job-client', 'job-secret')
            ->setExpectedIssuer('https://auth.example.com')
            ->setScopes('mcp:read'));

        $this->assertTrue($authenticator->handleChallenge($this->request(), $server->challenge(['mcp:read'])));

        $this->assertNotSame('Bearer broader', $authenticator->authenticate($this->request())->getHeaderLine('Authorization'));
        $this->assertSame('mcp:read', $server->token['scope'] ?? null);
    }

    #[TestDox('a service account does not refresh a stored token that exceeds its configured scopes')]
    public function testServiceAccountDoesNotRefreshABroaderStoredToken(): void
    {
        $server = new FakeOAuthServer(refreshTokens: true);
        $storage = new InMemoryCredentialStorage();
        $storage->saveToken('https://auth.example.com', self::tokenKey('client_credentials', 'job-client'), new AccessToken('broader', 'Bearer', time() - 60, 'broader-refresh', ['mcp:read', 'admin']));
        $authenticator = $this->authenticator($server, storage: $storage, configuration: OAuth::forServiceAccount('job', 'job-client', 'job-secret')
            ->setExpectedIssuer('https://auth.example.com')
            ->setScopes('mcp:read'));

        $this->assertTrue($authenticator->handleChallenge($this->request(), $server->challenge(['mcp:read'])));

        $this->assertSame('client_credentials', $server->token['grant_type'] ?? null);
        $this->assertSame('mcp:read', $server->token['scope'] ?? null);
    }

    #[TestDox('a service account still reuses the token it stored itself')]
    public function testServiceAccountReusesItsOwnStoredToken(): void
    {
        $server = new FakeOAuthServer();
        $storage = new InMemoryCredentialStorage();
        $configuration = OAuth::forServiceAccount('job', 'job-client', 'job-secret')
            ->setExpectedIssuer('https://auth.example.com')
            ->setScopes('mcp:read');
        $this->authenticator($server, storage: $storage, configuration: $configuration)->handleChallenge($this->request(), $server->challenge(['mcp:read']));
        $server->token = [];

        $this->assertTrue($this->authenticator($server, storage: $storage, configuration: $configuration)->handleChallenge($this->request(), $server->challenge(['mcp:read'])));
        $this->assertSame([], $server->token);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function broaderStoredTokenLifetimeProvider(): iterable
    {
        yield 'still valid, so it would be taken over' => [3600];
        yield 'expired, so its scopes would be requested' => [-60];
    }

    #[DataProvider('broaderStoredTokenLifetimeProvider')]
    #[TestDox('a step-up does not use the scopes of a broader token another process stored: $_dataName')]
    public function testServiceAccountStepUpIgnoresStoredScopes(int $expiresIn): void
    {
        $server = new FakeOAuthServer();
        $storage = new InMemoryCredentialStorage();
        $authenticator = $this->authenticator($server, storage: $storage, configuration: OAuth::forServiceAccount('job', 'job-client', 'job-secret')
            ->setExpectedIssuer('https://auth.example.com')
            ->setScopes('mcp:read'));
        $authenticator->handleChallenge($this->request(), $server->challenge(['mcp:read']));
        $current = $authenticator->authenticate($this->request());
        $storage->saveToken('https://auth.example.com', self::tokenKey('client_credentials', 'job-client'), new AccessToken('broader', 'Bearer', time() + $expiresIn, null, ['mcp:read', 'admin']));
        $server->token = [];

        $retry = $authenticator->handleChallenge($current, $server->challenge(['admin'], 403, 'insufficient_scope'));

        $this->assertFalse($retry);
        $this->assertSame([], $server->token);
        $this->assertSame($current->getHeaderLine('Authorization'), $authenticator->authenticate($this->request())->getHeaderLine('Authorization'));
    }

    #[TestDox('cross-app access never asks the identity provider for scopes beyond the configured ones')]
    public function testCrossAppAccessKeepsToTheConfiguredScopes(): void
    {
        $server = new FakeOAuthServer();
        $authenticator = $this->authenticator($server, configuration: $this->crossAppAccess()->setScopes('mcp:read'));
        $authenticator->handleChallenge($this->request(), $server->challenge(['mcp:read']));
        $server->exchange = [];
        $server->token = [];

        $retry = $authenticator->handleChallenge($authenticator->authenticate($this->request()), $server->challenge(['admin'], 403, 'insufficient_scope'));

        $this->assertFalse($retry);
        $this->assertSame([], $server->exchange);
        $this->assertSame([], $server->token);
    }

    #[TestDox('a service account secret never reaches an authorization server other than the expected one')]
    public function testServiceAccountRefusesAnUnexpectedIssuer(): void
    {
        $server = new FakeOAuthServer();
        $authenticator = $this->authenticator($server, configuration: OAuth::forServiceAccount('job', 'job-client', 'job-secret')->setExpectedIssuer('https://trusted.example.com'));

        try {
            $authenticator->handleChallenge($this->request(), $server->challenge());
            $this->fail('The unexpected issuer was not refused.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('https://trusted.example.com', $e->getMessage());
        }

        $this->assertSame([], $server->token);
    }

    #[TestDox('cross-app access exchanges the identity token and presents the grant as an assertion')]
    public function testCrossAppAccessGrant(): void
    {
        $server = new FakeOAuthServer();
        $authenticator = $this->authenticator($server, configuration: $this->crossAppAccess());

        $this->assertTrue($authenticator->handleChallenge($this->request(), $server->challenge()));

        $this->assertSame('urn:ietf:params:oauth:grant-type:token-exchange', $server->exchange['grant_type'] ?? null);
        $this->assertSame('an-id-token', $server->exchange['subject_token'] ?? null);
        $this->assertSame(CrossAppAccess::AUTHORIZATION_GRANT_TOKEN_TYPE, $server->exchange['requested_token_type'] ?? null);
        $this->assertSame('https://auth.example.com', $server->exchange['audience'] ?? null);
        $this->assertSame(self::ENDPOINT, $server->exchange['resource'] ?? null);
        $this->assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $server->token['grant_type'] ?? null);
        $this->assertSame('an-authorization-grant', $server->token['assertion'] ?? null);
        $this->assertSame([], $server->authorization);
    }

    #[TestDox('the identity provider is asked for a grant covering the requested scopes')]
    public function testCrossAppAccessRequestsTheScopes(): void
    {
        $server = new FakeOAuthServer();
        $configuration = $this->crossAppAccess()->setScopes('mcp:read', 'mcp:write');

        $this->authenticator($server, configuration: $configuration)->handleChallenge($this->request(), $server->challenge());

        $this->assertSame($server->token['scope'] ?? null, $server->exchange['scope'] ?? null);
        $this->assertContains('mcp:write', explode(' ', $server->exchange['scope'] ?? ''));
    }

    #[TestDox('a closure hands over a fresh identity token for each grant')]
    public function testCrossAppAccessWithAnIdentityTokenClosure(): void
    {
        $server = new FakeOAuthServer();
        $configuration = OAuth::forApplication('test')
            ->setClientCredentials('known-client', 'known-secret')
            ->setExpectedIssuer('https://auth.example.com')
            ->setCrossAppAccess(new CrossAppAccess('https://idp.example.com/token', static fn (): string => 'a-fresh-id-token'));

        $this->authenticator($server, configuration: $configuration)->handleChallenge($this->request(), $server->challenge());

        $this->assertSame('a-fresh-id-token', $server->exchange['subject_token'] ?? null);
    }

    #[TestDox('the identity provider gets the client id of the authorization server by default')]
    public function testCrossAppAccessFallsBackToTheClientId(): void
    {
        $server = new FakeOAuthServer();

        $this->authenticator($server, configuration: $this->crossAppAccess())->handleChallenge($this->request(), $server->challenge());

        $this->assertSame('known-client', $server->exchange['client_id'] ?? null);
        $this->assertArrayNotHasKey('client_secret', $server->exchange);
    }

    #[TestDox('the identity provider gets its own client id and secret, when configured')]
    public function testCrossAppAccessWithIdentityProviderCredentials(): void
    {
        $server = new FakeOAuthServer();
        $configuration = OAuth::forApplication('test')
            ->setClientCredentials('known-client', 'known-secret')
            ->setExpectedIssuer('https://auth.example.com')
            ->setCrossAppAccess(new CrossAppAccess('https://idp.example.com/token', 'an-id-token', clientId: 'idp-client', clientSecret: 'idp-secret'));

        $this->authenticator($server, configuration: $configuration)->handleChallenge($this->request(), $server->challenge());

        $this->assertSame('idp-client', $server->exchange['client_id'] ?? null);
        $this->assertSame('idp-secret', $server->exchange['client_secret'] ?? null);
    }

    #[TestDox('an identity provider that returns no grant ends the flow')]
    public function testCrossAppAccessWithoutAGrant(): void
    {
        $server = new FakeOAuthServer(identityProviderGrants: false);

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('returned no authorization grant');

        $this->authenticator($server, configuration: $this->crossAppAccess())->handleChallenge($this->request(), $server->challenge());
    }

    #[TestDox('a configured private key signs the code exchange')]
    #[RequiresPhpExtension('openssl')]
    public function testPrivateKeySignsTheCodeExchange(): void
    {
        $key = openssl_pkey_new(['private_key_type' => \OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->assertNotFalse($key);
        openssl_pkey_export($key, $pem);

        $server = new FakeOAuthServer();
        $authenticator = $this->authenticator($server, configuration: OAuth::forApplication('test')
            ->setClientCredentials('known-client')
            ->setPrivateKeyJwt($pem, 'ES256')
            ->setExpectedIssuer('https://auth.example.com'));

        $authenticator->handleChallenge($this->request(), $server->challenge());

        $this->assertSame('urn:ietf:params:oauth:client-assertion-type:jwt-bearer', $server->token['client_assertion_type'] ?? null);
        $this->assertNotEmpty($server->token['client_assertion'] ?? null);
    }

    #[TestDox('a service account with only a key signs an assertion even where the server also takes public clients')]
    public function testServiceAccountNeverAuthenticatesAsAPublicClient(): void
    {
        $key = openssl_pkey_new(['private_key_type' => \OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->assertNotFalse($key);
        openssl_pkey_export($key, $pem);

        $server = new FakeOAuthServer(tokenEndpointAuthMethods: ['client_secret_basic', 'none']);
        $authenticator = $this->authenticator($server, configuration: OAuth::forServiceAccount('job', 'job-client')
            ->setPrivateKeyJwt($pem, 'ES256')
            ->setExpectedIssuer('https://auth.example.com'));

        $authenticator->handleChallenge($this->request(), $server->challenge());

        $this->assertSame('client_credentials', $server->token['grant_type'] ?? null);
        $this->assertNotEmpty($server->token['client_assertion'] ?? null);
    }

    private function crossAppAccess(): OAuth
    {
        return OAuth::forApplication('test')
            ->setClientCredentials('known-client', 'known-secret')
            ->setExpectedIssuer('https://auth.example.com')
            ->setCrossAppAccess(new CrossAppAccess('https://idp.example.com/token', 'an-id-token'));
    }

    /**
     * @return iterable<string, array{?string[]}>
     */
    public static function serverWithoutPkceProvider(): iterable
    {
        yield 'no list' => [null];
        yield 'an empty list' => [[]];
        yield 'only plain' => [['plain']];
    }

    /**
     * @param ?string[] $methods
     */
    #[DataProvider('serverWithoutPkceProvider')]
    #[TestDox('a server without S256 PKCE is refused before the browser opens: $_dataName')]
    public function testRefusesAServerWithoutPkce(?array $methods): void
    {
        $server = new FakeOAuthServer(codeChallengeMethods: $methods);

        try {
            $this->authenticator($server)->handleChallenge($this->request(), $server->challenge());
            $this->fail('The server without PKCE was not refused.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('code_challenge_methods_supported', $e->getMessage());
        }

        $this->assertSame([], $server->authorization);
        $this->assertNotContains('https://auth.example.com/register', $server->requested);
    }

    /**
     * Holds a registration that another worker replaces once the authenticator has picked it up.
     */
    private function storageWithAnotherWorkerRegistering(): CredentialStorageInterface
    {
        return new class implements CredentialStorageInterface {
            private readonly InMemoryCredentialStorage $storage;

            private bool $replaced = false;

            public function __construct()
            {
                $this->storage = new InMemoryCredentialStorage();
                $this->storage->saveClientRegistration('https://auth.example.com', new ClientRegistration('forgotten-client', dynamic: true));
            }

            public function getClientRegistration(string $issuer): ?ClientRegistration
            {
                return $this->storage->getClientRegistration($issuer);
            }

            public function saveClientRegistration(string $issuer, ClientRegistration $registration): void
            {
                $this->storage->saveClientRegistration($issuer, $registration);
            }

            public function getToken(string $issuer, string $resource): ?AccessToken
            {
                return $this->storage->getToken($issuer, $resource);
            }

            public function saveToken(string $issuer, string $resource, AccessToken $token): void
            {
                $this->storage->saveToken($issuer, $resource, $token);
            }

            public function forget(?string $issuer = null): void
            {
                $this->storage->forget($issuer);
            }

            public function synchronize(callable $operation): mixed
            {
                $result = $operation();

                if (!$this->replaced) {
                    $this->replaced = true;
                    $this->storage->saveClientRegistration('https://auth.example.com', new ClientRegistration('other-worker-client', null, TokenEndpointAuthMethod::None, true, null, ['http://127.0.0.1:8765/callback']));
                }

                return $result;
            }
        };
    }

    /**
     * The key the authenticator stores a token for ENDPOINT under.
     */
    public static function tokenKey(string $grant = 'authorization_code', ?string $clientId = null): string
    {
        return self::ENDPOINT.'#'.$grant.(null === $clientId ? '' : ' '.$clientId);
    }

    /**
     * Brings the current token close to its expiry, in the authenticator and in the storage.
     */
    private static function ageToken(OAuthAuthenticator $authenticator, CredentialStorageInterface $storage): void
    {
        $property = new \ReflectionProperty($authenticator, 'token');
        $token = $property->getValue($authenticator);
        \assert($token instanceof AccessToken);
        $aged = new AccessToken($token->accessToken, $token->tokenType, time() + 10, $token->refreshToken, $token->scopes, $token->clientId);
        $property->setValue($authenticator, $aged);
        $storage->saveToken('https://auth.example.com', self::tokenKey(), $aged);
    }

    private function request(): RequestInterface
    {
        return (new Psr17Factory())->createRequest('POST', self::ENDPOINT);
    }

    /**
     * @return CredentialStorageInterface&object{savedWhileSynchronized: bool[]}
     */
    private function storageWithAnotherProcess(AccessToken $tokenOfOtherProcess): CredentialStorageInterface
    {
        return new class($tokenOfOtherProcess) implements CredentialStorageInterface {
            /** @var bool[] */
            public array $savedWhileSynchronized = [];

            private readonly InMemoryCredentialStorage $storage;

            private bool $synchronized = false;

            public function __construct(private readonly AccessToken $tokenOfOtherProcess)
            {
                $this->storage = new InMemoryCredentialStorage();
                $this->storage->saveToken('https://auth.example.com', OAuthAuthenticatorTest::tokenKey(), new AccessToken('expired', 'Bearer', time() - 60, 'original'));
            }

            public function getClientRegistration(string $issuer): ?ClientRegistration
            {
                return $this->storage->getClientRegistration($issuer);
            }

            public function saveClientRegistration(string $issuer, ClientRegistration $registration): void
            {
                $this->storage->saveClientRegistration($issuer, $registration);
            }

            public function getToken(string $issuer, string $resource): ?AccessToken
            {
                return $this->storage->getToken($issuer, $resource);
            }

            public function saveToken(string $issuer, string $resource, AccessToken $token): void
            {
                $this->savedWhileSynchronized[] = $this->synchronized;
                $this->storage->saveToken($issuer, $resource, $token);
            }

            public function forget(?string $issuer = null): void
            {
                $this->storage->forget($issuer);
            }

            public function synchronize(callable $operation): mixed
            {
                $this->storage->saveToken('https://auth.example.com', OAuthAuthenticatorTest::tokenKey(), $this->tokenOfOtherProcess);
                $this->synchronized = true;

                try {
                    return $operation();
                } finally {
                    $this->synchronized = false;
                }
            }
        };
    }

    private function authenticator(
        FakeOAuthServer $server,
        ?AuthorizationHandlerInterface $handler = null,
        ?CredentialStorageInterface $storage = null,
        ?OAuth $configuration = null,
        LoggerInterface $logger = new NullLogger(),
    ): OAuthAuthenticator {
        $factory = new Psr17Factory();

        return new OAuthAuthenticator(
            $this->configuration($configuration),
            $storage ?? new InMemoryCredentialStorage(),
            $handler ?? new StubAuthorizationHandler($server),
            new MetadataDiscovery($server, $factory),
            new ClientRegistrar($server, $factory, $factory),
            new TokenEndpoint($server, $factory, $factory),
            $logger,
        );
    }

    /**
     * Reach into the builder for the configuration it would hand the authenticator,
     * so the test and the public API cannot drift apart.
     */
    private function configuration(?OAuth $oauth): OAuthConfiguration
    {
        $oauth ??= OAuth::forApplication('test-client');
        $property = new \ReflectionProperty(OAuthAuthenticator::class, 'configuration');

        return $property->getValue($oauth->setAuthorizationHandler(new StubAuthorizationHandler())->build());
    }
}

/**
 * The authorization endpoint's answer, as a well-behaved user agent would report it.
 */
final class StubAuthorizationHandler implements AuthorizationHandlerInterface
{
    public function __construct(
        private readonly ?FakeOAuthServer $server = null,
        private readonly ?string $issuer = 'https://auth.example.com',
        private readonly ?string $state = null,
    ) {
    }

    public function authorize(string $authorizationUrl, string $redirectUri): array
    {
        $this->server?->recordAuthorization($authorizationUrl);
        parse_str((string) parse_url($authorizationUrl, \PHP_URL_QUERY), $query);

        $echoed = \is_string($query['state'] ?? null) ? $query['state'] : null;

        return array_filter([
            'code' => 'test-authorization-code',
            // An empty configured state stands for a response that carries none at all.
            'state' => '' === $this->state ? null : ($this->state ?? $echoed),
            'iss' => $this->issuer,
        ], static fn (?string $value): bool => null !== $value);
    }
}

/**
 * A protected resource and its authorization server, answering over PSR-18.
 */
final class FakeOAuthServer implements ClientInterface
{
    /** @var string[] */
    public array $requested = [];

    /** @var array<string, mixed> */
    public array $registration = [];

    /** @var array<string, string> */
    public array $authorization = [];

    /** @var array<string, string> */
    public array $token = [];

    /** @var string[] */
    public array $otherAuthorizationServers = [];

    public ?string $unknownClient = null;

    public int $expiresIn = 3600;

    public ?ResponseInterface $refreshAnswer = null;

    /** @var ?string[] */
    public ?array $grantTypes = ['authorization_code', 'refresh_token'];
    /** @var array<string, string> */
    public array $exchange = [];

    private int $issued = 0;

    /**
     * @param ?string[] $resourceScopes
     * @param string[]  $serverScopes
     * @param ?string[] $codeChallengeMethods
     */
    public function __construct(
        public string $resource = 'https://mcp.example.com/mcp',
        private readonly ?array $resourceScopes = null,
        private readonly array $serverScopes = [],
        private readonly bool $insecureEndpoints = false,
        public string $authorizationServer = 'https://auth.example.com',
        private readonly bool $refreshTokens = false,
        private readonly bool $refuseOfflineAccess = false,
        private readonly ?string $codeError = null,
        private readonly bool $hasAuthorizationEndpoint = true,
        private readonly ?array $codeChallengeMethods = ['S256'],
        private readonly ?string $authorizationEndpoint = null,
        private readonly bool $announcesIssuer = true,
        private readonly string $issuedTokenType = CrossAppAccess::AUTHORIZATION_GRANT_TOKEN_TYPE,
        private readonly bool $clientMetadataDocuments = false,
        private readonly bool $identityProviderGrants = true,
        private readonly ?array $tokenEndpointAuthMethods = null,
    ) {
    }

    /**
     * @param string[] $scopes
     */
    public function challenge(array $scopes = [], int $status = 401, ?string $error = null): ResponseInterface
    {
        $parameters = 'resource_metadata="https://mcp.example.com/.well-known/oauth-protected-resource/mcp"';

        if ([] !== $scopes) {
            $parameters = \sprintf('scope="%s", ', implode(' ', $scopes)).$parameters;
        }

        if (null !== $error) {
            $parameters = \sprintf('error="%s", ', $error).$parameters;
        }

        return new Response($status, ['WWW-Authenticate' => 'Bearer '.$parameters]);
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $url = (string) $request->getUri();
        $this->requested[] = $url;
        parse_str((string) $request->getBody(), $parsed);
        $form = [];

        foreach ($parsed as $name => $value) {
            if (\is_string($name) && \is_scalar($value)) {
                $form[$name] = (string) $value;
            }
        }

        return match ($url) {
            'https://mcp.example.com/custom/location.json',
            'https://mcp.example.com/.well-known/oauth-protected-resource/mcp' => self::json(array_filter([
                'resource' => $this->resource,
                'authorization_servers' => [...$this->otherAuthorizationServers, $this->authorizationServer],
                'scopes_supported' => $this->resourceScopes,
            ], static fn (mixed $value): bool => null !== $value)),

            'https://auth.example.com/.well-known/oauth-authorization-server',
            'https://new-auth.example.com/.well-known/oauth-authorization-server' => self::json([
                'issuer' => substr($url, 0, -\strlen('/.well-known/oauth-authorization-server')),
                'authorization_endpoint' => null !== $this->authorizationEndpoint ? $this->authorizationEndpoint : ($this->hasAuthorizationEndpoint ? ($this->insecureEndpoints ? 'http' : 'https').'://auth.example.com/authorize' : null),
                'token_endpoint' => ($this->insecureEndpoints ? 'http' : 'https').'://auth.example.com/token',
                'registration_endpoint' => ($this->insecureEndpoints ? 'http' : 'https').'://auth.example.com/register',
                'client_id_metadata_document_supported' => $this->clientMetadataDocuments,
                'scopes_supported' => $this->serverScopes,
                'grant_types_supported' => $this->hasAuthorizationEndpoint ? $this->grantTypes : ['client_credentials'],
                'code_challenge_methods_supported' => $this->codeChallengeMethods,
                'authorization_response_iss_parameter_supported' => $this->announcesIssuer,
                ...(null !== $this->tokenEndpointAuthMethods ? ['token_endpoint_auth_methods_supported' => $this->tokenEndpointAuthMethods] : []),
            ]),

            'https://auth.example.com/register' => $this->register((string) $request->getBody()),
            'https://auth.example.com/token' => $this->issueToken($form),
            'https://idp.example.com/token' => $this->exchangeToken($form),

            default => new Response(404),
        };
    }

    /**
     * Called by the stub handler's caller: the authorization request never leaves the
     * SDK as an HTTP call, so its parameters are recorded from the URL instead.
     */
    public function recordAuthorization(string $url): void
    {
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        $flat = [];

        foreach ($query as $name => $value) {
            if (\is_string($name) && \is_scalar($value)) {
                $flat[$name] = (string) $value;
            }
        }
        $this->authorization = $flat;
    }

    private function register(string $body): ResponseInterface
    {
        $this->registration = json_decode($body, true) ?: [];

        return self::json(['client_id' => 'registered-client', 'client_secret' => 'registered-secret'], 201);
    }

    /**
     * @param array<string, mixed> $form
     */
    private function exchangeToken(array $form): ResponseInterface
    {
        $this->exchange = $form;

        return self::json($this->identityProviderGrants ? [
            'access_token' => 'an-authorization-grant',
            'issued_token_type' => $this->issuedTokenType,
            'token_type' => 'N_A',
        ] : []);
    }

    /**
     * @param array<string, string> $form
     */
    private function issueToken(array $form): ResponseInterface
    {
        $flat = [];

        foreach ($form as $name => $value) {
            if (\is_string($name) && \is_scalar($value)) {
                $flat[$name] = (string) $value;
            }
        }
        $this->token = $flat;
        $scope = $this->authorization['scope'] ?? '';

        if (null !== $this->unknownClient && $this->unknownClient === ($form['client_id'] ?? null)) {
            return self::json(['error' => 'invalid_client'], 401);
        }

        // Keycloak accepts offline_access at the authorization endpoint, and only refuses it
        // here, for a user who may not have offline tokens.
        if ($this->refuseOfflineAccess && 'authorization_code' === $form['grant_type'] && \in_array('offline_access', explode(' ', $scope), true)) {
            return self::json(['error' => 'not_allowed', 'error_description' => 'Offline tokens not allowed for the user or client'], 400);
        }

        if (null !== $this->codeError && 'authorization_code' === $form['grant_type']) {
            return self::json(['error' => $this->codeError], 400);
        }

        if (null !== $this->refreshAnswer && 'refresh_token' === $form['grant_type']) {
            return $this->refreshAnswer;
        }

        if (!$this->refreshTokens) {
            return self::json(['access_token' => 'access-token-'.++$this->issued, 'token_type' => 'Bearer', 'expires_in' => $this->expiresIn]);
        }

        return self::json(['access_token' => 'access-token-'.++$this->issued, 'token_type' => 'Bearer', 'expires_in' => $this->expiresIn, 'refresh_token' => 'refresh-token-'.$this->issued, 'scope' => $scope]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function json(array $payload, int $status = 200): ResponseInterface
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($payload));
    }
}
