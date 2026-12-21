
import api from './api';

function authHeaders(token) {
    return {
        headers: {
            Authorization: `Bearer ${token}`,
        },
    };
}

export const roomService = {
    // Создание комнаты
    async createRoom(data) {
        const response = await api.post('/rooms', data);
        return response.data;
    },

    // Присоединение к комнате
    async joinRoom(code, data) {
        const response = await api.post(`/rooms/${code}/join`, data);
        return response.data;
    },

    async leaveRoom(code, token) {
        const response = await api.delete(
            `/rooms/${code}/leave`,
            authHeaders(token)
        );
        return response.data;
    },

    // Получение информации о комнате
    async getRoom(code, token = null) {
        const config = token ? authHeaders(token) : {};
        const response = await api.get(`/rooms/${code}`, config);
        return response.data;
    },

    // Изменение готовности игрока
    async setReady(code, isReady, token) {
        const response = await api.post(
            `/rooms/${code}/ready`,
            { is_ready: isReady },
            authHeaders(token)
        );

        return response.data;
    },

    // Проверка подключения игрока
    async heartbeat(code, token) {
        const response = await api.post(
            `/rooms/${code}/heartbeat`,
            {},
            authHeaders(token)
        );

        return response.data;
    },

    // Запуск игры
    async startGame(code, hostToken) {
        const response = await api.post(
            `/rooms/${code}/start`,
            {},
            authHeaders(hostToken)
        );

        return response.data;
    },

    // Передача прав администратора
    async transferHost(code, targetPlayerId, hostToken) {
        const response = await api.post(
            `/rooms/${code}/host/transfer`,
            { target_player_id: targetPlayerId },
            authHeaders(hostToken)
        );

        return response.data;
    },


    async removePlayer(code, playerId, hostToken) {
        const response = await api.delete(
            `/rooms/${code}/host/players/${playerId}`,
            authHeaders(hostToken)
        );

        return response.data;
    },


    // Выход администратора из комнаты
    async leaveHostRoom(code, hostToken) {
        const response = await api.delete(
            `/rooms/${code}/host/leave`,
            authHeaders(hostToken)
        );

        return response.data;
    },

    
};
