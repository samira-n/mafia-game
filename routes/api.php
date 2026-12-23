<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\RoomController;
use App\Http\Controllers\Api\MafiaController;
use App\Http\Controllers\Api\DoctorController;
use App\Http\Controllers\Api\CommissionerController;

Route::post('/rooms', [RoomController::class, 'store']);

Route::get('/rooms/{code}', [RoomController::class, 'show']);

Route::post('/rooms/{code}/join', [RoomController::class, 'join']);

Route::middleware('room.player')->delete(
    '/rooms/{code}/leave',
    [RoomController::class, 'leave']
);

Route::middleware('room.player')->get(
    '/rooms/{code}/me',
    [RoomController::class, 'me']
);

Route::middleware('room.player')->post(
    '/rooms/{code}/reconnect',
    [RoomController::class, 'reconnect']
);

Route::middleware('room.player')->post(
    '/rooms/{code}/heartbeat',
    [RoomController::class, 'heartbeat']
);

Route::middleware('room.player')->post(
    '/rooms/{code}/ready',
    [RoomController::class, 'ready']
);

Route::middleware('room.host')->get(
    '/rooms/{code}/host',
    [RoomController::class, 'hostInfo']
);

// Информация об игре для ведущего
Route::middleware('room.host')->get(
    '/rooms/{code}/host/game',
    [RoomController::class, 'hostGameInfo']
);

Route::middleware('room.host')->post(
    '/rooms/{code}/start',
    [RoomController::class, 'start']
);

// Постановка игры на паузу
Route::middleware('room.host')->post(
    '/rooms/{code}/pause',
    [RoomController::class, 'pause']
);

// Возобновление игры
Route::middleware('room.host')->post(
    '/rooms/{code}/resume',
    [RoomController::class, 'resume']
);

// Передача прав администратора другому участнику
Route::middleware('room.host')->post(
    '/rooms/{code}/host/transfer',
    [RoomController::class, 'transferHost']
);

// Удаление игрока из комнаты
Route::middleware('room.host')->delete(
    '/rooms/{code}/host/players/{player}',
    [RoomController::class, 'removePlayer']
);

// Выход администратора из комнаты
Route::middleware('room.host')->delete(
    '/rooms/{code}/host/leave',
    [RoomController::class, 'leaveHost']
);

Route::middleware('room.player')->get(
    '/rooms/{code}/game',
    [RoomController::class, 'gameInfo']
);

Route::middleware('room.player')->get(
    '/rooms/{code}/game/me',
    [RoomController::class, 'myGameInfo']
);

// Выбор или изменение предварительного голоса
Route::middleware('room.player')->post(
    '/rooms/{code}/vote',
    [RoomController::class, 'vote']
);

// Подтверждение голоса кнопкой «Готово»
Route::middleware('room.player')->post(
    '/rooms/{code}/vote/confirm',
    [RoomController::class, 'confirmVote']
);

// Отмена предварительного голоса
Route::middleware('room.player')->post(
    '/rooms/{code}/vote/cancel',
    [RoomController::class, 'cancelVote']
);

// Публичное состояние голосования для участников
Route::middleware('room.player')->get(
    '/rooms/{code}/vote',
    [RoomController::class, 'votingState']
);

// Предложение цели мафией
Route::middleware('room.player')->post(
    '/rooms/{code}/mafia/proposals',
    [MafiaController::class, 'propose']
);

// Ответ на предложение мафии
Route::middleware('room.player')->post(
    '/rooms/{code}/mafia/proposals/{proposal}/respond',
    [MafiaController::class, 'respond']
);

Route::middleware('room.player')->get(
    '/rooms/{code}/mafia/meeting',
    [MafiaController::class, 'state']
);

// Действия доктора
Route::middleware('room.player')->post(
    '/rooms/{code}/doctor/save',
    [DoctorController::class, 'save']
);

// Состояние действия доктора
Route::middleware('room.player')->get(
    '/rooms/{code}/doctor/state',
    [DoctorController::class, 'state']
);

Route::middleware('room.player')->post(
    '/rooms/{code}/commissioner/check',
    [CommissionerController::class, 'check']
);

Route::middleware('room.player')->get(
    '/rooms/{code}/commissioner/state',
    [CommissionerController::class, 'state']
);

Route::middleware('room.player')->post(
    '/rooms/{code}/commissioner/confirm',
    [CommissionerController::class, 'confirm']
);
