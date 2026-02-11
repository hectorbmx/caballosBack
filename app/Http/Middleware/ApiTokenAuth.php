<?php

namespace App\Http\Middleware;

use App\Models\ApiToken;
use App\Models\Usuario;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class ApiTokenAuth
{
    public function handle(Request $request, Closure $next)
    {
        $header = $request->header('Authorization');

        if (!$header || !str_starts_with($header, 'Bearer ')) {
            return response()->json([
                'ok' => false,
                'message' => 'Token no proporcionado'
            ], 401);
        }

        $plainToken = trim(str_replace('Bearer', '', $header));
        $tokenHash = hash('sha256', $plainToken);

        $token = ApiToken::query()
            ->where('token_hash', $tokenHash)
            ->first();

        if (!$token) {
            return response()->json([
                'ok' => false,
                'message' => 'Token inválido'
            ], 401);
        }

        if ($token->expires_at && Carbon::now()->greaterThan($token->expires_at)) {
            return response()->json([
                'ok' => false,
                'message' => 'Token expirado'
            ], 401);
        }

        // Adjuntamos el usuario autenticado al request
        $user = Usuario::find($token->usuario_id);
        if (!$user || !$user->activo) {
            return response()->json([
                'ok' => false,
                'message' => 'Usuario inválido o inactivo'
            ], 401);
        }

        $request->attributes->set('auth_user', $user);

        return $next($request);
    }
}
