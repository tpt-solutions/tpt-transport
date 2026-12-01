<?php
namespace TPT\Core;

/**
 * Input Sanitization System
 * Advanced sanitization for various data types and contexts
 */
class InputSanitizer
{
    private $logger;

    // Dangerous HTML tags and attributes
    private $dangerousTags = [
        'script', 'iframe', 'object', 'embed', 'form', 'input', 'button', 'select', 'textarea',
        'applet', 'base', 'basefont', 'bgsound', 'blink', 'body', 'col', 'colgroup', 'comment',
        'embed', 'frame', 'frameset', 'head', 'html', 'ilayer', 'layer', 'link', 'meta',
        'name', 'noscript', 'optgroup', 'option', 'param', 'plaintext', 'script', 'style',
        'title', 'xml', 'javascript', 'vbscript', 'expression', 'mocha', 'livescript'
    ];

    private $dangerousAttributes = [
        'onabort', 'onactivate', 'onafterprint', 'onafterupdate', 'onbeforeactivate',
        'onbeforecopy', 'onbeforecut', 'onbeforedeactivate', 'onbeforeeditfocus',
        'onbeforepaste', 'onbeforeprint', 'onbeforeunload', 'onbeforeupdate',
        'onblur', 'onbounce', 'oncellchange', 'onchange', 'onclick', 'oncontextmenu',
        'oncontrolselect', 'oncopy', 'oncut', 'ondataavailable', 'ondatasetchanged',
        'ondatasetcomplete', 'ondblclick', 'ondeactivate', 'ondrag', 'ondragend',
        'ondragenter', 'ondragleave', 'ondragover', 'ondragstart', 'ondrop',
        'onerror', 'onerrorupdate', 'onfilterchange', 'onfinish', 'onfocus',
        'onfocusin', 'onfocusout', 'onhelp', 'onkeydown', 'onkeypress', 'onkeyup',
        'onlayoutcomplete', 'onload', 'onlosecapture', 'onmousedown', 'onmouseenter',
        'onmouseleave', 'onmousemove', 'onmouseout', 'onmouseover', 'onmouseup',
        'onmousewheel', 'onmove', 'onmoveend', 'onmovestart', 'onpaste',
        'onpropertychange', 'onreadystatechange', 'onreset', 'onresize',
        'onresizeend', 'onresizestart', 'onrowenter', 'onrowexit', 'onrowsdelete',
        'onrowsinserted', 'onscroll', 'onselect', 'onselectionchange', 'onselectstart',
        'onstart', 'onstop', 'onsubmit', 'onunload', 'javascript', 'vbscript',
        'expression', 'mocha', 'livescript'
    ];

    public function __construct()
    {
        $this->logger = new Logger();
    }

    /**
     * Sanitize input based on type and context
     */
    public function sanitize($value, $type = 'string', $context = [])
    {
        if ($value === null || $value === '') {
            return $value;
        }

        switch ($type) {
            case 'string':
                return $this->sanitizeString($value, $context);

            case 'email':
                return $this->sanitizeEmail($value);

            case 'url':
                return $this->sanitizeUrl($value);

            case 'html':
                return $this->sanitizeHtml($value, $context);

            case 'json':
                return $this->sanitizeJson($value);

            case 'filename':
                return $this->sanitizeFilename($value);

            case 'path':
                return $this->sanitizePath($value);

            case 'sql':
                return $this->sanitizeForSQL($value);

            case 'numeric':
                return $this->sanitizeNumeric($value);

            case 'integer':
                return $this->sanitizeInteger($value);

            case 'boolean':
                return $this->sanitizeBoolean($value);

            case 'date':
                return $this->sanitizeDate($value);

            case 'phone':
                return $this->sanitizePhone($value);

            case 'credit_card':
                return $this->sanitizeCreditCard($value);

            case 'coordinates':
                return $this->sanitizeCoordinates($value);

            default:
                return $this->sanitizeString($value, $context);
        }
    }

