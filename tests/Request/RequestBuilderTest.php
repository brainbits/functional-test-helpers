<?php

declare(strict_types=1);

namespace Brainbits\FunctionalTestHelpers\Tests\Request;

use Brainbits\FunctionalTestHelpers\Request\InvalidRequest;
use Brainbits\FunctionalTestHelpers\Request\RequestBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Security\Core\User\InMemoryUser;

use function current;
use function Safe\json_encode;

#[CoversClass(RequestBuilder::class)]
final class RequestBuilderTest extends TestCase
{
    public function testMethodIsReturned(): void
    {
        $builder = $this->createRequestBuilder('POST');

        $this->assertSame('POST', $builder->getMethod());
    }

    public function testUriIsReturned(): void
    {
        $builder = $this->createRequestBuilder('POST', 'http://127.0.0.1/test/script.php');

        $this->assertSame('http://127.0.0.1/test/script.php', $builder->getUri());
    }

    public function testUriIsSuffixed(): void
    {
        $builder = $this->createRequestBuilder('GET', '/foo')
            ->uriAppend('/bar')
            ->uriAppend('/baz');

        $this->assertSame('/foo/bar/baz', $builder->getUri());
    }

    public function testUriParamIsReplacedInUri(): void
    {
        $builder = $this->createRequestBuilder('GET', '/users/{id}/expand/{expand}')
            ->uriParam('id', 123)
            ->uriParam('expand', 'groups');

        $this->assertSame('/users/123/expand/groups', $builder->getUri());
    }

    public function testUriParamIsEncodedInUri(): void
    {
        $builder = $this->createRequestBuilder('GET', '/users/{expand}')
            ->uriParam('expand', 'with space');

        $this->assertSame('/users/with%20space', $builder->getUri());
    }

    public function testInvalidUriParamThrowsException(): void
    {
        $this->expectException(InvalidRequest::class);
        $this->expectExceptionMessageIsOrContains('foo');

        $this->createRequestBuilder('GET', '/users/{id}/expand/{expand}')
            ->uriParam('foo', 123);
    }

    public function testQueryParamsAreAddedToUri(): void
    {
        $builder = $this->createRequestBuilder('GET', '/users')
            ->queryParam('limit', 100)
            ->queryParam('offset', 10);

        $this->assertSame('/users?limit=100&offset=10', $builder->getUri());
    }

    public function testQueryParamsAreEncodedInUri(): void
    {
        $builder = $this->createRequestBuilder('GET', '/users')
            ->queryParam('with space', 'with space');

        $this->assertSame('/users?with+space=with+space', $builder->getUri());
    }

    public function testParameterValuesAreReturned(): void
    {
        $builder = $this->createRequestBuilder('GET', '/users');

        $this->assertSame([], $builder->getParameters());
    }

    public function testParametersCanBeSet(): void
    {
        $builder = $this->createRequestBuilder('POST', '/users')
            ->parameter('username', 'foo')
            ->parameter('email', 'foo@example.com');

        $this->assertSame(['username' => 'foo', 'email' => 'foo@example.com'], $builder->getParameters());
    }

    public function testServerValuesAreReturned(): void
    {
        $builder = $this->createRequestBuilder('GET', '/users');

        $this->assertSame([], $builder->getServer());
    }

    public function testXmlContentTypeIsSet(): void
    {
        $builder = $this->createRequestBuilder('GET', '/users')
            ->xml();

        $this->assertSame(['CONTENT_TYPE' => 'text/xml'], $builder->getServer());
    }

    public function testJsonContentTypeIsSet(): void
    {
        $builder = $this->createRequestBuilder('GET', '/users')
            ->json();

        $this->assertSame(['CONTENT_TYPE' => 'application/json'], $builder->getServer());
    }

    #[DataProvider('provideJsonData')]
    public function testJsonDataIsSet(mixed $data, string|null $encoded): void
    {
        $builder = $this->createRequestBuilder('GET', '/users')
            ->json($data);

        $this->assertSame($encoded, $builder->getContent());
    }

