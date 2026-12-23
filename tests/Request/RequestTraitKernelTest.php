<?php

declare(strict_types=1);

namespace Brainbits\FunctionalTestHelpers\Tests\Request;

use Brainbits\FunctionalTestHelpers\Request\RequestTrait;
use Brainbits\FunctionalTestHelpers\Tests\Request\Kernel\TestKernel;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\AbstractBrowser;
use Symfony\Component\BrowserKit\Cookie;

use function Safe\json_decode;

final class RequestTraitKernelTest extends WebTestCase
{
    use RequestTrait;

    public function testSessionValuesWithLocalhost(): void
    {
        $response = $this->request($this->build('GET', 'http://localhost/dump')->sessionValue('foo', 'bar'));

        $this->assertSame(['foo' => 'bar'], json_decode((string) $response->getContent(), true)['session']);
    }

    public function testSessionValuesWithAnotherHost(): void
    {
        $response = $this->request($this->build('GET', 'http://example.com/dump')->sessionValue('foo', 'bar'));

        $data = json_decode((string) $response->getContent(), true);
        $this->assertSame('example.com', $data['host']);
        $this->assertSame(['foo' => 'bar'], $data['session']);
    }

    public function testSessionValuesAfterTheAppStartedASessionOnAnotherHost(): void
    {
        // the session cookie of the response is bound to localhost
        $this->request($this->build('GET', 'http://localhost/session-start'));

        $response = $this->request($this->build('GET', 'http://example.com/dump')->sessionValue('foo', 'bar'));

        $this->assertSame(['foo' => 'bar'], json_decode((string) $response->getContent(), true)['session']);
    }

    public function testSessionValuesAreAddedToTheSessionOfTheHost(): void
    {
        $this->request($this->build('GET', 'http://localhost/session-start'));
        $this->request($this->build('GET', 'http://example.com/session-start'));

        $response = $this->request($this->build('GET', 'http://example.com/dump')->sessionValue('foo', 'bar'));
        $this->assertSame(
            ['started' => 'example.com', 'foo' => 'bar'],
            json_decode((string) $response->getContent(), true)['session'],
        );

        $response = $this->request($this->build('GET', 'http://localhost/dump')->sessionValue('foo', 'baz'));
        $this->assertSame(
            ['started' => 'localhost', 'foo' => 'baz'],
            json_decode((string) $response->getContent(), true)['session'],
        );
    }

    public function testSessionValuesForRelativeUriUseTheHostOfTheClient(): void
    {
        $this->request($this->build('GET', 'http://localhost/session-start'));

        // the client of this test has custom.test as HTTP_HOST
        $response = $this->request($this->build('GET', '/dump')->sessionValue('foo', 'bar'));

        $data = json_decode((string) $response->getContent(), true);
        $this->assertSame('custom.test', $data['host']);
        $this->assertSame(['foo' => 'bar'], $data['session']);
    }

    public function testSessionValuesForHttpKeepTheSecureSessionOfTheHost(): void
    {
        $this->request($this->build('GET', 'https://localhost/session-start'));
        $this->makeSessionCookieSecure('localhost');

        $this->request($this->build('GET', 'http://localhost/dump')->sessionValue('foo', 'bar'));

        $response = $this->request($this->build('GET', 'https://localhost/dump'));
        $this->assertSame(
            ['started' => 'localhost', 'foo' => 'bar'],
            json_decode((string) $response->getContent(), true)['session'],
        );
    }

    public function testSessionValuesForHttpDoNotEndUpInTheSessionOfAnotherHost(): void
    {
        $this->request($this->build('GET', 'https://other.test/session-start'));
        $this->request($this->build('GET', 'https://localhost/session-start'));
        $this->makeSessionCookieSecure('localhost');

        $this->request($this->build('GET', 'http://localhost/dump')->sessionValue('foo', 'bar'));

        $response = $this->request($this->build('GET', 'https://other.test/dump'));
        $this->assertSame(
            ['started' => 'other.test'],
            json_decode((string) $response->getContent(), true)['session'],
        );

        $response = $this->request($this->build('GET', 'https://localhost/dump'));
        $this->assertSame(
            ['started' => 'localhost', 'foo' => 'bar'],
            json_decode((string) $response->getContent(), true)['session'],
        );
    }

    public function testCsrfTokenAfterTheAppStartedASessionOnAnotherHost(): void
    {
        $this->request($this->build('GET', 'http://localhost/session-start'));

        $response = $this->request($this->build('POST', 'https://example.com/csrf')->csrfToken('form'));

        $this->assertSame(['valid' => true], json_decode((string) $response->getContent(), true));
    }

    public function testCsrfTokenIsAcceptedByTheTokenManager(): void
    {
        $response = $this->request($this->build('POST', '/csrf')->csrfToken('form'));

        $this->assertSame(['valid' => true], json_decode((string) $response->getContent(), true));
    }

