<?php

namespace Tests;

use ByJG\RestServer\ErrorHandler;
use ByJG\RestServer\Exception\Error406Exception;
use ByJG\RestServer\HttpResponse;
use ByJG\RestServer\OutputProcessor\BaseOutputProcessor;
use ByJG\RestServer\OutputProcessor\JsonOutputProcessor;
use ByJG\RestServer\OutputProcessor\XmlOutputProcessor;
use ByJG\RestServer\Route\Route;
use ByJG\RestServer\Route\RouteList;
use ByJG\RestServer\Server;
use ByJG\RestServer\Writer\MemoryWriter;
use ByJG\Util\Uri;
use ByJG\WebRequest\Psr7\ServerRequest;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Content-Type a route sets in its response chooses the output processor, and is sent as it was set.
 */
class ResponseContentTypeTest extends TestCase
{
    #[Override]
    public function tearDown(): void
    {
        ErrorHandler::getInstance()->unregister();
    }

    public static function contentTypes(): array
    {
        return [
            'SOAP 1.2' => ['application/soap+xml', XmlOutputProcessor::class],
            'SOAP 1.2 with charset' => ['application/soap+xml; charset=utf-8', XmlOutputProcessor::class],
            'SOAP 1.1 with charset' => ['text/xml; charset=utf-8', XmlOutputProcessor::class],
            'no space before the parameter' => ['application/json;charset=utf-8', JsonOutputProcessor::class],
            'any case' => ['Application/JSON', JsonOutputProcessor::class],
        ];
    }

    #[DataProvider('contentTypes')]
    public function testFindsTheOutputProcessor(string $contentType, string $expected): void
    {
        $this->assertSame($expected, BaseOutputProcessor::getFromContentType($contentType));
    }

    public function testAnUnknownContentTypeIsStillRefused(): void
    {
        $this->expectException(Error406Exception::class);
        $this->expectExceptionMessage('There is no output processor for application/pdf; version=1');

        BaseOutputProcessor::getFromContentType('application/pdf; version=1');
    }

    public function testASoap12ResponseIsSentAsTheRouteWroteIt(): void
    {
        $envelope = '<?xml version="1.0"?><env:Envelope xmlns:env="http://www.w3.org/2003/05/soap-envelope"/>';
        $routes = (new RouteList())->addRoute(Route::post('/soap')->withClosure(
            function (HttpResponse $response) use ($envelope) {
                $response->addHeader('Content-Type', 'application/soap+xml; charset=utf-8');
                $response->write($envelope);
            }
        ));

        $writer = new MemoryWriter();
        (new Server())
            ->withDefaultOutputProcessor(JsonOutputProcessor::class)
            ->withWriter($writer)
            ->withRequestObject((new ServerRequest(Uri::getInstance('http://localhost/soap')))->withMethod('POST'))
            ->handle($routes, false);

        $contentTypes = array_values(array_filter(
            $writer->getHeaders(),
            fn(string $header) => stripos($header, 'content-type:') === 0
        ));

        $this->assertSame(200, $writer->getStatusCode());
        $this->assertSame($envelope, $writer->getData());
        $this->assertCount(1, $contentTypes);
        $this->assertSame('content-type: application/soap+xml; charset=utf-8', strtolower($contentTypes[0]));
    }
}