    /** @return array<string, array{mixed, string|null}> */
    public static function provideJsonData(): array
    {
        return [
            'null' => [null, null], // data is skipped
            'int' => [1, '1'],
            'float' => [1.1, '1.1'],
            'string' => ['text', '"text"'],
            'nested' => [['string' => 'text', 'int' => 1, 'float' => 1.1], '{"string":"text","int":1,"float":1.1}'],
        ];
    }

    public function testAcceptAllIsSet(): void
    {
        $builder = $this->createRequestBuilder('GET', '/users')
            ->acceptAll();

        $this->assertSame(['HTTP_ACCEPT' => '*/*'], $builder->getServer());
    }

    public function testAcceptImagesIsSet(): void
    {
        $builder = $this->createRequestBuilder('GET', '/users')
            ->acceptImages();

        $this->assertSame(['HTTP_ACCEPT' => 'image/*'], $builder->getServer());
    }

    public function testAcceptXmlIsSet(): void
    {
        $builder = $this->createRequestBuilder('GET', '/users')
            ->acceptXml();

        $this->assertSame(['HTTP_ACCEPT' => 'text/xml'], $builder->getServer());
    }

    public function testAcceptJsonIsSet(): void
    {
        $builder = $this->createRequestBuilder('GET', '/users')
            ->acceptJson();

        $this->assertSame(['HTTP_ACCEPT' => 'application/json'], $builder->getServer());
    }

    public function testAuthorizationHeaderIsSetOnAuthBearerCall(): void
    {
        $builder = $this->createRequestBuilder('GET', '/users')
            ->authBearer('foo');

        $this->assertSame(['HTTP_AUTHORIZATION' => 'Bearer foo'], $builder->getServer());
    }

    public function testAuthorizationHeaderIsSetOnAuthTokenCall(): void
    {
        $builder = $this->createRequestBuilder('GET', '/users')
            ->authToken('foo');

        $this->assertSame(['HTTP_AUTHORIZATION' => 'Bearer ["foo"]'], $builder->getServer());
    }

    public function testAuthorizationHeaderWithAdditionalParametersIsSetOnAuthTokenCall(): void
    {
        $builder = $this->createRequestBuilder('GET', '/users')
            ->authToken('foo', ['bar', 'baz']);

        $this->assertSame(['HTTP_AUTHORIZATION' => 'Bearer ["foo",["bar","baz"]]'], $builder->getServer());
    }

    public function testAuthenticationHeadersAreSetOnAuthBasicCall(): void
    {
        $builder = $this->createRequestBuilder('GET', '/users')
            ->authBasic('user', 'password');

        $this->assertSame(['PHP_AUTH_USER' => 'user', 'PHP_AUTH_PW' => 'password'], $builder->getServer());
    }

    public function testAuthenticationHeadersAreSetOnAuthCall(): void
    {
        $builder = $this->createRequestBuilder('GET', '/users')
            ->auth('foo');

        $this->assertSame(['HTTP_AUTHORIZATION' => 'foo'], $builder->getServer());
    }

    public function testAuthorizationHeaderIsSetOnAuthLoginWithDeprecatedFindUser(): void
    {
        $browser = $this->createMock(KernelBrowser::class);
        $browser->expects($this->once())
            ->method('loginUser')
            ->willReturnSelf();

        RequestBuilder::create(
            static fn (...$params) => new InMemoryUser('foo', 'bar'),
            static fn (...$params) => json_encode($params),
            'GET',
            '/users',
            true,
        )
            ->authLogin('foo', $browser);
    }

    public function testAuthorizationHeaderIsSetOnAuthLoginCall(): void
    {
        $browser = $this->createMock(KernelBrowser::class);
        $browser->expects($this->never())
            ->method('loginUser');

        RequestBuilder::create(
            static fn (...$params) => new InMemoryUser('foo', 'bar'),
            static fn (...$params) => json_encode($params),
            'GET',
            '/users',
            false,
        )
            ->authLogin('foo', $browser);
    }

