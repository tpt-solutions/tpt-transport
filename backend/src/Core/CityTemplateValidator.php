<?php
namespace TPT\Core;

/**
 * Validates a starter city template (JSON) before it is used to create a city.
 *
 * The field contract mirrors the fields CityController::store accepts. Checks the
 * template alone can make (format, ranges, IANA timezone, currency code) run here;
 * the code-uniqueness check needs the database and happens in CityController::store.
 *
 * Unknown keys are errors, so a typo such as "timezon" is caught instead of ignored.
 */
class CityTemplateValidator
{
    private const REQUIRED = ['name', 'code', 'country', 'timezone', 'currency'];
    private const OPTIONAL = ['state_province', 'population', 'area_sq_km', 'is_active'];

    /**
     * @return array<string, string[]> field => messages; empty when the template is valid
     */
    public function validate(array $template): array
    {
        $errors = [];

        foreach (array_keys($template) as $key) {
            if (!in_array($key, array_merge(self::REQUIRED, self::OPTIONAL), true)) {
                $errors[$key][] = 'Unknown field';
            }
        }

        foreach (self::REQUIRED as $field) {
            if (!array_key_exists($field, $template) || $template[$field] === '' || $template[$field] === null) {
                $errors[$field][] = 'Required';
            }
        }

        $this->checkString($template, 'name', 1, 255, $errors);
        $this->checkString($template, 'country', 1, 100, $errors);
        $this->checkString($template, 'state_province', 0, 100, $errors);

        if (isset($template['code']) && (!is_string($template['code']) || !preg_match('/^[A-Z0-9-]{1,10}$/', $template['code']))) {
            $errors['code'][] = 'Use 1-10 uppercase letters, digits or hyphens';
        }

        if (isset($template['timezone']) && (!is_string($template['timezone']) || !in_array($template['timezone'], \DateTimeZone::listIdentifiers(), true))) {
            $errors['timezone'][] = 'Must be an IANA timezone, e.g. Europe/London';
        }

        if (isset($template['currency']) && (!is_string($template['currency']) || !preg_match('/^[A-Z]{3}$/', $template['currency']))) {
            $errors['currency'][] = 'Must be a 3-letter uppercase code, e.g. USD';
        }

        if (isset($template['population']) && (!is_int($template['population']) || $template['population'] < 0)) {
            $errors['population'][] = 'Must be a whole number of at least 0';
        }

        if (isset($template['area_sq_km']) && (!is_numeric($template['area_sq_km']) || $template['area_sq_km'] < 0)) {
            $errors['area_sq_km'][] = 'Must be a number of at least 0';
        }

        if (isset($template['is_active']) && !is_bool($template['is_active'])) {
            $errors['is_active'][] = 'Must be true or false';
        }

        return $errors;
    }

    private function checkString(array $template, string $field, int $min, int $max, array &$errors): void
    {
        if (!isset($template[$field])) {
            return;
        }
        $value = $template[$field];
        if (!is_string($value)) {
            $errors[$field][] = 'Must be a string';
            return;
        }
        $length = mb_strlen($value);
        if ($length < $min || $length > $max) {
            $errors[$field][] = "Length must be between {$min} and {$max}";
        }
    }
}
