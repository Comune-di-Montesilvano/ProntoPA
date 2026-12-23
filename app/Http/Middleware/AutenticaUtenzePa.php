<?php

namespace App\Http\Middleware;

use App\Services\UtenzePa\UtenzePa;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Segreto condiviso con UtenzePA (1.0.34). Collegamento spento = 404, come se la rotta non ci fosse. */
class AutenticaUtenzePa
{
    public function handle(Request $request, Closure $next): Response
    {
        $segreto = UtenzePa::segreto();
        abort_if($segreto === null, 404);
        abort_unless(hash_equals($segreto, (string) $request->bearerToken()), 401);

        return $next($request);
    }
}
