<?php

declare(strict_types=1);

namespace App\Platform\Exceptions;

use App\Platform\Messages\Message;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Field errors of a 422 as the API sends them (A14, doc 56 T-2): the English texts, and beside each one its key and values
 * for the web app's own language. A text of the catalogue has its own key; one of Laravel's rules is `rule.<name>`; anything
 * else has none (null) and stays English.
 */
final class FieldMessages
{
    /** @return array{errors: array<string, list<string>>, errorMessages: array<string, list<array{key: string, params: object}|null>>} */
    public static function of(ValidationException $e): array
    {
        $errors = [];
        $keys = [];
        $failed = $e->validator->failed();
        /** @var array<string, array<int, string|Message>> $all */
        $all = $e->errors();
        foreach ($all as $field => $messages) {
            $rules = $failed[$field] ?? [];
            foreach ($messages as $message) {
                $errors[$field][] = (string) $message;
                $told = $message instanceof Message ? $message : Message::known($message);
                if ($told !== null) {
                    $keys[$field][] = $told->toArray();

                    continue;
                }
                // Laravel lists the failed rules of a field in the order of its messages
                $rule = array_key_first($rules);
                $keys[$field][] = $rule === null ? null : self::rule((string) $rule, $rules[$rule], self::counts($e, (string) $field));
                unset($rules[$rule]);
            }
        }

        return ['errors' => $errors, 'errorMessages' => $keys];
    }

    private static function counts(ValidationException $e, string $field): string
    {
        $value = $e->validator instanceof Validator ? $e->validator->getValue($field) : null;
        if (is_array($value)) {
            return 'List';
        }

        return is_string($value) && ! $e->validator->hasRule($field, ['Numeric', 'Integer', 'Decimal']) ? 'Text' : '';
    }

    /**
     * @param  array<int, mixed>  $values
     * @param  string  $counts  what a limit of this field counts: `Text` characters, `List` entries, or '' the number itself
     * @return array{key: string, params: object}|null
     */
    private static function rule(string $rule, array $values, string $counts): ?array
    {
        if (str_contains($rule, '\\')) {
            return null; // a rule object words its own message
        }
        $limit = $values[0] ?? null;

        return ['key' => 'rule.'.Str::camel($rule).(in_array($rule, ['Min', 'Max'], true) ? $counts : ''), 'params' => (object) (is_scalar($limit) ? ['limit' => (string) $limit] : [])];
    }
}
