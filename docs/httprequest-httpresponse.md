---
sidebar_position: 7
sidebar_label: HttpRequest and HttpResponse
---

# Processing the Request and Response

You need to implement a method, function or clousure with two parameters - Response and Request - in that order.

## The HttpRequest and HttpResponse object

The HttpRequest and the HttpResponse will always be passed to the function will process the request

The HttpRequest have all information about the request, and the HttpResponse will be used to send back
informations to the requester.

## HttpRequest

| Method                             | Description                                                                 |
|------------------------------------|-----------------------------------------------------------------------------|
| query($var, $default)              | Get a value from the query string ($_GET) or all values if $var is null     |
| body($var, $default)               | Get a value from the request body ($_POST) or all values if $var is null    |
| server($var, $default)             | Get a value from $_SERVER or all values if $var is null                     |
| session($var, $default)            | Get a value from the session ($_SESSION) or all values if $var is null      |
| cookie($var, $default)             | Get a value from the cookies ($_COOKIE) or all values if $var is null       |
| header($name, $default)            | Get a request header, in any case, or all headers (lowercase names) if $name is null |
| input($var, $default)              | Get a value from any source (query, body, server, session, cookie merged)   |
| attribute($var, $default)          | Get a value from the attribute bag: route placeholders, query string values and values injected by middleware |
| payload()                          | Get the raw request body (php://input, or the body of a PSR-7 request)      |
| getRequestIp()                     | Get the client IP address: REMOTE_ADDR, or behind trusted proxies the address they forwarded (see below) |
| getUserAgent()                     | Get the user agent                                                          |
| getServerName()                    | Get the server name                                                         |
| getRequestServer($port, $protocol) | Get the server name, optionally with port and/or protocol                   |
| getHeader($header)                 | **Deprecated**, removed in 8.0: use header()                                |
| getRequestPath()                   | Get the request path                                                        |
| uploadedFiles()                    | Return an instance of the UploadedFiles class                               |
| addAttributes($array)              | Bulk-add values to the attribute bag (middleware/framework use)             |
| routeMethod()                      | Get the HTTP method used for the current route                              |
| getRouteMetadata($key)             | Get route metadata by key or all metadata if no key is provided             |
| setRouteMetadata($routeMetadata)   | Set route metadata                                                          |

### Typed getters

Each source also has typed variants that always return `?string` or `?array`:

| Method                          | Source                                           |
|---------------------------------|--------------------------------------------------|
| queryString($key, $default)     | $_GET                                            |
| queryArray($key, $default)      | $_GET                                            |
| bodyString($key, $default)      | $_POST                                           |
| bodyArray($key, $default)       | $_POST                                           |
| serverString($key, $default)    | $_SERVER                                         |
| cookieString($key, $default)    | $_COOKIE                                         |
| headerString($name, $default)   | request headers                                  |
| sessionString($key, $default)   | $_SESSION                                        |
| attributeString($key, $default) | attribute bag (route params, query string + middleware values) |
| inputString($key, $default)     | any source                                       |

Example:

```php
function ($response, $request) {

    // Get a value from the query string
    // http://localhost/?myvar=123
    $request->query('myvar');

    // Typed variant — guaranteed string or null
    $myvar = $request->queryString('myvar');

    // Get a value from the POST body
    // <form method="post"><input type="text" name="myvar" value="123" /></form>
    $request->body('myvar');

    // Get a value from $_SERVER (eg. HTTP_REFERER)
    $request->server('HTTP_REFERER');

    // Get the raw request body
    // {"myvar": 123}
    $json = json_decode($request->payload());

    // Get a URL route placeholder (Route: /user/{id} -> URL: /user/123)
    $userId = $request->attributeString('id');

    // Get a middleware-injected attribute value
    $jwtSub = $request->attributeString('jwt.sub');

    // Get information about the request
    $ip = $request->getRequestIp();
    $server = $request->getRequestServer();
    $userAgent = $request->getUserAgent();

    // Get uploaded files
    $files = $request->uploadedFiles();
    $tmpFile = $files->getUploadedFile('myfile');
}
```

### The client IP behind a proxy

`getRequestIp()` returns `REMOTE_ADDR`, the address of the connection. Behind a load balancer, a
reverse proxy or a CDN, that is the proxy: the client's address is in the header the proxy adds,
`X-Forwarded-For`. Any client can send that header too, so it is read only when the connection comes
from a proxy you trust. Name your proxies on the `Server`:

```php
$server = (new Server())
    ->withTrustedProxies(['10.0.0.0/8', '172.16.0.0/12']);   // IPv4 or IPv6 addresses or CIDR ranges
```

For a request from one of them, the header is read from the right, as each proxy appends the address it
received the request from, and the first address that is not a trusted proxy is the client. What a client
wrote in the header itself, on the left, is not believed:

```text
REMOTE_ADDR: 10.0.0.1                             (the proxy, trusted)
X-Forwarded-For: 1.2.3.4, 198.51.100.20           (1.2.3.4 was sent by the client)
getRequestIp(): 198.51.100.20
```

For proxies that write the standard `Forwarded` header (RFC 7239) instead, pass
`TrustedProxies::FORWARDED` as the second argument. Only the header you name is read: a client could send
the other one, and no proxy would correct it. Other headers (`Client-IP`, `CF-Connecting-IP`, ...) are
never read; behind Cloudflare, trust its ranges and read `X-Forwarded-For`.

## HttpResponse

| Method                                            | Description                                             |
|---------------------------------------------------|---------------------------------------------------------|
| setSession($var, $value)                          | Set a value in the session;                             |
| removeSession($var)                               | Remove a value from the session;                        |
| addCookie($name, $value, $expire, $path, $domain) | Add a cookie;                                           |
| removeCookie($var)                                | Remove a value from the cookies;                        |
| getResponseBody()                                 | Returns the ResponseBody object;                        |
| write($object)                                    | See below;                                              |
| writeDebug($key, $value)                          | Add information to be displayed in case of error;       |
| emptyResponse()                                   | Empty all previously write responses;                   |
| addHeader($header, $value)                        | Add an header entry;                                    |
| getHeaders()                                      | Get all headers that have been set;                     |
| setResponseCode($code, $description = "")         | Set the HTTP response code (eg. 200, 401, etc);         |
| getResponseCode()                                 | Get the current HTTP response code;                     |
| getResponseCodeDescription()                      | Get the response reason phrase (eg. "OK", "Not Found"); |

### Output your data

To output your data you *have to* use the `$response->write($object)`.
The write method supports you output a object, stdclass, array or string. The Handler object will
parse the output and setup in the proper format.

Example:

```php
function ($response, $request) {
    $response->getResponseBody()->serializeAs(OutputMode::SingleObject);

    $myDto = new MyDto();
    
    // The command bellow will convert the $myDto to an array
    // and output to browser according to the formatter
    $response->write($myDto);
}
```

### Chainning multiple outputs

Every `$response->write($object)` will be appended to the previous one as an array. 

For example:

```php
function ($response, $request) {
    // Default behavior is OutputMode::Automatic
    $response->write(['status' => 1]);
    $response->write(['result' => 'ok']);
}
```

Will produce the following output:

```json
[
    {"status": 1},
    {"result": "ok"}
]
```

### Chainning multiple outputs as a single object

We can change the behavior of the output to be a single object
using the method `getResponseBody()->serializeAs(OutputMode::SingleObject)`

```php
<?php

/**
 * @param \ByJG\RestServer\HttpResponse $response
 * @param \ByJG\RestServer\HttpRequest $request
 */
function ($response, $request) {
    $response->getResponseBody()->serializeAs(OutputMode::SingleObject);
    
    // Output an array
    $array = ["field" => "value"];
    $response->write($array);

    // Output a stdClass
    $obj = new \stdClass();
    $obj->MyField = [ "teste1" => "value1", "test2" => [ "3", "4"]];
    $obj->OtherField = "OK";
    $response->write($obj);

    // Model  
    // Can be an object :
    //    - with public properties 
    //    - with getters and setters
    //    - with mixed public properties and getters and setters
    // See more about object transformations in the project https://opensource.byjg.com/docs/php/serializer
    // For this example, assume that Model have two properties: prop1 and prop2
    $model = new Model('tests', 'another test');
    $response->write($model);
}
```

The keys of an array are merged into the object. An object is not merged: it is added under the next
numeric key. The result is:

```json
{
    "field":"value",
    "0":{
        "MyField":{
            "teste1":"value1",
            "test2":["3","4"]
        },
        "OtherField":"OK"
    },
    "1":{
        "prop1":"tests",
        "prop2":"another test"
    }
}
```

### Available output modes

The ResponseBody supports the following output modes:

| Enum Value               | Description                                             |
|--------------------------|---------------------------------------------------------|
| OutputMode::Automatic    | Auto-detect the best format based on inputs             |
| OutputMode::SingleObject | Merge the arrays written into a single object           |
| OutputMode::ObjectList   | Always return the outputs as a list of objects          |
| OutputMode::Plain        | Return the outputs as a plain string (no serialization) |