    /**
     * Sanitize string input
     */
    public function sanitizeString($value, $context = [])
    {
        if (!is_string($value)) {
            return $value;
        }

        // Convert to string if needed
        $value = (string) $value;

        // Remove null bytes and control characters
        $value = $this->removeControlCharacters($value);

        // Remove zero-width characters
        $value = $this->removeZeroWidthChars($value);

        // Normalize unicode characters
        $value = $this->normalizeUnicode($value);

        // Remove or encode dangerous characters based on context
        if (isset($context['allow_html']) && $context['allow_html']) {
            // Allow some HTML but sanitize it
            $value = $this->sanitizeHtml($value, $context);
        } else {
            // Strip all HTML and encode special characters
            $value = $this->stripHtml($value);
        }

        // Trim whitespace
        $value = trim($value);

        // Limit length if specified
        if (isset($context['max_length'])) {
            $value = substr($value, 0, $context['max_length']);
        }

        return $value;
    }

    /**
     * Sanitize email address
     */
    public function sanitizeEmail($value)
    {
        if (!is_string($value)) {
            return $value;
        }

        // Use PHP's built-in email sanitizer
        $value = filter_var($value, FILTER_SANITIZE_EMAIL);

        // Additional custom sanitization
        $value = $this->removeControlCharacters($value);
        $value = trim($value);

        // Convert to lowercase for consistency
        $value = strtolower($value);

        return $value;
    }

    /**
     * Sanitize URL
     */
    public function sanitizeUrl($value)
    {
        if (!is_string($value)) {
            return $value;
        }

        // Use PHP's built-in URL sanitizer
        $value = filter_var($value, FILTER_SANITIZE_URL);

        // Additional custom sanitization
        $value = $this->removeControlCharacters($value);
        $value = trim($value);

        // Remove javascript: and data: schemes
        $value = preg_replace('/^(javascript|data|vbscript):/i', '', $value);

        return $value;
    }

    /**
     * Sanitize HTML content
     */
    public function sanitizeHtml($value, $context = [])
    {
        if (!is_string($value)) {
            return $value;
        }

        // Remove dangerous tags
        $value = $this->removeDangerousTags($value);

        // Remove dangerous attributes
        $value = $this->removeDangerousAttributes($value);

        // Remove javascript and event handlers
        $value = $this->removeJavaScript($value);

        // Remove data URLs that might contain scripts
        $value = $this->removeDataUrls($value);

        // Use HTMLPurifier if available, otherwise basic strip_tags
        if (class_exists('HTMLPurifier')) {
            $config = \HTMLPurifier_Config::createDefault();
            $config->set('HTML.Allowed', 'p,br,strong,em,u,h1,h2,h3,h4,h5,h6,ul,ol,li,a[href],img[src|alt]');
            $config->set('URI.Base', null);
            $config->set('URI.MakeAbsolute', false);

            $purifier = new \HTMLPurifier($config);
            $value = $purifier->purify($value);
        } else {
            // Fallback to basic sanitization
            $allowedTags = isset($context['allowed_tags']) ? $context['allowed_tags'] : '<p><br><strong><em><u><a><img>';
            $value = strip_tags($value, $allowedTags);
        }

        return $value;
    }

    /**
     * Sanitize JSON input
     */
    public function sanitizeJson($value)
    {
        if (!is_string($value)) {
            return $value;
        }

        // Remove control characters that could break JSON parsing
        $value = $this->removeControlCharacters($value);

        // Try to decode and re-encode to ensure valid JSON
        $decoded = json_decode($value, true);
        if ($decoded !== null) {
            return json_encode($decoded);
        }

        // If not valid JSON, return sanitized string
        return $this->sanitizeString($value);
    }

    /**
     * Sanitize filename
     */
    public function sanitizeFilename($value)
    {
        if (!is_string($value)) {
            return $value;
        }

        // Remove path components
        $value = basename($value);

        // Remove dangerous characters
        $value = preg_replace('/[<>:"\/\\|?*\x00-\x1f]/', '', $value);

        // Remove dangerous extensions
        $dangerousExtensions = ['php', 'php3', 'php4', 'php5', 'phtml', 'exe', 'bat', 'cmd', 'com', 'scr', 'pif'];
        $extension = strtolower(pathinfo($value, PATHINFO_EXTENSION));

        if (in_array($extension, $dangerousExtensions)) {
            // Replace dangerous extension with .txt
            $value = preg_replace('/\.[^.]+$/', '.txt', $value);
        }

        // Ensure filename is not empty
        if (empty($value)) {
            $value = 'unnamed_file';
        }

        return $value;
    }

