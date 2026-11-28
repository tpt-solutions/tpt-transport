<?php
namespace TPT\Core;

/**
 * Request Helper Class
 * Handles HTTP request data parsing
 */
class Request
{
    private $method;
    private $uri;
    private $headers;
    private $body;
    private $query;
    private $files;
    private $validationErrors = [];

    public function __construct($method, $uri)
    {
        $this->method = $method;
        $this->uri = $uri;
        $this->headers = $this->getHeaders();
        $this->query = $_GET;
        $this->files = $_FILES;

        // Parse request body based on content type
        $this->body = $this->parseBody();
    }

    /**
     * Get HTTP method
     */
    public function getMethod()
    {
        return $this->method;
    }

    /**
     * Get request URI
     */
    public function getUri()
    {
        return $this->uri;
    }

    /**
     * Get request headers
     */
    public function getHeaders()
    {
        if ($this->headers === null) {
            $this->headers = [];
            foreach ($_SERVER as $key => $value) {
                if (strpos($key, 'HTTP_') === 0) {
                    $header = str_replace(' ', '-', ucwords(str_replace('_', ' ', strtolower(substr($key, 5)))));
                    $this->headers[$header] = $value;
                }
            }

            // Special cases
            if (isset($_SERVER['CONTENT_TYPE'])) {
                $this->headers['Content-Type'] = $_SERVER['CONTENT_TYPE'];
            }
            if (isset($_SERVER['CONTENT_LENGTH'])) {
                $this->headers['Content-Length'] = $_SERVER['CONTENT_LENGTH'];
            }
        }

        return $this->headers;
    }

    /**
     * Get specific header
     */
    public function getHeader($name)
    {
        $headers = $this->getHeaders();
        return $headers[$name] ?? null;
    }

    /**
     * Get authorization header
     */
    public function getAuthorization()
    {
        return $this->getHeader('Authorization');
    }

    /**
     * Get Bearer token
     */
    public function getBearerToken()
    {
        $auth = $this->getAuthorization();
        if ($auth && strpos($auth, 'Bearer ') === 0) {
            return substr($auth, 7);
        }
        return null;
    }

    /**
     * Get request body
     */
    public function getBody()
    {
        return $this->body;
    }

    /**
     * Get query parameters
     */
    public function getQuery()
    {
        return $this->query;
    }

    /**
     * Get specific query parameter
     */
    public function getQueryParam($key, $default = null)
    {
        return $this->query[$key] ?? $default;
    }

    /**
     * Get uploaded files
     */
    public function getFiles()
    {
        return $this->files;
    }

    /**
     * Get specific input value
     */
    public function input($key, $default = null)
    {
        if (is_array($this->body)) {
            return $this->body[$key] ?? $default;
        }
        return $default;
    }

    /**
     * Get all input data
     */
    public function all()
    {
        return is_array($this->body) ? $this->body : [];
    }

    /**
     * Check if request has specific input
     */
    public function has($key)
    {
        return is_array($this->body) && isset($this->body[$key]);
    }

    /**
     * Get only specified keys from input
     */
    public function only($keys)
    {
        if (!is_array($this->body)) {
            return [];
        }

        $result = [];
        foreach ($keys as $key) {
            if (isset($this->body[$key])) {
                $result[$key] = $this->body[$key];
            }
        }
        return $result;
    }

    /**
     * Get all input except specified keys
     */
    public function except($keys)
    {
        if (!is_array($this->body)) {
            return [];
        }

        $result = $this->body;
        foreach ($keys as $key) {
            unset($result[$key]);
        }
        return $result;
    }

    /**
     * Parse request body based on content type
     */
    private function parseBody()
    {
        $contentType = $this->getHeader('Content-Type') ?? '';

        if ($this->method === 'GET') {
            return [];
        }

        if (strpos($contentType, 'application/json') !== false) {
            $input = file_get_contents('php://input');
            return json_decode($input, true) ?? [];
        }

        if (strpos($contentType, 'application/x-www-form-urlencoded') !== false) {
            return $_POST;
        }

        if (strpos($contentType, 'multipart/form-data') !== false) {
            return $_POST;
        }

        // Default to raw input
        return file_get_contents('php://input');
    }

    /**
     * Validate request data
     */
    public function validate($rules)
    {
        $validator = new Validator();
        $valid = $validator->validate($this->all(), $rules);
        $this->validationErrors = $valid ? [] : $validator->getErrors();
        return $valid;
    }

    /**
     * Validation errors from the last validate() call
     */
    public function errors()
    {
        return $this->validationErrors;
    }

    /**
     * All cookies sent with the request
     */
    public function getCookieParams()
    {
        return $_COOKIE ?? [];
    }

    /**
     * One cookie value, or $default when it is not set
     */
    public function getCookie($name, $default = null)
    {
        return $this->getCookieParams()[$name] ?? $default;
    }
}
?>
