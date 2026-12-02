<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * SERVIREPARAR es de uso interno: le pide a los buscadores que no indexen
 * ni sigan nada de lo que responde la app (HTML, PDFs, descargas). Va como
 * header HTTP y no solo como <meta> porque el header también cubre
 * respuestas que no son HTML, como los PDF de cotizaciones y remisiones.
 */
class NoIndexMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet');

        return $response;
    }
}
