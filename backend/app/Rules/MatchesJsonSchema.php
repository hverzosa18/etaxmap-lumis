<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

/**
 * Validates a value against a JSON schema in resources/schemas (opis/json-schema). Each schema
 * error becomes a validation message keyed by its JSON pointer, e.g. config.tax_rates.sef_percent.
 */
class MatchesJsonSchema implements ValidationRule
{
    public function __construct(private string $schema) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $validator = new Validator;
        $validator->setMaxErrors(20);
        $path = resource_path("schemas/{$this->schema}.schema.json");
        $schema = json_decode((string) file_get_contents($path));

        // Validate the decoded JSON form (objects, not PHP arrays) as JSON schema expects.
        $data = json_decode((string) json_encode($value));
        $result = $validator->validate($data, $schema);

        if ($result->isValid()) {
            return;
        }

        $errors = (new ErrorFormatter)->format($result->error(), multiple: true);
        foreach ($errors as $pointer => $messages) {
            $where = trim(str_replace('/', '.', (string) $pointer), '.');
            foreach ((array) $messages as $message) {
                $fail(($where === '' ? '' : "{$where}: ").$message);
            }
        }
    }
}
