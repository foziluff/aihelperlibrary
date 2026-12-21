<?php

namespace Foziluff\AiHelper\Support;

/**
 * The bounds of a request, as AIHelper validates it (`ChatRequest`). Checked here first where a mistake
 * would otherwise cost a request; the rest is left to AIHelper, whose 422 names the field.
 */
final class Limits
{
    public const int MAX_MESSAGE = 4_000;

    /** Fields of `user` and of `context` at most. */
    public const int MAX_FIELDS = 20;

    public const int MAX_USER_VALUE = 255;

    public const int MAX_CONTEXT_VALUE = 50_000;

    public const int MAX_LABELS = 300;

    public const int MAX_LABEL = 200;

    public const int MAX_TOOLS = 64;

    public const int MAX_PARAMETERS = 20;

    public const int MAX_ENUM_VALUES = 100;

    public const int MAX_ENUM_VALUE = 100;

    public const int MAX_TOOL_DESCRIPTION = 2_000;

    public const int MAX_PARAMETER_DESCRIPTION = 1_000;

    /** Bounds of numbers in declarations: wider are typos. */
    public const int MAX_NUMBER = 1_000_000_000_000_000;

    /** Function calls of one turn at most. */
    public const int MAX_CALLS = 8;

    /** Bytes of a request body at most. */
    public const int MAX_BODY = 1_048_576;

    /** The end user's id: an internal id, never an email or a phone (it is kept in the AIHelper journal). */
    public const string USER_ID = '/^[A-Za-z0-9._:\-]{1,64}$/D';

    /** Names of `user` and `context` fields (`{{user.name}}`, `{{context.page}}`). */
    public const string VARIABLE_NAME = '/^[a-z][a-z0-9_]{0,31}$/D';

    /** Keys of `labels` (`{{label.all.settings}}`). */
    public const string LABEL_KEY = '/^[A-Za-z][A-Za-z0-9_.]{0,99}$/D';

    public const string TOOL_NAME = '/^[a-z][a-z0-9_]{0,63}$/D';

    public const string ARGUMENT_NAME = '/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D';

    /** Whether AIHelper takes the text as a question: not blank and at most 4000 characters. */
    public static function fitsMessage(string $message): bool
    {
        return trim($message) !== '' && mb_strlen($message) <= self::MAX_MESSAGE;
    }
}