    /**
     * Sanitize file path
     */
    public function sanitizePath($value)
    {
        if (!is_string($value)) {
            return $value;
        }

        // Remove dangerous path components
        $value = str_replace(['../', '..\\', './', '.\\'], '', $value);

        // Remove null bytes
        $value = str_replace("\0", '', $value);

        // Convert backslashes to forward slashes for consistency
        $value = str_replace('\\', '/', $value);

        // Remove multiple consecutive slashes
        $value = preg_replace('#/+#', '/', $value);

        return $value;
    }

    /**
     * Sanitize for SQL queries (additional layer of protection)
     */
    public function sanitizeForSQL($value)
    {
        if (!is_string($value)) {
            return $value;
        }

        // Remove SQL comment markers
        $value = preg_replace('/(\-\-|\#)/', '', $value);

        // Remove dangerous SQL keywords (this is additional protection, not a substitute for prepared statements)
        $dangerousSql = ['union', 'select', 'insert', 'update', 'delete', 'drop', 'create', 'alter', 'exec', 'execute'];
        $value = preg_replace('/\b(' . implode('|', $dangerousSql) . ')\b/i', '', $value);

        return $value;
    }

    /**
     * Sanitize numeric input
     */
    public function sanitizeNumeric($value)
    {
        if (is_numeric($value)) {
            return (float) $value;
        }

        // Remove non-numeric characters except decimal point and minus sign
        $value = preg_replace('/[^0-9.-]/', '', (string) $value);

        // Ensure only one decimal point
        $parts = explode('.', $value);
        if (count($parts) > 2) {
            $value = $parts[0] . '.' . implode('', array_slice($parts, 1));
        }

        return (float) $value;
    }

    /**
     * Sanitize integer input
     */
    public function sanitizeInteger($value)
    {
        if (is_int($value)) {
            return $value;
        }

        // Remove non-numeric characters except minus sign
        $value = preg_replace('/[^0-9-]/', '', (string) $value);

        return (int) $value;
    }

    /**
     * Sanitize boolean input
     */
    public function sanitizeBoolean($value)
    {
        if (is_bool($value)) {
            return $value;
        }

        // Convert string representations to boolean
        $trueValues = ['true', '1', 'yes', 'on', 'enabled'];
        $falseValues = ['false', '0', 'no', 'off', 'disabled'];

        $stringValue = strtolower((string) $value);

        if (in_array($stringValue, $trueValues)) {
            return true;
        } elseif (in_array($stringValue, $falseValues)) {
            return false;
        }

        return (bool) $value;
    }

    /**
     * Sanitize date input
     */
    public function sanitizeDate($value)
    {
        if (!is_string($value)) {
            return $value;
        }

        // Remove dangerous characters
        $value = preg_replace('/[^0-9\-\/]/', '', $value);

        // Try to parse and reformat
        $timestamp = strtotime($value);
        if ($timestamp !== false) {
            return date('Y-m-d', $timestamp);
        }

        return $value;
    }

    /**
     * Sanitize phone number
     */
    public function sanitizePhone($value)
    {
        if (!is_string($value)) {
            return $value;
        }

        // Remove all non-numeric characters except + and spaces
        $value = preg_replace('/[^0-9+\s()\-]/', '', $value);

        // Remove extra spaces
        $value = preg_replace('/\s+/', ' ', trim($value));

        return $value;
    }

    /**
     * Sanitize credit card number (remove spaces and dashes)
     */
    public function sanitizeCreditCard($value)
    {
        if (!is_string($value)) {
            return $value;
        }

        // Remove spaces, dashes, and other non-numeric characters
        $value = preg_replace('/[^0-9]/', '', $value);

        // Only keep first 16 digits for security
        $value = substr($value, 0, 16);

        return $value;
    }

