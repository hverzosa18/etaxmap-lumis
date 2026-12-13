<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Rules\MatchesJsonSchema;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** The whole LGU config, checked against resources/schemas/lgu-config.schema.json. */
class UpdateLguConfigRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var User $user */
        $user = $this->user();

        return $user->lgu !== null && $user->can('update', $user->lgu);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['config' => ['required', 'array', new MatchesJsonSchema('lgu-config')]];
    }

    /**
     * Rules the schema can't express: codes unique, PIN segments unique and complete.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            $config = $this->input('config');
            if (! is_array($config) || $validator->errors()->isNotEmpty()) {
                return;
            }
            $codes = array_column($config['classifications'] ?? [], 'code');
            if (count($codes) !== count(array_unique($codes))) {
                $validator->errors()->add('config', 'classifications: each code must be used once.');
            }
            $keys = array_column($config['pin_format']['segments'] ?? [], 'key');
            if (count($keys) !== count(array_unique($keys))) {
                $validator->errors()->add('config', 'pin_format: each segment can appear only once.');
            }
            foreach (['barangay', 'section', 'parcel'] as $required) {
                if (! in_array($required, $keys, true)) {
                    $validator->errors()->add('config', "pin_format: the {$required} segment is required.");
                }
            }
        }];
    }
}
