<?php

namespace App\Http\Middleware;

use App\Models\RoomPlayer;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateRoomPlayer
{
    public function handle(Request $request, Closure $next): Response
    {
        //Получаем токен из Authorization: Bearer
        $token = $request->bearerToken();

        //Проверяем, передан ли токен
        if (!$token) {
            return response()->json([
                'message' => 'Токен авторизации не передан',
            ], 401);
        }

        //Вычисляем SHA-256-хеш токена
        $tokenHash = hash('sha256', $token);

        //Ищем игрока по хешу токена
        $player = RoomPlayer::where('token_hash', $tokenHash)
            ->first();

        //Проверяем, найден ли игрок
        if (!$player) {
            return response()->json([
                'message' => 'Недействительный токен',
            ], 401);
        }

        //Проверяем, принадлежит ли игрок указанной комнате
        $code = $request->route('code');

        if (
            $code !== null &&
            strtoupper($code) !== strtoupper($player->room->code)
        ) {
            return response()->json([
                'message' => 'У вас нет доступа к этой комнате',
            ], 403);
        }

        //Передаём найденного игрока дальше
        $request->attributes->set('roomPlayer', $player);

        //Продолжаем обработку запроса
        return $next($request);
    }
}
