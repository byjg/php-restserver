---
sidebar_position: 12
sidebar_label: JWT Authentication
---
# Jwt Middleware

> **Note:** For general middleware usage patterns, see [Middleware](middleware.md).

The JWT Middleware is a middleware that will validate the JWT token in the Authorization header.
If the token is valid, it adds each claim of the decoded token to the request as a `jwt.<claim>` attribute.

## Usage

### Define the JwtKey

```php
<?php

use ByJG\JwtWrapper\JwtHashHmacSecret;
use ByJG\JwtWrapper\JwtWrapper;
use ByJG\RestServer\Middleware\JwtMiddleware;

// HS512 by default: the key must be at least 64 bytes
$jwtKey = new JwtHashHmacSecret("a-secret-key-of-at-least-64-bytes-for-hs512-xxxxxxxxxxxxxxxxxxxxx", decode: false);
$jwtWrapper = new JwtWrapper("localhost", $jwtKey);
```

### Create the JwtMiddleware

```php
$jwtMiddleware = new JwtMiddleware($jwtWrapper);
```

### Getting the Parsed Token    

Once the page is processed, the middleware adds the decoded claims to the request as `jwt.<claim>` attributes.

#### Return if the token is valid or not

Valid values are:
- JwtMiddleware::JWT_SUCCESS
- JwtMiddleware::JWT_FAILED

A missing token, or one whose issuer does not match, does not stop the request: the status is set to `JWT_FAILED`
and the route still runs. Use the [`RequireAuthenticated` / `RequireRole` attributes](routes-using-php-attributes.md)
to block it. A token that fails to decode (bad signature, expired, malformed) throws `Error401Exception` instead.

```php
$request->attribute(JwtMiddleware::JWT_PARAM_PARSE_STATUS)
```

#### Return the reason why the token is invalid

```php
$request->attribute(JwtMiddleware::JWT_PARAM_PARSE_MESSAGE)
```

#### Return the decoded token

```php
// KEY is the key defined in the token
$request->attribute(JwtMiddleware::JWT_PARAM_PREFIX . "." . $KEY);
```

## Ignoring Paths

You can configure the JWT middleware to ignore specific paths, which allows public access to certain routes without
requiring JWT authentication:

```php
<?php
// Define paths to ignore (using regular expressions)
$ignorePaths = [
    '^/public/.*',   // Ignore all paths starting with /public/
    '/auth/login',   // Ignore the login endpoint
    '/docs/.*'       // Ignore documentation routes
];

// Create the middleware with ignore paths
$jwtMiddleware = new JwtMiddleware($jwtWrapper, $ignorePaths);
```

### How Path Ignoring Works

1. For each request, the middleware checks if the request path matches any pattern in the ignore list
2. If a match is found, the middleware skips token validation and allows the request to proceed
3. If no match is found, the middleware validates the JWT token as usual

### Path Pattern Format

The ignore paths use PHP's regular expression format:

- `^/api/public/.*` - All paths that start with `/api/public/`
- `/auth/login` - Any path that contains `/auth/login` (the patterns are not anchored; use `^/auth/login$` for an exact match)
- `.*\.(jpg|png|gif)$` - All paths that end with .jpg, .png or .gif

### Example Use Cases

- Public API documentation endpoints
- Authentication endpoints (login, register)
- Public resource endpoints
- Health check endpoints
- Static file serving
