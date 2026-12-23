<?php

namespace FrameworkTests;

use think\App;
use think\Middleware;
use think\Request;
use think\Response;
use think\Route;
use Workerman\Connection\TcpConnection;

final class ReplayController
{
    public function show(Request $request): Response
    {
        return new Response('show');
    }

    public function fallback(Request $request): Response
    {
        return new Response('fallback');
    }
}

final class DispatchReplayTest extends App
{
    private static bool $failSend = false;
    private static string $body = '';

    protected static function send(TcpConnection $connection, $response, Request $request)
    {
        self::$body = explode("\r\n\r\n", (string)$response, 2)[1];
        if (self::$failSend) {
            $request->tenantId = 9;
            $request->userId = 42;
            $request->xuserinfo = 'previous';
            throw new \RuntimeException('send failed');
        }
    }

    protected static function exceptionResponse(\Throwable $e, $request)
    {
        throw $e;
    }

    private static function packet(string $path, string $value = 'a'): Request
    {
        return new Request("POST /$path HTTP/1.1\r\nHost: example.test\r\nContent-Length: 1\r\n\r\n$value");
    }

    public static function run(): void
    {
        TestRunner::group('HTTP callback replay');
        $config = C();
        $saved = [self::$_callbacks, self::$_request, self::$_connection, self::$_container, self::$modulePath];
        $routeState = (new \ReflectionClass(Route::class))->getStaticProperties();
        $instances = new \ReflectionProperty(Middleware::class, '_instances');
        $middlewareState = $instances->getValue();
        try {
            C(['DEFAULT_MODULE' => 'replay', 'MULTI_MODULE' => false, 'URL_ROUTE_ON' => true,
                'URL_DOMAIN_DEPLOY' => false, 'URL_ROUTE_MUST' => true, 'URL_PATHINFO_DEPR' => '/',
                'URL_CONTROLLER_LAYER' => 'controller', 'CONTROLLER_SUFFIX' => true, 'EMPTY_CONTROLLER' => '',
                'URL_CONVERT' => false, 'ACTION_SUFFIX' => '', 'ROUTE_CHECK_CACHE' => false]);
            if (!class_exists('replay\\controller\\ReplayController', false)) {
                class_alias(ReplayController::class, 'replay\\controller\\ReplayController');
            }
            self::$_container = new class {
                public function getObjByName($name) { return new $name(); }
            };
            self::clearCache();
            $app = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
            $conn = (new \ReflectionClass(TcpConnection::class))->newInstanceWithoutConstructor();
            foreach (['probe/fixed', 'probe/item/:id'] as $rule) {
                Route::rule($rule, 'Replay/show', 'POST');
            }
            foreach (['probe/fixed' => null, 'probe/item/37' => '37'] as $path => $id) {
                TestRunner::test("$path retains route state but not earlier input", static function () use ($app, $conn, $path, $id) {
                    $first = self::packet($path);
                    $app->onMessage($conn, $first);
                    $info = $first->routeInfo();
                    $dispatch = $first->dispatch();
                    $stack = Route::getOption();
                    $callback = self::$_callbacks['POST' . $path][0];
                    TestRunner::assertSame('module', $dispatch['type']);
                    TestRunner::assertSame('Replay/show', $info['route']);
                    $first->route(['private' => 9]);
                    $first->userId = 7;
                    $copy = clone $first;
                    $copy->destroy();
                    foreach ([$copy, self::packet($path, 'b')] as $request) {
                        $app->onMessage($conn, $request);
                        TestRunner::assertSame('show', self::$body);
                        TestRunner::assertSame('replay', $request->module());
                        TestRunner::assertSame($info, $request->routeInfo());
                        TestRunner::assertSame($dispatch, $request->dispatch());
                        TestRunner::assertSame($stack, Route::getOption());
                        TestRunner::assertSame($id, $request->route('id'));
                        TestRunner::assertNull($request->route('private'));
                        TestRunner::assertSame(0, $request->userId);
                        TestRunner::assertSame($callback, self::$_callbacks['POST' . $path][0]);
                    }
                });
            }
            TestRunner::test('changing a static target invalidates the parsed handler', static function () use ($app, $conn) {
                foreach (['show', 'fallback', 'show'] as $action) {
                    Route::rule('probe/change', 'Replay/' . $action, 'POST');
                    for ($i = 0; $i < 2; ++$i) {
                        $r = self::packet('probe/change');
                        $app->onMessage($conn, $r);
                        TestRunner::assertSame($action, self::$body);
                        TestRunner::assertSame('Replay/' . $action, $r->routeInfo()['route']);
                    }
                }
            });
            TestRunner::test('same target uses the current middleware chain', static function () use ($app, $conn, $instances) {
                $pipes = [];
                foreach (['first', 'second'] as $tag) {
                    $pipes[$tag] = [static function ($r, $next) use ($tag) {
                        $r->context['visited'][] = $tag;
                        return $next($r);
                    }];
                }
                $instances->setValue(null, $pipes);
                foreach (['first', 'second', '', 'first'] as $tag) {
                    Route::rule('probe/pipes', 'Replay/show', 'POST', ['middleware' => $tag]);
                    $r = self::packet('probe/pipes');
                    $app->onMessage($conn, $r);
                    TestRunner::assertSame('show', self::$body);
                    TestRunner::assertSame($tag === '' ? [] : [$tag], $r->context['visited'] ?? []);
                }
            });
            TestRunner::test('same path re-evaluates request-dependent conditions', static function () use ($app, $conn) {
                $allow = true;
                Route::rule('switch/choice', 'Replay/show', 'POST', ['callback' => static function () use (&$allow) { return $allow; }]);
                Route::rule('switch/:key', 'Replay/fallback', 'POST');
                foreach ([true, false, true, false] as $allow) {
                    $request = self::packet('switch/choice');
                    $app->onMessage($conn, $request);
                    TestRunner::assertSame($allow ? 'show' : 'fallback', self::$body);
                    TestRunner::assertSame($allow ? null : 'choice', $request->route('key'));
                }
            });
            TestRunner::test('escaped send error cannot contaminate the cached packet', static function () use ($app, $conn) {
                $r = self::packet('probe/fixed');
                self::$failSend = true;
                try {
                    $app->onMessage($conn, $r);
                    throw new \LogicException('send must throw');
                } catch (\RuntimeException $e) {
                    TestRunner::assertSame('send failed', $e->getMessage());
                } finally {
                    self::$failSend = false;
                }
                TestRunner::assertSame([0, 0, '', [], []], [$r->userId, $r->tenantId, $r->xuserinfo, $r->routeInfo(), $r->dispatch()]);
                $app->onMessage($conn, $r);
                TestRunner::assertSame('show', self::$body);
            });
        } finally {
            $instances->setValue(null, $middlewareState);
            foreach ($routeState as $key => $value) {
                (new \ReflectionProperty(Route::class, $key))->setValue(null, $value);
            }
            [self::$_callbacks, self::$_request, self::$_connection, self::$_container, self::$modulePath] = $saved;
            C($config);
        }
    }
}
