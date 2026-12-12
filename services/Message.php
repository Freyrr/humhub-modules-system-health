<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\systemHealth\services;

use Stringable;
use Yii;

/**
 * A message of a check, kept as its source text and parameters and
 * translated only when it is read.
 *
 * The checks are evaluated by the cron, in the language of the cron; the
 * page, the notification and the mails are read by administrators in
 * their own languages. A message translated at evaluation time and stored
 * as text would show every reader the language of the cron. So the state
 * stores the source and the parameters (details "_message"), and every
 * reader translates.
 *
 * A parameter may itself be a Message ("Could not measure {what}"), and
 * is translated with its parent.
 */
final class Message implements Stringable
{
    public const CATEGORY = 'SystemHealthModule.base';

    /** The key of the details where a state keeps its message. */
    public const DETAILS_KEY = '_message';

    private function __construct(public readonly string $source, public readonly array $params)
    {
    }

    public static function t(string $source, array $params = []): self
    {
        return new self($source, $params);
    }

    /**
     * The message in $language, or in the language of the application.
     */
    public function render(?string $language = null): string
    {
        $params = [];
        foreach ($this->params as $key => $value) {
            $params[$key] = $value instanceof self ? $value->render($language) : $value;
        }

        return Yii::t(self::CATEGORY, $this->source, $params, $language);
    }

    public function __toString(): string
    {
        return $this->render();
    }

    /** For the details of a state: plain arrays, JSON-safe. */
    public function toArray(): array
    {
        $params = [];
        foreach ($this->params as $key => $value) {
            $params[$key] = $value instanceof self ? ['_message' => $value->toArray()] : $value;
        }

        return ['source' => $this->source, 'params' => $params];
    }

    public static function fromArray(array $data): ?self
    {
        if (!isset($data['source']) || !is_string($data['source'])) {
            return null;
        }
        $params = [];
        foreach ((array)($data['params'] ?? []) as $key => $value) {
            $params[$key] = is_array($value) && isset($value['_message']) && is_array($value['_message'])
                ? (self::fromArray($value['_message']) ?? '')
                : (is_scalar($value) || $value === null ? $value : '');
        }

        return new self($data['source'], $params);
    }

    /**
     * The text of a stored state for a reader: translated from the stored
     * source when there is one, the stored text otherwise (states written
     * before the messages were kept this way).
     */
    public static function ofState(string $text, array $details, ?string $language = null): string
    {
        $message = isset($details[self::DETAILS_KEY]) && is_array($details[self::DETAILS_KEY])
            ? self::fromArray($details[self::DETAILS_KEY])
            : null;

        return $message === null ? $text : $message->render($language);
    }
}
