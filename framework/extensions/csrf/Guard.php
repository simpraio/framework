<?php

declare(strict_types=1);

namespace extensions\csrf;

use core\Session;
use core\http\Request;

final class Guard
{
    public const string SESSION_KEY = Session::CSRF_KEY;
    public const string FIELD = '_csrf';
    public const string HEADER = 'X-CSRF-Token';

    private const array SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public static function token(): string
    {
        Config::enabled();

        $token = self::sessionToken();
        if ($token !== '') {
            return $token;
        }
        $token = bin2hex(random_bytes(32));
        Session::set(self::SESSION_KEY, $token);
        return $token;
    }

    public static function requiresCheck(Request $request): bool
    {
        Config::enabled();

        // The method as sent: method() reads an unknown one (PROPFIND, FOO) as GET, and a controller
        // acting on its body would then take it without a token.
        return !in_array($request->rawMethod(), self::SAFE_METHODS, strict: true);
    }

    public static function valid(Request $request): bool
    {
        Config::enabled();

        $expected = self::sessionToken();
        if ($expected === '') {
            return false;
        }

        $post = $request->post(self::FIELD);
        $provided = is_string($post) ? $post : $request->header(self::HEADER);

        return is_string($provided) && hash_equals($expected, $provided);
    }

    private static function sessionToken(): string
    {
        // No session to hold a token: reading one would start a session, and a cookie, only to find none.
        if (!Session::isStarted() && !Session::hasCookie()) {
            return '';
        }
        /** @var mixed $token */
        $token = Session::get(self::SESSION_KEY);
        return is_string($token) ? $token : '';
    }
}
