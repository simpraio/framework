<?php

declare(strict_types=1);

namespace extensions\oidc_login;

use core\http\Url;
use core\http\Request;
use core\http\Response;
use core\Session;
use Exception;
use extensions\oidc_login\oidc\Flow;
use extensions\oidc_login\oidc\Token;
use Throwable;

final class Login
{
    /**
     * A local $returnTo overrides success_redirect; unsafe targets are ignored.
     * Keep it server-side with this sign-in, never in the provider request.
     */
    public static function start(string $provider, ?string $returnTo = null): Response
    {
        $config = Config::enabled($provider);
        $target = $returnTo !== null && Url::isLocal($returnTo) ? $returnTo : '';

        // Every redirect here belongs to one visitor's sign-in, so no shared cache may keep it.
        return (new Response('', 302))->header('Location', Flow::authorizeUrl($config, Flow::begin($config, $target)))
            ->header('Cache-Control', 'no-store');
    }

    /** @param (callable(Throwable): void)|null $onFailure */
    public static function callback(string $provider, Request $request, ?callable $onFailure = null): Response
    {
        $config = Config::enabled($provider);
        try {
            return Response::redirect(self::complete($config, $request))->header('Cache-Control', 'no-store');
        } catch (Exception $e) {
            try {
                if ($onFailure !== null) {
                    $onFailure($e);
                }
            } catch (Throwable $ignored) {
                // Failure reporting must not replace the redirect.
                unset($ignored);
            }
            return Response::redirect($config->failureRedirect)->header('Cache-Control', 'no-store');
        }
    }

    public static function logout(string $provider, ?string $route = null, bool $destroySession = false): Response
    {
        $config = Config::enabled($provider);
        $path = $route !== null
            ? Url::configuredPath($route, 'INVALID_OIDC_LOGIN_REDIRECT_PATH')
            : $config->successRedirect;
        // No session holds an identity to clear, and ending one would start it first.
        if (Session::isStarted() || Session::hasCookie()) {
            User::clear($provider);
            self::endSession($config, $destroySession);
        }

        return Response::redirect($path)->header('Cache-Control', 'no-store');
    }

    private static function endSession(Provider $config, bool $destroySession): void
    {
        if ($destroySession) {
            Session::destroy();
            return;
        }

        Flow::discard($config);
        Session::regenerate();
    }

    private static function complete(Provider $config, Request $request): string
    {
        // A visitor without a session has started no flow; looking for one would start a session to find nothing.
        if (!Session::isStarted() && !Session::hasCookie()) {
            throw new LoginException($config->reason('NO_FLOW'));
        }
        $flow = Flow::consume($config, $request->query('state') ?? '');
        $error = $request->query('error');
        if ($error !== null && $error !== '') {
            throw new LoginException($config->reason('PROVIDER_ERROR'));
        }
        $code = $request->query('code') ?? '';
        if ($code === '') {
            throw new LoginException($config->reason('NO_CODE'));
        }

        $tokens = Token::exchange($config, $code, $flow['verifier']);
        $profile = $config->registration->identify(
            $config,
            $tokens['id_token'],
            $flow['nonce'],
            $tokens['access_token'],
        );

        Session::rotate();
        User::set($config->name, [...$profile, 'authenticated_at' => time()]);

        // Checked again here, not only at start: the session is what is read back.
        return $flow['return'] !== '' && Url::isLocal($flow['return'])
            ? $flow['return']
            : $config->successRedirect;
    }
}
