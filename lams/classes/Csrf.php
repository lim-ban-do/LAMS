<?php
declare(strict_types=1);

/**
 * Csrf
 * Synchronizer token protection for HTML forms and JSON fetch requests.
 */
class Csrf
{
    private const SESSION_KEY = '_lams_csrf_token';

    public static function token(): string
    {
        if (empty($_SESSION[self::SESSION_KEY]) || !is_string($_SESSION[self::SESSION_KEY])) {
            $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));
        }

        return $_SESSION[self::SESSION_KEY];
    }

    public static function field(): string
    {
        $token = htmlspecialchars(self::token(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<input type="hidden" name="_csrf" value="' . $token . '">';
    }

    public static function verify(?string $submittedToken): bool
    {
        $expected = $_SESSION[self::SESSION_KEY] ?? '';
        if (!is_string($expected) || $expected === '' || !is_string($submittedToken) || $submittedToken === '') {
            return false;
        }

        return hash_equals($expected, $submittedToken);
    }

    public static function verifyPost(): bool
    {
        $token = $_POST['_csrf'] ?? null;
        return self::verify(is_string($token) ? $token : null);
    }

    public static function verifyHeaderOrBody(?array $jsonBody = null): bool
    {
        $headerToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
        if (is_string($headerToken) && $headerToken !== '') {
            return self::verify($headerToken);
        }

        if (is_array($jsonBody) && isset($jsonBody['_csrf']) && is_string($jsonBody['_csrf'])) {
            return self::verify($jsonBody['_csrf']);
        }

        return self::verifyPost();
    }

    public static function rotate(): void
    {
        $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));
    }
}
