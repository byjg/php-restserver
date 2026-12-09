<?php

namespace Tests;

use ByJG\RestServer\Exception\Error404Exception;
use ByJG\RestServer\MockResponse;
use ByJG\RestServer\OutputProcessor\JsonOutputProcessor;
use ByJG\RestServer\OutputProcessor\XmlOutputProcessor;
use ByJG\RestServer\Route\Route;
use ByJG\RestServer\Route\RouteList;
use ByJG\Util\Uri;
use ByJG\WebRequest\Psr7\Request;
use PHPUnit\Framework\TestCase;

class MockResponseTest extends TestCase
{
    private const JSON = '{"error":{"type":"Error 404","message":"Not here"}}';

    private mixed $accept;

    protected function setUp(): void
    {
        $this->accept = $_SERVER['HTTP_ACCEPT'] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->accept === null) {
            unset($_SERVER['HTTP_ACCEPT']);
        } else {
            $_SERVER['HTTP_ACCEPT'] = $this->accept;
        }
    }

    private function route(): Route
    {
        return Route::get('/item')->withOutputProcessor([JsonOutputProcessor::class, XmlOutputProcessor::class]);
    }

    public function testErrorHandlerFromRouteIgnoresTheGlobalAccept(): void
    {
        // The Accept header of the current PHP request must not change a mock response
        $_SERVER['HTTP_ACCEPT'] = 'application/xml';

        $result = MockResponse::errorHandlerFromRoute(new Error404Exception('Not here'), new JsonOutputProcessor(), $this->route());

        $this->assertEquals(self::JSON, $result);
    }

    public function testErrorHandlerFromRouteUsesTheGivenAccept(): void
    {
        unset($_SERVER['HTTP_ACCEPT']);

        $result = MockResponse::errorHandlerFromRoute(new Error404Exception('Not here'), new JsonOutputProcessor(), $this->route(), 'application/xml');

        $this->assertStringStartsWith('<?xml', (string)$result);
        $this->assertStringContainsString('<message>Not here</message>', (string)$result);
    }

    public function testErrorHandlerFromRequestUsesTheRequestAccept(): void
    {
        unset($_SERVER['HTTP_ACCEPT']);
        $routeList = (new RouteList())->addRoute($this->route());
        $request = Request::getInstance(new Uri('http://localhost/item'))
            ->withMethod('GET')
            ->withHeader('Accept', 'application/xml');

        $result = MockResponse::errorHandlerFromRequest(new Error404Exception('Not here'), new JsonOutputProcessor(), $routeList, $request);

        $this->assertStringStartsWith('<?xml', (string)$result);
        $this->assertStringContainsString('<message>Not here</message>', (string)$result);
    }
}
