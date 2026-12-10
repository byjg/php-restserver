<?php

namespace ByJG\RestServer\Attributes;

use Attribute;
use ByJG\RestServer\Exception\Error401Exception;
use ByJG\RestServer\Exception\Error403Exception;
use ByJG\RestServer\HttpRequest;
use ByJG\RestServer\HttpResponse;
use ByJG\RestServer\Middleware\JwtMiddleware;
use Override;

#[Attribute(Attribute::TARGET_METHOD)]
class RequireRole implements BeforeRouteInterface
{
    protected string $role;
    protected string $roleParam;
    protected ?string $roleKey;

    /**
     * The defaults read the role from a token made by JwtWrapper::createJwtData(['role' => ...]): JwtMiddleware
     * sets each claim as the attribute 'jwt.<claim>', and createJwtData() puts the payload under the 'data' claim.
     *
     * @param string $role The required role value
     * @param string $roleParam The request attribute where the role is stored (default: 'jwt.data')
     * @param string|null $roleKey The key to read when that attribute is an array or object (default: 'role', to get
     *                             $data['role']); ignored when the attribute is a plain value
     */
    public function __construct(string $role, string $roleParam = 'jwt.data', ?string $roleKey = 'role')
    {
        $this->role = $role;
        $this->roleParam = $roleParam;
        $this->roleKey = $roleKey;
    }

    /**
     * @throws Error401Exception
     * @throws Error403Exception
     */
    #[Override]
    public function processBefore(HttpResponse $response, HttpRequest $request): void
    {
        // First check if authenticated
        if ($request->attribute(JwtMiddleware::JWT_PARAM_PARSE_STATUS) !== JwtMiddleware::JWT_SUCCESS) {
            $message = $request->attribute(JwtMiddleware::JWT_PARAM_PARSE_MESSAGE) ?? 'Authentication required';
            throw new Error401Exception($message);
        }

        // Then check the role
        $userRole = $request->attribute($this->roleParam);

        // If roleKey is specified and data is an array, extract the value from the array
        if (!empty($userRole) && $this->roleKey !== null) {
            if (is_array($userRole)) {
                $userRole = $userRole[$this->roleKey] ?? null;
            } elseif (is_object($userRole)) {
                $userRole = $userRole->{$this->roleKey} ?? null;
            }
        }

        if (empty($userRole) || $userRole !== $this->role) {
            throw new Error403Exception('Insufficient privileges');
        }
    }
}
