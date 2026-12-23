
import api from './api';

function authHeaders(token) {
    return {
        headers: {
            Authorization: `Bearer ${token}`,
        },
    };
}

async function leaveRoom(code, token) {
    const response = await api.delete(
        `/rooms/${code}/leave`,
        authHeaders(token)
    );

    return response.data;
}

export const gameService = {

    // Покинуть комнату
    async leaveRoom(code, token) {
        return leaveRoom(code, token);
    },

    // Выход ведущего
    async leaveHost(code, token) {
        const response = await api.delete(
            `/rooms/${code}/host/leave`,
            authHeaders(token)
        );

        return response.data;
    },

        // Поставить игру на паузу
    async pauseGame(code) {
        const token = sessionStorage.getItem('mafia_host_token')
            || sessionStorage.getItem('mafia_player_token');

        const response = await api.post(
            `/rooms/${code}/pause`,
            {},
            authHeaders(token)
        );

        return response.data;
    },

    // Возобновить игру
    async resumeGame(code) {
        const token = sessionStorage.getItem('mafia_host_token')
            || sessionStorage.getItem('mafia_player_token');

        const response = await api.post(
            `/rooms/${code}/resume`,
            {},
            authHeaders(token)
        );

        return response.data;
    },

    // Общая информация об игре
    async getGame(code, token) {
        const response = await api.get(
            `/rooms/${code}/game`,
            authHeaders(token)
        );

        return response.data;
    },

    // Личная роль игрока
    async getMyRole(code, token) {
        const response = await api.get(
            `/rooms/${code}/game/me`,
            authHeaders(token)
        );

        return response.data;
    },

    // Информация для ведущего
    async getHostGame(code, token) {
        const response = await api.get(
            `/rooms/${code}/host/game`,
            authHeaders(token)
        );

        return response.data;
    },

    // Состояние совещания мафии
    async getMafiaMeeting(code, token) {
        const response = await api.get(
            `/rooms/${code}/mafia/meeting`,
            authHeaders(token)
        );

        return response.data;
    },

    // Предложить цель мафии
    async proposeMafiaTarget(code, targetId) {
        const token = sessionStorage.getItem('mafia_player_token');

        const response = await api.post(
            `/rooms/${code}/mafia/proposals`,
            {
                proposal_type: 'kill',
                target_id: targetId,
            },
            authHeaders(token)
        );

        return response.data;
    },

    // Предложить не убивать
    async proposeNoKill(code) {
        const token = sessionStorage.getItem('mafia_player_token');

        const response = await api.post(
            `/rooms/${code}/mafia/proposals`,
            {
                proposal_type: 'no_kill',
            },
            authHeaders(token)
        );

        return response.data;
    },

    // Ответить на предложение мафии
    async respondToProposal(code, proposalId, responseValue) {
        const token = sessionStorage.getItem('mafia_player_token');

        const response = await api.post(
            `/rooms/${code}/mafia/proposals/${proposalId}/respond`,
            {
                response: responseValue,
            },
            authHeaders(token)
        );

        return response.data;
    },

    // Сохранить игрока доктором
    async savePlayer(code, targetId) {
        const token = sessionStorage.getItem('mafia_player_token');

        const response = await api.post(
            `/rooms/${code}/doctor/save`,
            { target_id: targetId },
            authHeaders(token)
        );

        return response.data;
    },

    // Состояние доктора
    async getDoctorState(code) {
        const token = sessionStorage.getItem('mafia_player_token');

        const response = await api.get(
            `/rooms/${code}/doctor/state`,
            authHeaders(token)
        );

        return response.data;
    },

    // Проверить игрока комиссаром
    async checkPlayer(code, targetId) {
        const token = sessionStorage.getItem('mafia_player_token');

        const response = await api.post(
            `/rooms/${code}/commissioner/check`,
            { target_id: targetId },
            authHeaders(token)
        );

        return response.data;
    },

    // Результат проверки комиссара
    async getCommissionerState(code) {
        const token = sessionStorage.getItem('mafia_player_token');

        const response = await api.get(
            `/rooms/${code}/commissioner/state`,
            authHeaders(token)
        );

        return response.data;
    },

        // Подтвердить, что комиссар запомнил результат
    async confirmCommissioner(code) {
        const token = sessionStorage.getItem('mafia_player_token');

        const response = await api.post(
            `/rooms/${code}/commissioner/confirm`,
            {},
            authHeaders(token)
        );

        return response.data;
    },

        // Сохранить или изменить предварительный голос
    async vote(code, targetId) {
        const token = sessionStorage.getItem('mafia_player_token');

        const response = await api.post(
            `/rooms/${code}/vote`,
            { target_id: targetId },
            authHeaders(token)
        );

        return response.data;
    },

    // Подтвердить голос
    async confirmVote(code) {
        const token = sessionStorage.getItem('mafia_player_token');

        const response = await api.post(
            `/rooms/${code}/vote/confirm`,
            {},
            authHeaders(token)
        );

        return response.data;
    },

    // Отменить предварительный голос
    async cancelVote(code) {
        const token = sessionStorage.getItem('mafia_player_token');

        const response = await api.post(
            `/rooms/${code}/vote/cancel`,
            {},
            authHeaders(token)
        );

        return response.data;
    },

    // Получить публичное состояние голосования
    async getVotingState(code) {
        const token = sessionStorage.getItem('mafia_player_token');

        const response = await api.get(
            `/rooms/${code}/vote`,
            authHeaders(token)
        );

        return response.data;
    },
};
