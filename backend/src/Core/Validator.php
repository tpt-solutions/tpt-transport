<?php
namespace TPT\Core;

/**
 * Validation Class
 * Handles data validation with custom rules
 */
class Validator
{
    private $errors = [];
    private $customMessages = [];
    private $data = [];

    /**
     * Validate data against rules
     */
    public function validate($data, $rules, $customMessages = [])
    {
        $this->errors = [];
        $this->data = $data;
        $this->customMessages = $customMessages;

        foreach ($rules as $field => $ruleString) {
            $fieldRules = explode('|', $ruleString);

            // A field that is absent or empty is only checked for 'required'. Otherwise an
            // optional 'numeric' or 'in' rule fails for a field the caller never sent.
            $value = $this->getValue($field);
            $isEmpty = is_null($value) || $value === '';
            if ($isEmpty && !in_array('required', $fieldRules, true)) {
                continue;
            }

            foreach ($fieldRules as $rule) {
                $this->validateField($field, $rule);
            }
        }

        return empty($this->errors);
    }

    /**
     * Get validation errors
     */
    public function getErrors()
    {
        return $this->errors;
    }

    /**
     * Alias of getErrors(); used by callers and tests that expect errors()
     */
    public function errors()
    {
        return $this->getErrors();
    }

    /**
     * Get first error for field
     */
    public function getFirstError($field)
    {
        return $this->errors[$field][0] ?? null;
    }

    /**
     * Validate single field with rule
     */
    private function validateField($field, $rule)
    {
        $value = $this->getValue($field);

        // Parse rule and parameters
        $parts = explode(':', $rule);
        $ruleName = $parts[0];
        $parameters = isset($parts[1]) ? explode(',', $parts[1]) : [];

        $method = 'validate' . str_replace('_', '', ucfirst($ruleName));

        if (method_exists($this, $method)) {
            if (!$this->$method($value, $parameters, $field)) {
                $this->addError($field, $ruleName, $parameters);
            }
        }
    }

    /**
     * Get value from data array (supports dot notation)
     */
    private function getValue($field)
    {
        $keys = explode('.', $field);
        $value = $this->data;

        foreach ($keys as $key) {
            if (is_array($value) && isset($value[$key])) {
                $value = $value[$key];
            } else {
                return null;
            }
        }

        return $value;
    }

    /**
     * Add error to errors array
     */
    private function addError($field, $rule, $parameters)
    {
        if (!isset($this->errors[$field])) {
            $this->errors[$field] = [];
        }

        // 'field.rule' entries in $customMessages override the default text
        $custom = $this->customMessages["{$field}.{$rule}"] ?? null;
        $message = $custom ?? $this->getErrorMessage($field, $rule, $parameters);
        $this->errors[$field][] = $message;
    }

    /**
     * Get error message for rule
     */
    private function getErrorMessage($field, $rule, $parameters)
    {
        $messages = [
            'required' => 'The :field field is required',
            'email' => 'The :field field must be a valid email address',
            'min' => 'The :field field must be at least :param characters',
            'max' => 'The :field field must not exceed :param characters',
            'numeric' => 'The :field field must be a number',
            'integer' => 'The :field field must be an integer',
            'boolean' => 'The :field field must be true or false',
            'uuid' => 'The :field field must be a valid UUID',
            'namechars' => 'The :field field may only contain letters, spaces, apostrophes, hyphens and periods',
            'geojson_polygon' => 'The :field field must be a GeoJSON Polygon or MultiPolygon',
            'in' => 'The :field field must be one of: :param',
            'unique' => 'The :field field has already been taken',
            'exists' => 'The :field field does not exist',
        ];

        $message = $messages[$rule] ?? 'The :field field is invalid';

        // Replace placeholders
        $message = str_replace(':field', $field, $message);
        if (!empty($parameters)) {
            $message = str_replace(':param', implode(', ', $parameters), $message);
        }

        return $message;
    }

    // Validation rules

    private function validateRequired($value, $params, $field)
    {
        return !is_null($value) && $value !== '';
    }

    private function validateEmail($value, $params, $field)
    {
        return filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
    }

    private function validateMin($value, $params, $field)
    {
        if (!isset($params[0]) || !is_numeric($params[0])) return false;
        $min = (float) $params[0]; // not (int): "min:0.01" must not become 0

        if (is_string($value)) {
            return strlen($value) >= $min;
        }

        if (is_numeric($value)) {
            return $value >= $min;
        }

        return false;
    }

    private function validateMax($value, $params, $field)
    {
        if (!isset($params[0]) || !is_numeric($params[0])) return false;
        $max = (float) $params[0];

        if (is_string($value)) {
            return strlen($value) <= $max;
        }

        if (is_numeric($value)) {
            return $value <= $max;
        }

        return false;
    }

    private function validateNumeric($value, $params, $field)
    {
        return is_numeric($value);
    }

    private function validateInteger($value, $params, $field)
    {
        return filter_var($value, FILTER_VALIDATE_INT) !== false;
    }

    private function validateBoolean($value, $params, $field)
    {
        return is_bool($value) || in_array($value, [0, 1, '0', '1', 'true', 'false'], true);
    }

    /**
     * Personal names: an allowlist, not a blocklist. Letters (any script), combining marks,
     * spaces, apostrophes, hyphens and periods. Markup, shell and format-string characters are
     * rejected by construction. Accepts "O'Brien", "Anne-Marie", "José".
     */
    /**
     * GeoJSON Polygon or MultiPolygon, as an array or JSON text: enough to store as geometry
     * (the rings themselves are checked by PostGIS when the row is written)
     */
    private function validateGeojsonPolygon($value, $params, $field)
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        if (!is_array($value) || !in_array($value['type'] ?? null, ['Polygon', 'MultiPolygon'], true)) {
            return false;
        }
        return isset($value['coordinates']) && is_array($value['coordinates']) && count($value['coordinates']) > 0;
    }

    private function validateNamechars($value, $params, $field)
    {
        if (!is_string($value)) {
            return true;
        }
        return (bool) preg_match("/^[\\p{L}\\p{M} '.\\-]+$/u", $value);
    }

    private function validateUuid($value, $params, $field)
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value);
    }

    private function validateIn($value, $params, $field)
    {
        return in_array($value, $params, true);
    }

    /**
     * unique:table,column - passes when no row has this value in the column
     */
    private function validateUnique($value, $params, $field)
    {
        if (count($params) < 2) return false;

        return !$this->recordExists($params[0], $params[1], $value);
    }

    /**
     * exists:table,column - passes when a row has this value in the column
     */
    private function validateExists($value, $params, $field)
    {
        if (count($params) < 2) return false;

        return $this->recordExists($params[0], $params[1], $value);
    }

    /**
     * Check whether any row in $table has $value in $column.
     * Table and column come from code-defined rules, but are still restricted
     * to plain identifiers before being interpolated into SQL.
     */
    private function recordExists($table, $column, $value)
    {
        $identifier = '/^[a-z_][a-z0-9_]*$/i';
        if (!preg_match($identifier, $table) || !preg_match($identifier, $column)) {
            throw new \InvalidArgumentException('Invalid table or column in validation rule');
        }

        $count = Database::getInstance()->fetchValue(
            "SELECT COUNT(*) FROM \"$table\" WHERE \"$column\" = ?",
            [$value]
        );

        return (int) $count > 0;
    }
}
?>