    public function testFileValuesAreReturned(): void
    {
        $builder = $this->createRequestBuilder('GET', '/users');

        $this->assertSame([], $builder->getFiles());
    }

    public function testSingleFileCanBeSet(): void
    {
        $builder = $this->createRequestBuilder('GET', '/users')
            ->file('single', new UploadedFile(__FILE__, 'test.jpg'));

        $this->assertArrayHasKey('single', $builder->getFiles());
        $this->assertContainsOnlyInstancesOf(UploadedFile::class, $builder->getFiles());
    }

    public function testMultipleFilesCanBeSet(): void
    {
        $files = [
            new UploadedFile(__FILE__, 'test1.jpg'),
            new UploadedFile(__FILE__, 'test2.jpg'),
        ];
        $builder = $this->createRequestBuilder('GET', '/users')
            ->file('multiple', $files);

        $this->assertArrayHasKey('multiple', $builder->getFiles());
        $this->assertContainsOnlyInstancesOf(UploadedFile::class, $builder->getFiles()['multiple']);
    }

    public function testMultipleNestedFilesCanBeSet(): void
    {
        $files = [
            'foo' => [
                'bar' => [
                    'baz' => [
                        new UploadedFile(__FILE__, 'test1.jpg'),
                        new UploadedFile(__FILE__, 'test2.jpg'),
                    ],
                ],
            ],
        ];
        $builder = $this->createRequestBuilder('GET', '/users')
            ->file('nested', $files);

        $this->assertArrayHasKey('nested', $builder->getFiles());
        $this->assertArrayHasKey('foo', $builder->getFiles()['nested']);
        $this->assertArrayHasKey('bar', $builder->getFiles()['nested']['foo']);
        $this->assertArrayHasKey('baz', $builder->getFiles()['nested']['foo']['bar']);
        $this->assertContainsOnlyInstancesOf(UploadedFile::class, $builder->getFiles()['nested']['foo']['bar']['baz']);
    }

    public function testInvalidFilesThrowsException(): void
    {
        $this->expectException(InvalidRequest::class);
        $this->expectExceptionMessageIsOrContains(
            'Parameter 2 of file() needs to be either an array of UploadedFiles, or a single UploadedFile',
        );

        $files = ['foo' => 'bar'];
        $this->createRequestBuilder('GET', '/users')
            ->file('invalid', $files); // @phpstan-ignore-line
    }

    public function testFilesCanBeSetByPath(): void
    {
        $builder = $this->createRequestBuilder('GET', '/users')
            ->fileByPath('foo', __FILE__);

        $this->assertArrayHasKey('foo', $builder->getFiles());
        $this->assertContainsOnlyInstancesOf(UploadedFile::class, $builder->getFiles());
    }

    public function testContentIsReturned(): void
    {
        $builder = $this->createRequestBuilder('GET', '/users');

        $this->assertNull($builder->getContent());
    }

    public function testChangeHistoryIsReturned(): void
    {
        $builder = $this->createRequestBuilder('GET', '/users');

        $this->assertTrue($builder->getChangeHistory());
    }

    public function testSessionValuesAreStored(): void
    {
        $builder = $this->createRequestBuilder('GET', '/users')
            ->sessionValue('username', 'tester')
            ->sessionValue('amount', 123)
            ->sessionValue('price', 999.9)
            ->sessionValue('complex', [1, 'abc', 3.5, [1, 2, 3], ['a', 'b', 'c']]);

        $this->assertSame([
            'username' => 'tester',
            'amount' => 123,
            'price' => 999.9,
            'complex' => [1, 'abc', 3.5, [1, 2, 3], ['a', 'b', 'c']],
        ], $builder->getSessionValues());
    }

