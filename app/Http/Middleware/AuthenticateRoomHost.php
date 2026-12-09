<?php

namespace App\Http\Middleware;

use App\Models\Room;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateRoomHost
{
    public function handle(Request $request, Closure $next): Response
    {
        //Получаем токен ведущего из заголовка Authorization
        $token = $request->bearerToken();

        //Проверяем наличие токена
        if (!$token) {
            return response()->json([
                'message' => 'Токен ведущего не передан',
            ], 401);
        }

        //Вычисляем SHA-256-хеш токена
        $tokenHash = hash('sha256', $token);

        //Ищем комнату по хешу токена ведущего
        $room = Room::where('host_token_hash', $tokenHash)
            ->first();

        //Проверяем, существует ли комната с таким токеном
        if (!$room) {
            return response()->json([
                'message' => 'Недействительный токен ведущего',
            ], 401);
        }

        //Проверяем, соответствует ли токен указанной комнате
        $code = $request->route('code');

        if (
            $code !== null &&
            strtoupper($code) !== strtoupper($room->code)
        ) {
            return response()->json([
                'message' => 'У вас нет доступа к этой комнате',
            ], 403);
        }

        //Передаём найденную комнату дальше
        $request->attributes->set('hostRoom', $room);

        //Продолжаем обработку запроса
        return $next($request);
    }
}