    public function testCsrfTokenForHttps(): void
    {
        $response = $this->request($this->build('POST', 'https://localhost/csrf')->csrfToken('form'));

        $this->assertSame(['valid' => true], json_decode((string) $response->getContent(), true));
    }

    public function testCsrfTokenForRelativeUriAfterHttpsRequest(): void
    {
        $this->request($this->build('GET', 'https://localhost/dump'));

        $response = $this->request($this->build('POST', '/csrf')->csrfToken('form'));

        $this->assertSame(['valid' => true], json_decode((string) $response->getContent(), true));
    }

    public function testCsrfTokenForHttpsServerParameter(): void
    {
        $response = $this->request($this->build('POST', '/csrf')->server('HTTPS', 'on')->csrfToken('form'));

        $this->assertSame(['valid' => true], json_decode((string) $response->getContent(), true));
    }

    public function testCsrfTokenForHttpUriWithHttpsClient(): void
    {
        self::getRequestClient()->setServerParameter('HTTPS', 'on');

        $response = $this->request($this->build('POST', 'http://localhost/csrf')->csrfToken('form'));

        $this->assertSame(['valid' => true], json_decode((string) $response->getContent(), true));
    }

    public function testCsrfTokenForHttpsUriWithoutHttpsServerParameter(): void
    {
        $response = $this->request(
            $this->build('POST', 'https://localhost/csrf')->server('HTTPS', '0')->csrfToken('form'),
        );

        $this->assertSame(['valid' => true], json_decode((string) $response->getContent(), true));
    }

    public function testCsrfTokenForRelativeUriWithHttpsServerParameterOff(): void
    {
        // the browser tests the parameter for truthiness, so it sends this request with https
        $response = $this->request($this->build('POST', '/csrf')->server('HTTPS', 'off')->csrfToken('form'));

        $this->assertSame(['valid' => true], json_decode((string) $response->getContent(), true));
    }

    public function testCsrfTokenForRelativeUriWithHttpsClient(): void
    {
        self::getRequestClient()->setServerParameter('HTTPS', 'on');

        $response = $this->request($this->build('POST', '/csrf')->csrfToken('form'));

        $this->assertSame(['valid' => true], json_decode((string) $response->getContent(), true));
    }

    public function testCsrfTokenForRelativeUriWithHttpsServerParameterAfterHttpRequest(): void
    {
        $this->request($this->build('GET', 'http://localhost/dump'));

        $response = $this->request($this->build('POST', '/csrf')->server('HTTPS', 'on')->csrfToken('form'));

        $this->assertSame(['valid' => true], json_decode((string) $response->getContent(), true));
    }

    public function testCsrfTokenForRelativeUriWithColonIgnoresHttpsServerParameter(): void
    {
        // the browser skips the parameter for a URI that parse_url() gives a scheme
        $response = $this->request($this->build('POST', 'csrf:colon')->server('HTTPS', 'on')->csrfToken('form'));

        $this->assertSame(['valid' => true], json_decode((string) $response->getContent(), true));
    }

    public function testCsrfTokenInNestedField(): void
    {
        $response = $this->request(
            $this->build('POST', '/csrf-nested')
                ->form(['profile' => ['name' => 'peter']])
                ->csrfToken('profile', 'profile[_token]'),
        );

        $this->assertSame(['valid' => true], json_decode((string) $response->getContent(), true));
    }

    public function testFollowRedirectsAppliesToOneRequest(): void
    {
        $this->request($this->build('GET', '/dump')->followRedirects());

        $this->assertFalse(self::getRequestClient()->isFollowingRedirects());
    }

    public function testMissingCsrfTokenIsRejected(): void
    {
        $response = $this->request($this->build('POST', '/csrf'));

        $this->assertSame(['valid' => false], json_decode((string) $response->getContent(), true));
    }

    public function testLogoutRemovesTheSession(): void
    {
        $this->request($this->build('GET', '/dump')->sessionValue('foo', 'bar'));

        $response = $this->request($this->build('GET', '/dump')->logout());

        $this->assertNull(json_decode((string) $response->getContent(), true)['session']);
    }

    public function testCustomClientWithServerDefaults(): void
    {
        $response = $this->request($this->build('GET', '/dump'));

        $this->assertSame('custom.test', json_decode((string) $response->getContent(), true)['host']);
    }

    /**
     * Like an app with framework.session.cookie_secure: an http request doesn't send the cookie.
     */
    private function makeSessionCookieSecure(string $host): void
    {
        $cookieJar = self::getRequestClient()->getCookieJar();
        $cookie = $cookieJar->get('MOCKSESSID', '/', $host);
        $this->assertNotNull($cookie);
        $cookieJar->set(new Cookie('MOCKSESSID', $cookie->getValue(), domain: $host, secure: true));
    }

    /** @return AbstractBrowser<covariant object, covariant object> */
    protected static function createRequestClient(): AbstractBrowser
    {
        return static::createClient([], ['HTTP_HOST' => 'custom.test']);
    }

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }
}
