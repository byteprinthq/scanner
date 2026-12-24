<?php

declare(strict_types=1);

namespace Scanner;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The panel sets the language of a person for its pages, not for its API. Our refusals are sentences, so they need it. */
final class Speak
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale((string) ($request->user()->language ?? 'en'));

        return $next($request);
    }
}
