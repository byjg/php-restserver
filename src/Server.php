<?php

namespace ByJG\RestServer;

use ByJG\RestServer\Attributes\AfterRouteInterface;
use ByJG\RestServer\Attributes\AttributeParse;
use ByJG\RestServer\Attributes\BeforeRouteInterface;
use ByJG\RestServer\Exception\ClassNotFoundException;
use ByJG\RestServer\Exception\ControllerNotRegisteredException;
use ByJG\RestServer\Exception\Error404Exception;
use ByJG\RestServer\Exception\Error405Exception;
use ByJG\RestServer\Exception\Error406Exception;
use ByJG\RestServer\Exception\Error422Exception;
use ByJG\RestServer\Exception\Error520Exception;
use ByJG\RestServer\Exception\InvalidClassException;
use ByJG\RestServer\Exception\OperationIdInvalidException;
use ByJG\RestServer\Middleware\AfterMiddlewareInterface;
use ByJG\RestServer\Middleware\BeforeMiddlewareInterface;
use ByJG\RestServer\Middleware\MiddlewareManagement;
use ByJG\RestServer\Middleware\MiddlewareResult;
use ByJG\RestServer\OutputProcessor\BaseOutputProcessor;
use ByJG\RestServer\OutputProcessor\OutputProcessorInterface;
use ByJG\RestServer\Psr7\Psr7RequestAdapter;
use ByJG\RestServer\Route\RouteList;
use ByJG\RestServer\Route\RouteListInterface;
use ByJG\RestServer\Writer\HttpWriter;
use ByJG\RestServer\Writer\WriterInterface;
use Closure;
use Exception;
use FastRoute\Dispatcher;
use InvalidArgumentException;
use Override;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class Server implements ServerInterface
{
    const string OK = "OK";
    const string METHOD_NOT_ALLOWED = "NOT_ALLOWED";
    const string NOT_FOUND = "NOT FOUND";

    protected bool $useErrorHandler = true;
    protected bool $detailedErrorHandler = false;

    protected string|null $defaultOutputProcessor = null;

    protected array $afterMiddlewareList = [];
    protected array $beforeMiddlewareList = [];

    protected ?HttpRequest $httpRequest = null;
    protected ?HttpResponse $httpResponse = null;

    /** @var WriterInterface */
    protected WriterInterface $writer;

    protected ?ContainerInterface $container = null;
    protected bool $allowUnregisteredControllers = false;
    protected ?TrustedProxies $trustedProxies = null;

    public function __construct(?LoggerInterface $logger = null)
    {
        $this->writer = new HttpWriter();
        ErrorHandler::getInstance()->setLogger($logger ?? new NullLogger());
    }

    /**
     * @param RouteListInterface $routeDefinition
     * @return true
     * @throws Error404Exception
     * @throws Error405Exception
     * @throws Error422Exception
     * @throws Error520Exception
     * @throws OperationIdInvalidException
     * @throws Exception
     * @throws Exception
     */
    protected function process(RouteListInterface $routeDefinition): bool
    {

        // Initialize ErrorHandler with default error handler
        if ($this->useErrorHandler) {
            ErrorHandler::getInstance()->register();
        }

        $this->getHttpRequest()->setTrustedProxies($this->trustedProxies);

        // Get the URL parameters
        $requestMethod = $this->getHttpRequest()->server('REQUEST_METHOD');
        $httpMethod = is_array($requestMethod) ? 'GET' : (string)$requestMethod;

        $requestUri = $this->getHttpRequest()->server('REQUEST_URI');
        $requestUriStr = is_array($requestUri) ? '/' : (string)$requestUri;
        $uri = parse_url($requestUriStr, PHP_URL_PATH) ?: '/';
        $query = parse_url($requestUriStr, PHP_URL_QUERY);
        $queryStr = [];
        if (!empty($query)) {
            parse_str($query, $queryStr);
        }

        // Generic Dispatcher for RestServer
        $dispatcher = $routeDefinition->getDispatcher();
        $routeInfo = $dispatcher->dispatch($httpMethod, $uri);
        $this->getHttpRequest()->setRouteMetadata($routeInfo[1] ?? []);
        $this->getHttpRequest()->addAttributes(array_merge($routeInfo[2] ?? [], $queryStr));

        // Get OutputProcessor
        $outputProcessor = $this->initializeProcessor(
            $this->getHttpRequest()->getRouteMetadata(RouteList::META_OUTPUT_PROCESSOR),
            $this->getHttpRequest()->getRouteMetadata(RouteList::META_OUTPUT_PROCESSOR_STRICT) ?? false,
        );
        
        // Process Before Middleware
        $middlewareResult = MiddlewareManagement::processBefore(
            $this->beforeMiddlewareList,
            $routeInfo[0],
            $this->getHttpResponse(),
            $this->getHttpRequest()
        );
        
        if ($middlewareResult != MiddlewareResult::Continue) {
            $outputProcessor->processResponse($this->getHttpResponse());
            return true;
        }

        // Processing
        switch ($routeInfo[0] ?? Dispatcher::NOT_FOUND) {
            case Dispatcher::NOT_FOUND: // 0
                throw new Error404Exception("Route '$uri' not found");

            case Dispatcher::METHOD_NOT_ALLOWED: // 2
                throw new Error405Exception('Method not allowed');

            case Dispatcher::FOUND:  // 1
                // ... 200 Process:
                // Execute the request
                $this->executeRequest($outputProcessor, $this->getHttpRequest()->getRouteMetadata(RouteList::META_CLASS));

                break;

            default:
                throw new Error520Exception('Unknown');
        }

        return true;
    }

    /**
     * Initialize the OutputProcessor
     * @param array|string|null $class
     * @param bool $strict
     * @return mixed
     * @throws Error422Exception
     * @throws OperationIdInvalidException
     */
    protected function initializeProcessor(array|string|null $class = null, bool $strict = false): OutputProcessorInterface
    {
        $outputProcessor = BaseOutputProcessor::factory($class, $this->getHttpRequest());
        if (empty($outputProcessor) && !$strict) {
            $outputProcessor = BaseOutputProcessor::factory($this->defaultOutputProcessor, $this->getHttpRequest());
        }
        if (empty($outputProcessor)) {
            throw new Error406Exception('Accept content not allowed');
        }
        $outputProcessor->setWriter($this->writer);
        $outputProcessor->writeContentType();

        ErrorHandler::getInstance()->setOutputProcessor(
            $outputProcessor,
            $this->getHttpResponse(),
            $this->getHttpRequest(),
            $this->detailedErrorHandler
        );

        return $outputProcessor;
    }

    /**
     * Undocumented function
     *
     * @return HttpRequest
     */
    protected function getHttpRequest(): HttpRequest
    {
        if (is_null($this->httpRequest)) {
            $this->httpRequest = new HttpRequest($_GET, $_POST, $_SERVER, $_SESSION ?? [], $_COOKIE);
        }

        return $this->httpRequest;
    }

    /**
     * Undocumented function
     *
     * @return HttpResponse
     */
    protected function getHttpResponse(): HttpResponse
    {
        if (is_null($this->httpResponse)) {
            $this->httpResponse = new HttpResponse();
        }

        return $this->httpResponse;
    }

    /**
     * @param OutputProcessorInterface $outputProcessor
     * @param $classDefinition
     * @throws Exception
     */
    protected function executeRequest(
        OutputProcessorInterface $outputProcessor,
        $classDefinition
    ): void
    {
        $className = null;
        $methodName = null;
        $exception = null;
        try {
            if ($classDefinition instanceof Closure) {
                // Process Closure
                $className = 'Closure';
                $methodName = $this->getHttpRequest()->getRequestPath() ?? '/';
                $classDefinition($this->getHttpResponse(), $this->getHttpRequest());
            } else {
                // Process Class::Method()
                $className = $classDefinition[0];
                $methodName = $classDefinition[1];
                if (!class_exists($className)) {
                    throw new ClassNotFoundException("Class '$className' defined in the route is not found");
                }
                $instance = $this->instantiateController($className);
                if (!method_exists($instance, $methodName)) {
                    throw new InvalidClassException("There is no method '$className::$methodName''");
                }
                AttributeParse::processAttribute(BeforeRouteInterface::class, $instance, $methodName, $this->getHttpResponse(), $this->getHttpRequest());
                $instance->$methodName($this->getHttpResponse(), $this->getHttpRequest());
                AttributeParse::processAttribute(AfterRouteInterface::class, $instance, $methodName, $this->getHttpResponse(), $this->getHttpRequest());
            }
        } catch (Exception $ex) {
            $exception = $ex;
        } finally {
            MiddlewareManagement::processAfter(
                $this->afterMiddlewareList,
                $this->getHttpResponse(),
                $this->getHttpRequest(),
                $className,
                $methodName,
                $exception
            );

            if ($exception !== null) {
                throw $exception;
            }
        }

        $headers = $this->getHttpResponse()->getHeaders();
        $expectedOutput = (array)($headers["content-type"] ?? $outputProcessor->getContentType());
        if ($expectedOutput[0] !== $outputProcessor->getContentType()) {
            $outputProcessor = $this->initializeProcessor($expectedOutput[0]);
        }

        $outputProcessor->processResponse($this->getHttpResponse());
    }

    /**
     * Handle the ROUTE (see web/app-dist.php)
     *
     * @param RouteListInterface $routeDefinition
     * @param bool $outputBuffer
     * @param bool $session
     * @return bool
     * @throws Error404Exception
     * @throws Error405Exception
     * @throws Error422Exception
     * @throws Error520Exception
     * @throws OperationIdInvalidException
     */
    #[Override]
    public function handle(RouteListInterface $routeDefinition, bool $outputBuffer = true, bool $session = false): bool
    {
        if ($outputBuffer) {
            ob_start();
        }
        if ($session) {
            session_start();
        }

        // One Server can handle many requests (a DI singleton in a persistent worker): the
        // response, and the request once handled, belong to this request only
        $this->httpResponse = null;
        try {
            return $this->process($routeDefinition);
        } finally {
            $this->httpRequest = null;
        }
    }

    #[Override]
    public function withErrorHandlerDisabled(): static
    {
        $this->useErrorHandler = false;
        return $this;
    }

    #[Override]
    public function withDetailedErrorHandler(): static
    {
        $this->detailedErrorHandler = true;
        return $this;
    }

    #[Override]
    public function withMiddleware(AfterMiddlewareInterface|BeforeMiddlewareInterface $middleware, ?string $routePattern = null): static
    {
        $item = [
            'middleware' => $middleware,
            'routePattern' => $routePattern
        ];

        if ($middleware instanceof BeforeMiddlewareInterface) {
            $this->beforeMiddlewareList[] = $item;
        }
        if ($middleware instanceof AfterMiddlewareInterface) {
            $this->afterMiddlewareList[] = $item;
        }

        return $this;
    }

    #[Override]
    public function withDefaultOutputProcessor(string $processor): static
    {
        if (!is_subclass_of($processor, BaseOutputProcessor::class)) {
            throw new InvalidArgumentException("Needs to be a class of " . BaseOutputProcessor::class);
        }

        $this->defaultOutputProcessor = $processor;

        return $this;
    }

    public function withWriter(WriterInterface $writer): static
    {
        $this->writer = $writer;
        return $this;
    }

    /**
     * Handle this PSR-7 request instead of the one PHP's globals describe: for a PSR-7
     * runtime, or a persistent worker where php://input is not the request body.
     * See Psr7RequestAdapter::toHttpRequest() for what is converted.
     */
    public function withRequestObject(ServerRequestInterface $request): static
    {
        $this->httpRequest = Psr7RequestAdapter::toHttpRequest($request);
        return $this;
    }

    /**
     * The proxies in front of the application (load balancer, reverse proxy, CDN): for a request whose
     * connection comes from one of them, HttpRequest::getRequestIp() reads the client's address from
     * their forwarding header. Without them it returns REMOTE_ADDR, as any client can send the header.
     *
     * @param string[] $proxies IPv4 or IPv6 addresses or CIDR ranges, e.g. ['10.0.0.0/8', '172.16.0.0/12']
     * @param string $header TrustedProxies::X_FORWARDED_FOR (default) or TrustedProxies::FORWARDED (RFC 7239)
     * @throws InvalidArgumentException for an entry that is not an address or a range, or another header
     */
    public function withTrustedProxies(array $proxies, string $header = TrustedProxies::X_FORWARDED_FOR): static
    {
        $this->trustedProxies = new TrustedProxies($proxies, $header);
        return $this;
    }

    /**
     * Resolve route controllers from a PSR-11 container instead of instantiating them
     * with `new`, so a controller can declare its dependencies in its constructor.
     *
     * Strict by default: once a container is set, a controller missing from it raises
     * ControllerNotRegisteredException rather than being quietly built with no
     * dependencies. Set $allowUnregistered while migrating an existing application, then
     * remove it — the strict default is what protects new code.
     *
     * @param ContainerInterface $container
     * @param bool $allowUnregistered Fall back to `new $className()` for controllers the
     *                                container does not know about.
     * @return static
     */
    public function withContainer(ContainerInterface $container, bool $allowUnregistered = false): static
    {
        $this->container = $container;
        $this->allowUnregisteredControllers = $allowUnregistered;
        return $this;
    }

    /**
     * @param string $className
     * @return object
     * @throws ContainerExceptionInterface
     * @throws ControllerNotRegisteredException
     * @throws InvalidClassException
     * @throws NotFoundExceptionInterface
     */
    protected function instantiateController(string $className): object
    {
        if ($this->container === null) {
            return new $className();
        }

        if ($this->container->has($className)) {
            $instance = $this->container->get($className);

            // A binding can return anything. Without this check the mismatch surfaces
            // as a confusing "no method" error further down instead of the real cause.
            if (!$instance instanceof $className) {
                throw new InvalidClassException(
                    "The container returned " . get_debug_type($instance) . " for '$className'"
                );
            }

            return $instance;
        }

        if ($this->allowUnregisteredControllers) {
            return new $className();
        }

        throw new ControllerNotRegisteredException(
            "Controller '$className' is not registered in the container. Register it, "
            . "or pass allowUnregistered: true to withContainer()."
        );
    }
}
