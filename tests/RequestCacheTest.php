<?php
namespace FrameworkTests;

use think\Request;

final class RequestCacheTest
{
    private static function packet(string $method, string $type, string $body): string
    {
        return "$method /probe?q=hello HTTP/1.1\r\nHost: localhost\r\nCookie: sample=ok\r\n"
            . "Content-Type: $type\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body;
    }

    private static function snapshot(Request $request): array
    {
        return [$request->method(), $request->path(), $request->header(), $request->cookie(),
            $request->rawBody(), $request->get(), $request->param()];
    }

    private static function cached(Request $request): Request
    {
        // TcpConnection::baseRead calls destroy on the copy after onMessage.
        $copy = clone $request;
        $copy->destroy();
        return $copy;
    }

    public static function run(): void
    {
        TestRunner::group('Workerman request cache lifecycle');
        foreach ([
            ['GET', 'text/plain', ''],
            ['POST', 'application/json', '{"rows":[{"name":"a<b","id":7}],"optional":null}'],
            ['POST', 'application/x-www-form-urlencoded', 'a=1&b%5Bx%5D=two'],
            ['PUT', 'application/json', '{"name":"x"}'],
            ['PATCH', 'application/x-www-form-urlencoded', 'patch=1'],
            ['DELETE', 'application/json', '{"id":9}'],
        ] as [$method, $type, $body]) {
            TestRunner::test("$method $type releases parsed data and replays identically", static function () use ($method, $type, $body) {
                $wire = self::packet($method, $type, $body);
                $original = new Request($wire);
                $original->filter('htmlspecialchars');
                $expected = self::snapshot($original);
                $current = $original;
                for ($i = 0; $i < 3; ++$i) {
                    $current = self::cached($current);
                    foreach (['data', 'get', 'post', 'param', 'put'] as $key) {
                        $value = (new \ReflectionProperty(Request::class, $key))->getValue($current);
                        TestRunner::assertSame($key === 'put' ? null : [], $value, "retained $key at replay $i");
                    }
                    $current->filter('htmlspecialchars');
                    TestRunner::assertSame($expected, self::snapshot($current));
                }
                TestRunner::assertSame($expected, self::snapshot($original));
            });
        }

        TestRunner::test('request identities, dispatch and filter do not survive a cache hit', static function () {
            $wire = self::packet('GET', 'text/plain', '');
            $request = new Request($wire);
            $fresh = new Request($wire);
            $request->batchNumber = $request->moduleCode = $request->userUUID = 'first';
            $request->userId = $request->tenantId = $request->unionUserId = $request->projectId = 7;
            $request->app = $request->name = 'probe';
            $request->module('module')->controller('ctl')->action('act');
            $request->domain('custom')->url('custom')->baseUrl('custom');
            $request->route(['id' => 7]);
            $marker = new \stdClass();
            $weak = \WeakReference::create($marker);
            $request->dispatch(['handler' => $marker]);
            $request->routeInfo(['meta' => $marker]);
            $request->filter(static fn ($v) => $marker);
            $request->xuserinfo = ['tag' => $marker];
            $request->context['user'] = $request->properties['tag'] = $marker;
            $copy = self::cached($request);
            TestRunner::assertSame(7, $request->tenantId);
            TestRunner::assertSame($marker, $request->dispatch()['handler']);
            unset($marker, $request);
            TestRunner::assertNull($weak->get(), 'cache kept the original object graph alive');
            TestRunner::assertSame(get_object_vars($fresh), get_object_vars($copy));
            foreach (['dispatch', 'routeInfo', 'route', 'module', 'filter', 'url', 'baseUrl'] as $method) {
                TestRunner::assertSame($fresh->$method(), $copy->$method(), $method);
            }
        });

        TestRunner::test('failed upload releases its file and can be parsed again', static function () {
            $body = "--probe\r\nContent-Disposition: form-data; name=\"file\"; filename=\"probe.txt\"\r\n"
                . "Content-Type: text/plain\r\n\r\nhello\r\n--probe--\r\n";
            $request = new Request(self::packet('POST', 'multipart/form-data; boundary=probe', $body));
            $path = $request->file('file')->getPathname();
            $request->resetAfterFailure();
            TestRunner::assertFalse(is_file($path));
            $next = $request->file('file')->getPathname();
            TestRunner::assertSame('hello', file_get_contents($next));
            unset($request);
            TestRunner::assertFalse(is_file($next));
        });

        TestRunner::test('multipart copies reparse without deleting the active upload', static function () {
            $body = "--probe\r\nContent-Disposition: form-data; name=\"file\"; filename=\"probe.txt\"\r\n"
                . "Content-Type: text/plain\r\n\r\nhello\r\n--probe--\r\n";
            $wire = self::packet('POST', 'multipart/form-data; boundary=probe', $body);
            $request = new Request($wire);
            $first = $request->file('file')->getPathname();
            $copy = self::cached($request);
            $second = $copy->file('file')->getPathname();
            TestRunner::assertTrue($first !== $second, 'upload reused the original temporary file');
            TestRunner::assertSame('hello', file_get_contents($second));
            $copy->destroy(); // Direct destroy on the active request must preserve destructor cleanup.
            unset($copy);
            TestRunner::assertFalse(is_file($second));
            TestRunner::assertTrue(is_file($first));
            unset($request);
            TestRunner::assertFalse(is_file($first));
        });
    }
}