    /**
     * Sanitize coordinates
     */
    public function sanitizeCoordinates($value)
    {
        if (is_array($value) && isset($value['lat']) && isset($value['lng'])) {
            return [
                'lat' => $this->sanitizeNumeric($value['lat']),
                'lng' => $this->sanitizeNumeric($value['lng'])
            ];
        }

        if (is_string($value)) {
            // Try to parse as "lat,lng" format
            $parts = explode(',', $value);
            if (count($parts) === 2) {
                return [
                    'lat' => $this->sanitizeNumeric($parts[0]),
                    'lng' => $this->sanitizeNumeric($parts[1])
                ];
            }
        }

        return $value;
    }

    /**
     * Remove control characters
     */
    private function removeControlCharacters($value)
    {
        // Remove null bytes
        $value = str_replace("\0", '', $value);

        // Remove other control characters except newlines and tabs
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);

        return $value;
    }

    /**
     * Remove zero-width characters
     */
    private function removeZeroWidthChars($value)
    {
        // PCRE syntax (\x{...}), not PHP's \u escapes: single-quoted '\u200B' reaches the
        // regex as a literal backslash-u, which fails to compile and made preg_replace return null.
        $zeroWidthChars = [
            '\x{200B}', '\x{200C}', '\x{200D}', '\x{200E}', '\x{200F}',
            '\x{202A}', '\x{202B}', '\x{202C}', '\x{202D}', '\x{202E}',
            '\x{FEFF}'
        ];

        return preg_replace('/[' . implode('', $zeroWidthChars) . ']/u', '', $value);
    }

    /**
     * Normalize unicode characters
     */
    private function normalizeUnicode($value)
    {
        if (function_exists('normalizer_normalize')) {
            $value = normalizer_normalize($value, \Normalizer::FORM_C);
        }

        return $value;
    }

    /**
     * Strip HTML tags
     */
    private function stripHtml($value)
    {
        return strip_tags($value);
    }

    /**
     * Remove dangerous HTML tags
     */
    private function removeDangerousTags($value)
    {
        foreach ($this->dangerousTags as $tag) {
            $value = preg_replace('/<\/?' . preg_quote($tag, '/') . '[^>]*>/i', '', $value);
        }

        return $value;
    }

    /**
     * Remove dangerous HTML attributes
     */
    private function removeDangerousAttributes($value)
    {
        foreach ($this->dangerousAttributes as $attr) {
            $value = preg_replace('/\s+' . preg_quote($attr, '/') . '\s*=\s*["\'][^"\']*["\']/i', '', $value);
        }

        return $value;
    }

    /**
     * Remove JavaScript and event handlers
     */
    private function removeJavaScript($value)
    {
        // Remove javascript: and vbscript: URLs
        $value = preg_replace('/(javascript|vbscript|data):/i', '', $value);

        // Remove event handlers
        $value = preg_replace('/\son\w+\s*=\s*["\'][^"\']*["\']/i', '', $value);

        // Remove script tags
        $value = preg_replace('/<script[^>]*>.*?<\/script>/is', '', $value);

        return $value;
    }

    /**
     * Remove data URLs that might contain scripts
     */
    private function removeDataUrls($value)
    {
        // Remove data: URLs that might contain scripts
        $value = preg_replace('/data:\s*text\/html/i', 'data:text/plain', $value);

        return $value;
    }

    /**
     * Sanitize array recursively
     */
    public function sanitizeArray($data, $rules = [], $context = [])
    {
        $sanitized = [];

        foreach ($data as $key => $value) {
            $rule = $rules[$key] ?? 'string';

            if (is_array($value)) {
                $sanitized[$key] = $this->sanitizeArray($value, $rules, $context);
            } else {
                $sanitized[$key] = $this->sanitize($value, $rule, $context);
            }
        }

        return $sanitized;
    }

    /**
     * Get sanitization statistics
     */
    public function getStats()
    {
        // This could track sanitization statistics
        return [
            'sanitizations_performed' => 0,
            'dangerous_content_removed' => 0,
            'validation_failures' => 0
        ];
    }
}
