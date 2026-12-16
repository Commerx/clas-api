<?php

namespace App\Http\Middleware;

use App\Http\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The website's own key, for the pages a visitor sees before signing in.
 *
 * The old site let anyone browse the map and open a property: the Yii
 * access filter guards only `request`. The rebuilt site has to do the same,
 * and it has no user token to present while the visitor is signed out.
 *
 * Rather than open the listing endpoints to the whole internet, the site
 * authenticates as itself. It calls this API server-side only, so the key
 * never reaches a browser, and a JSON feed of every parcel CLAS has
 * assembled does not become a public download.
 *
 * No key configured means the guest endpoints are off, not open.
 */
class AuthenticateSite
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('clas.site_key');

        if ($expected === '') {
            return ApiResponse::unauthenticated('Guest browsing is not configured.');
        }

        $given = (string) $request->header('X-Clas-Site-Key', '');

        if (! hash_equals($expected, $given)) {
            return ApiResponse::unauthenticated();
        }

        return $next($request);
    }
}