    public function testSessionValuesAreReturned(): void
    {
        $builder = $this->createRequestBuilder('GET', '/users');

        $this->assertSame([], $builder->getSessionValues());
    }

    private function createRequestBuilder(string $method = 'GET', string $uri = '/foo'): RequestBuilder
    {
        return RequestBuilder::create(
            static fn (...$params) => current($params),
            static fn (...$params) => json_encode($params),
            $method,
            $uri,
        );
    }

    public function testLoginAs(): void
    {
        $user = new stdClass();
        $builder = $this->createRequestBuilder('GET', '/users')->loginAs($user, 'admin', ['foo' => 'bar']);

        self::assertSame($user, $builder->getLoginUser());
        self::assertSame('admin', $builder->getLoginFirewall());
        self::assertSame(['foo' => 'bar'], $builder->getLoginTokenAttributes());
        self::assertFalse($builder->isLogout());

        $builder->logout();

        self::assertNull($builder->getLoginUser());
        self::assertTrue($builder->isLogout());
    }

    public function testCsrfToken(): void
    {
        $builder = $this->createRequestBuilder('POST', '/users')->csrfToken('form')->csrfToken('delete', 'token');

        self::assertSame(['form' => '_token', 'delete' => 'token'], $builder->getCsrfTokens());
    }

    public function testQueryParams(): void
    {
        $builder = $this->createRequestBuilder('GET', '/users#top')
            ->queryParams(['ids' => [1, 2], 'active' => true, 'deleted' => false, 'skip' => null, 'q' => 'a b']);

        self::assertSame('/users?ids%5B0%5D=1&ids%5B1%5D=2&active=1&deleted=0&q=a%20b#top', $builder->getUri());
    }

    public function testHeaders(): void
    {
        $builder = $this->createRequestBuilder('GET', '/users')
            ->header('X-Custom-Header', 'a')
            ->header('Content-Type', 'text/plain')
            ->ajax()
            ->acceptLanguage('de')
            ->host('app.test');

        self::assertSame([
            'HTTP_X_CUSTOM_HEADER' => 'a',
            'CONTENT_TYPE' => 'text/plain',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            'HTTP_ACCEPT_LANGUAGE' => 'de',
            'HTTP_HOST' => 'app.test',
        ], $builder->getServer());
    }

    public function testFormAndClientOptions(): void
    {
        $builder = $this->createRequestBuilder('POST', '/users')
            ->form(['name' => 'peter'])
            ->followRedirects()
            ->disableReboot()
            ->changeHistory(false);

        self::assertSame(['name' => 'peter'], $builder->getParameters());
        self::assertSame('application/x-www-form-urlencoded', $builder->getServer()['CONTENT_TYPE']);
        self::assertTrue($builder->getFollowRedirects());
        self::assertTrue($builder->isRebootDisabled());
        self::assertFalse($builder->getChangeHistory());
    }

    public function testFormWithNumericFieldNames(): void
    {
        $builder = $this->createRequestBuilder('POST', '/users')->form(['123' => 'checked', 'name' => 'peter']);

        self::assertSame(['123' => 'checked', 'name' => 'peter'], $builder->getParameters());
    }

    public function testFormWithFilesStaysMultipart(): void
    {
        $builder = $this->createRequestBuilder('POST', '/users')
            ->fileByContent('document', 'a', 'a.txt')
            ->form(['name' => 'peter']);

        self::assertSame('multipart/form-data', $builder->getServer()['CONTENT_TYPE']);

        RequestBuilder::removeTemporaryFiles();
    }

    public function testTemporaryFilesAreRemoved(): void
    {
        $builder = $this->createRequestBuilder('POST', '/users')->fileByContent('f', 'a', 'a.txt');
        $file = $builder->getFiles()['f'];
        self::assertInstanceOf(UploadedFile::class, $file);
        self::assertFileExists($file->getPathname());

        RequestBuilder::removeTemporaryFiles();

        self::assertFileDoesNotExist($file->getPathname());
    }
}
