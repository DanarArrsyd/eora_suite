<?php

declare(strict_types=1);

namespace App\Platform\Messages;

use LogicException;
use Stringable;

/**
 * A text for the user by its key and values (A14, doc 56 T-2, D-170). The English sentence comes from
 * `resources/messages/en.json`; key and values travel with it, so the web app can show the same message in Indonesian.
 * A problem or a notification has a title and a text, a field error has a text only.
 *
 * In a sentence `{qty}` is a value and `{status|status}` a value with its own words, looked up under `terms`.
 */
final readonly class Message implements Stringable
{
    /** @param  array<string, string>  $params */
    private function __construct(public string $key, public array $params, private ?string $title, private string $text) {}

    /** @param  array<string, string|int|float>  $params */
    public static function of(string $key, array $params = []): self
    {
        $entry = self::catalogue()['messages'][$key] ?? throw new LogicException("No message {$key} in resources/messages/en.json.");
        $values = array_map(strval(...), $params);

        return new self($key, $values, isset($entry['title']) ? self::fill($entry['title'], $values) : null, self::fill($entry['text'], $values));
    }

    /**
     * The message behind a sentence without values, for texts written where only a string fits (a validation rule, a
     * controller not converted yet); null when the catalogue has no such sentence.
     */
    public static function known(string $text): ?self
    {
        foreach (self::catalogue()['messages'] as $key => $entry) {
            if ($entry['text'] === $text && ! isset($entry['title'])) {
                return self::of($key);
            }
        }

        return null;
    }

    public function title(): string
    {
        return $this->title ?? throw new LogicException("The message {$this->key} has no title.");
    }

    public function text(): string
    {
        return $this->text;
    }

    /**
     * What the API sends beside the English text.
     *
     * @return array{key: string, params: object}
     */
    public function toArray(): array
    {
        return ['key' => $this->key, 'params' => (object) $this->params];
    }

    /**
     * The columns of a bell message: English title and body, key and values as JSON. Values too long for the column travel
     * in the English text only.
     *
     * @return array{string, string, string|null, string|null}
     */
    public function inbox(): array
    {
        $params = json_encode((object) $this->params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $fits = strlen($params) <= 3500;

        return [mb_substr($this->title(), 0, 200), mb_substr($this->text, 0, 1000), $fits ? $this->key : null, $fits ? $params : null];
    }

    public function __toString(): string
    {
        return $this->text;
    }

    /** @param  array<string, string>  $params */
    private static function fill(string $sentence, array $params): string
    {
        return (string) preg_replace_callback('/\{(\w+)(?:\|(\w+))?\}/', static function (array $m) use ($params): string {
            $value = $params[$m[1]] ?? throw new LogicException("The value {$m[1]} is missing in \"{$m[0]}\".");
            if (! isset($m[2])) {
                return $value;
            }

            // a code without its own words reads as itself, never as an error on top of the error
            return self::catalogue()['terms'][$m[2]][$value] ?? strtolower(str_replace('_', ' ', $value));
        }, $sentence);
    }

    /** @return array{messages: array<string, array{title?: string, text: string}>, terms: array<string, array<string, string>>} */
    private static function catalogue(): array
    {
        /** @var array{messages: array<string, array{title?: string, text: string}>, terms: array<string, array<string, string>>}|null $catalogue */
        static $catalogue = null;

        return $catalogue ??= json_decode((string) file_get_contents(resource_path('messages/en.json')), true, flags: JSON_THROW_ON_ERROR);
    }
}
