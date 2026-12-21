
<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue';
import { roomService } from '../services/roomService';

const props = defineProps({
    roomCode: {
        type: String,
        required: true,
    },
    isHost: {
        type: Boolean,
        default: false,
    },
});

const emit = defineEmits([
    'game-started',
    'left-room',
    'host-changed',
]);

const room = ref(null);
const loading = ref(true);
const errorMessage = ref('');
const successMessage = ref('');
const actionLoading = ref(false);
const wasKicked = ref(false);

const nickname = sessionStorage.getItem('mafia_nickname');
const playerToken = sessionStorage.getItem('mafia_player_token');
const hostToken = sessionStorage.getItem('mafia_host_token');

const players = computed(() => room.value?.players ?? []);

const currentPlayer = computed(() =>
    players.value.find(player => player.nickname === nickname)
);

// Проверяем, является ли текущий пользователь владельцем комнаты или ведущим
const isCurrentHost = computed(() => {
    if (room.value?.mode === 'moderator') {
        return !!sessionStorage.getItem('mafia_host_token');
    }

    return currentPlayer.value?.is_host === true;
});

// Игроки, которые будут участвовать в игре.
// В режиме модератора ведущий не считается игроком.
const gamePlayers = computed(() =>
    room.value?.mode === 'moderator'
        ? players.value.filter(player => !player.is_host)
        : players.value
);

// Проверяем готовность всех участников игры.
const allReady = computed(() =>
    gamePlayers.value.length > 0 &&
    gamePlayers.value.every(
        player => player.is_ready && player.is_connected
    )
);

const minPlayers = 5;

// Проверяем, может ли ведущий запустить игру.
const canStart = computed(() =>
    isCurrentHost.value &&
    gamePlayers.value.length >= minPlayers &&
    allReady.value &&
    room.value?.status === 'waiting'
);

let refreshTimer = null;
let heartbeatTimer = null;

async function fetchRoom() {
    try {
        const result = await roomService.getRoom(props.roomCode);
        room.value = result.room;

        // Проверяем, не изменились ли права администратора
        const isHostNow = currentPlayer.value?.is_host === true;

        // Если текущий пользователь стал администратором
        if (isHostNow && !sessionStorage.getItem('mafia_host_token')) {
            if (playerToken) {
                sessionStorage.setItem('mafia_host_token', playerToken);
            }
        }

        // Если пользователь больше не администратор
        if (!isHostNow && sessionStorage.getItem('mafia_host_token')) {
            const savedHostToken = sessionStorage.getItem('mafia_host_token');

            // Не удаляем токен, если он относится к отдельному ведущему
            if (savedHostToken === playerToken) {
                sessionStorage.removeItem('mafia_host_token');
            }
        }

        const hostStatus = result.room.mode === 'moderator'
            ? !!sessionStorage.getItem('mafia_host_token')
            : isHostNow;

        emit('host-changed', hostStatus);

        if (result.room.status === 'playing') {
            emit('game-started');
        }
        errorMessage.value = '';
    } catch (error) {
        errorMessage.value =
            error.response?.data?.message ||
            'Не удалось получить информацию о комнате.';
    } finally {
        loading.value = false;
    }
}


async function sendHeartbeat() {
    if (!playerToken || wasKicked.value) return;

    try {
        await roomService.heartbeat(props.roomCode, playerToken);
    } catch (error) {
        const status = error.response?.status;

        if (status === 401 || status === 403 || status === 404) {
            wasKicked.value = true;

            clearInterval(heartbeatTimer);
            clearInterval(refreshTimer);

            return;
        }

        console.error('Ошибка heartbeat:', error);
    }
}


async function toggleReady() {
    if (!currentPlayer.value || !playerToken || actionLoading.value) return;

    actionLoading.value = true;
    errorMessage.value = '';

    try {
        await roomService.setReady(
            props.roomCode,
            !currentPlayer.value.is_ready,
            playerToken
        );

        await fetchRoom();
    } catch (error) {
        errorMessage.value =
            error.response?.data?.message ||
            'Не удалось изменить статус готовности.';
    } finally {
        actionLoading.value = false;
    }
}

async function startGame() {
    const token = sessionStorage.getItem('mafia_host_token');

    if (!canStart.value || !token || actionLoading.value) return;

    actionLoading.value = true;
    errorMessage.value = '';
    successMessage.value = '';

    try {
        await roomService.startGame(props.roomCode, token);
        successMessage.value = 'Игра успешно запущена!';
        await fetchRoom();
    } catch (error) {
        errorMessage.value =
            error.response?.data?.message ||
            'Не удалось запустить игру.';
    } finally {
        actionLoading.value = false;
    }
}

// Передача прав администратора
async function transferHost(player) {
    if (!isCurrentHost.value || actionLoading.value) return;

    const roleName = room.value?.mode === 'automatic'
        ? 'владельца комнаты'
        : 'ведущего';

    const confirmed = confirm(
        `Передать права ${roleName} игроку ${player.nickname}?`
    );

    if (!confirmed) return;

    actionLoading.value = true;
    errorMessage.value = '';
    successMessage.value = '';

    try {
        const token = sessionStorage.getItem('mafia_host_token');

        await roomService.transferHost(
            props.roomCode,
            player.id,
            token
        );

        successMessage.value = `Права ${roleName} переданы игроку ${player.nickname}.`;

                // В автоматическом режиме старый администратор остаётся игроком.
        if (room.value.mode === 'automatic') {
            sessionStorage.removeItem('mafia_host_token');
            emit('host-changed', false);

            await fetchRoom();
        } else {
            // В режиме модератора прежний ведущий выходит из комнаты.
            sessionStorage.removeItem('mafia_host_token');
            sessionStorage.removeItem('mafia_room_code');
            sessionStorage.removeItem('mafia_nickname');

            emit('left-room');
            return;
        }

    } catch (error) {
        errorMessage.value =
            error.response?.data?.message ||
            'Не удалось передать права администратора.';
    } finally {
        actionLoading.value = false;
    }
}


async function removePlayer(player) {
    if (!isCurrentHost.value || actionLoading.value) return;

    const confirmed = confirm(
        `Удалить игрока ${player.nickname} из комнаты? Он сможет подключиться повторно по коду комнаты.`
    );

    if (!confirmed) return;

    actionLoading.value = true;
    errorMessage.value = '';
    successMessage.value = '';

    try {
        const token = sessionStorage.getItem('mafia_host_token');

        await roomService.removePlayer(
            props.roomCode,
            player.id,
            token
        );

        successMessage.value = `Игрок ${player.nickname} удалён из комнаты.`;

        await fetchRoom();
    } catch (error) {
        errorMessage.value =
            error.response?.data?.message ||
            'Не удалось удалить игрока.';
    } finally {
        actionLoading.value = false;
    }
}


// Выход администратора
async function leaveHostRoom() {
    if (!isCurrentHost.value || actionLoading.value) return;

    const roleName = room.value?.mode === 'automatic'
        ? 'владельца комнаты'
        : 'ведущего';

    const confirmed = confirm(
        `Вы действительно хотите покинуть комнату? Права ${roleName} будут переданы случайному участнику.`
    );

    if (!confirmed) return;

    actionLoading.value = true;
    errorMessage.value = '';

    try {
        const token = sessionStorage.getItem('mafia_host_token');

        await roomService.leaveHostRoom(props.roomCode, token);

        sessionStorage.removeItem('mafia_host_token');
        sessionStorage.removeItem('mafia_room_code');
        sessionStorage.removeItem('mafia_player_token');
        sessionStorage.removeItem('mafia_nickname');

        emit('left-room');
    } catch (error) {
        errorMessage.value =
            error.response?.data?.message ||
            'Не удалось покинуть комнату.';
    } finally {
        actionLoading.value = false;
    }
}

async function copyRoomCode() {
    try {
        await navigator.clipboard.writeText(props.roomCode);
        successMessage.value = 'Код комнаты скопирован!';
    } catch {
        errorMessage.value = 'Не удалось скопировать код комнаты.';
    }
}

onMounted(async () => {
    await sendHeartbeat();
    await fetchRoom();

    heartbeatTimer = setInterval(sendHeartbeat, 3000);
    refreshTimer = setInterval(fetchRoom, 5000);
});

onUnmounted(() => {
    clearInterval(heartbeatTimer);
    clearInterval(refreshTimer);
});

async function leaveRoom() {
    const confirmed = confirm('Вы действительно хотите покинуть комнату?');

    if (!confirmed) return;

    try {
        const token = sessionStorage.getItem('mafia_player_token');

        await roomService.leaveRoom(props.roomCode, token);

        sessionStorage.removeItem('mafia_room_code');
        sessionStorage.removeItem('mafia_player_token');
        sessionStorage.removeItem('mafia_nickname');

        emit('left-room');
    } catch (error) {
        console.error('Ошибка при выходе из комнаты:', error);

        alert(
            error.response?.data?.message ||
            'Не удалось покинуть комнату. Попробуйте ещё раз.'
        );
    }
}

</script>

<template>
    <main v-if="wasKicked" class="kicked-screen">
        <div class="kicked-content">
            <div class="kicked-logo">MAFIA</div>

            <h1>Вас выгнали из комнаты :(</h1>

            <p>
                Владелец комнаты удалил вас из игры.
                Но ничего страшного — вы можете присоединиться
                к другой комнате или создать свою!
            </p>

            <button
                class="kicked-button"
                @click="emit('left-room')"
            >
                На главный экран
            </button>
        </div>
    </main>

    <main v-else class="lobby">
        <header class="lobby-header">
            <div class="lobby-logo">MAFIA</div>

            <div class="lobby-header-right">
                <div class="lobby-label">ИГРОВАЯ КОМНАТА</div>
            </div>
        </header>

        <section class="lobby-content">
            <div class="lobby-heading">
                <p class="eyebrow">ГОРОД СОБИРАЕТСЯ</p>
                <h1>Ожидание игроков</h1>
                <p class="subtitle">
                    Пригласи друзей и приготовься к игре.
                </p>
            </div>

            <div class="room-code-card">
                <div>
                    <span class="card-label">КОД КОМНАТЫ</span>
                    <div class="room-code">{{ roomCode }}</div>
                </div>

                <button class="copy-button" @click="copyRoomCode">
                    Копировать
                </button>
            </div>

            <div v-if="loading" class="loading-message">
                Загружаем комнату...
            </div>

            <template v-else-if="room">
                <div class="players-heading">
                    <div>
                        <h2>Участники</h2>
                        <p>Все, кто присоединился к игре</p>
                    </div>

                    <div class="players-count">
                        {{ players.length }} / {{ room.settings?.max_players ?? 10 }}
                    </div>
                </div>

                <div class="players-list">
                    <div
                        v-for="(player, index) in players"
                        :key="player.id"
                        class="player-card"
                    >
                        <div class="player-number">
                            {{ String(index + 1).padStart(2, '0') }}
                        </div>

                        <div class="player-info">
                            <div class="player-name">
                                {{ player.nickname }}

                                <span
                                    v-if="player.nickname === room.host_nickname"
                                    class="host-label"
                                >
                                    {{ room.mode === 'automatic' ? 'ВЛАДЕЛЕЦ КОМНАТЫ' : 'ВЕДУЩИЙ' }}
                                </span>

                                <span v-if="player.nickname === nickname"
                                      class="you-label">
                                    ВЫ
                                </span>
                            </div>

                            <div class="connection-status">
                                <span
                                    class="status-dot"
                                    :class="{ connected: player.is_connected }"
                                ></span>

                                {{ player.is_connected ? 'В сети' : 'Не в сети' }}
                            </div>
                        </div>

                        
                        <div
                            class="ready-status"
                            :class="{ ready: player.is_ready }"
                        >
                            {{ player.is_ready ? 'ГОТОВ' : 'НЕ ГОТОВ' }}
                        </div>

                        <div
                            v-if="isCurrentHost && !player.is_host"
                            class="player-actions"
                        >
                            <button
                                class="transfer-player-button"
                                :disabled="actionLoading"
                                @click="transferHost(player)"
                            >
                                Передать права
                            </button>

                            <button
                                class="remove-player-button"
                                :disabled="actionLoading"
                                title="Удалить игрока"
                                @click="removePlayer(player)"
                            >
                                Удалить
                            </button>
                        </div>

                    </div>

                    <div
                        v-if="players.length === 0"
                        class="empty-players"
                    >
                        Пока никто не присоединился.
                    </div>
                </div>

                <div class="lobby-notice">
                    <template v-if="gamePlayers.length < minPlayers">
                        Для начала игры необходимо минимум
                        {{ minPlayers }} игроков.
                    </template>

                    <template v-else-if="!allReady">
                        Ожидаем, пока все игроки будут готовы и подключены.
                    </template>

                    <template v-else>
                        Все готовы. Можно начинать!
                    </template>
                </div>

                <button
                    v-if="currentPlayer && playerToken && !(room.mode === 'moderator' && currentPlayer.is_host)"
                    class="main-button"
                    :class="{ ready: currentPlayer.is_ready }"
                    :disabled="actionLoading"
                    @click="toggleReady"
                >
                    {{
                        actionLoading
                            ? 'Подождите...'
                            : currentPlayer.is_ready
                                ? 'Я не готов'
                                : 'Я готов'
                    }}
                </button>

                <button
                    v-if="isCurrentHost"
                    class="start-button"
                    :disabled="!canStart || actionLoading"
                    @click="startGame"
                >
                    {{ actionLoading ? 'Подождите...' : 'Начать игру' }}
                </button>

                <button
                    v-if="isCurrentHost"
                    class="leave-button"
                    :disabled="actionLoading"
                    @click="leaveHostRoom"
                >
                    Покинуть комнату
                </button>

                <p v-if="isCurrentHost" class="host-hint">
                    {{ room.mode === 'automatic'
                        ? 'Вы владелец комнаты. Запустить игру можно, когда соберётся минимум пять игроков и все будут готовы.'
                        : 'Вы ведущий игры. Запустить игру можно, когда соберётся минимум пять игроков и все будут готовы.'
                    }}
                </p>

                <button
                    v-if="!isHost && playerToken"
                    class="leave-button"
                    :disabled="actionLoading"
                    @click="leaveRoom"
                >
                    Покинуть комнату
                </button>
            </template>

            <div v-if="errorMessage" class="error-message">
                {{ errorMessage }}
            </div>

            <div v-if="successMessage" class="success-message">
                {{ successMessage }}
            </div>
        </section>

        <footer class="lobby-footer">
            MAFIA — НОЧЬ ПРИХОДИТ НЕЗАМЕТНО
        </footer>
    </main>
</template>

<style scoped>
.lobby {
    min-height: 100vh;
    padding: 32px 7%;
    color: #eee8df;
    background:
        radial-gradient(ellipse at 50% 20%, #321b20 0%, transparent 55%),
        #100e0e;
    font-family: 'Manrope', sans-serif;
}

.lobby-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding-bottom: 24px;
    border-bottom: 1px solid #ffffff18;
}

.lobby-logo {
    color: #c6a16b;
    font-family: 'Cormorant Garamond', serif;
    font-size: 32px;
    letter-spacing: 5px;
}

.lobby-label,
.eyebrow,
.card-label {
    color: #a88b6b;
    font-size: 10px;
    letter-spacing: 3px;
}

.lobby-content {
    width: 100%;
    max-width: 650px;
    margin: 65px auto;
}

.lobby-heading {
    margin-bottom: 35px;
    text-align: center;
}

.eyebrow {
    margin-bottom: 12px;
}

.lobby-heading h1 {
    margin: 0;
    font-family: 'Cormorant Garamond', serif;
    font-size: clamp(38px, 6vw, 58px);
    font-weight: 500;
}

.subtitle {
    color: #968e89;
    font-size: 13px;
}

.room-code-card {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 20px;
    padding: 22px 26px;
    border: 1px solid #b18a5745;
    border-radius: 8px;
    background: #ffffff06;
}

.card-label {
    font-size: 9px;
}

.room-code {
    margin-top: 7px;
    color: #d7b783;
    font-size: 30px;
    font-weight: 600;
    letter-spacing: 7px;
}

.copy-button {
    padding: 11px 16px;
    border: 1px solid #b18a5760;
    border-radius: 4px;
    color: #d7b783;
    background: transparent;
    cursor: pointer;
}

.players-heading {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin: 38px 0 18px;
}

.players-heading h2 {
    margin: 0;
    font-family: 'Cormorant Garamond', serif;
    font-size: 29px;
    font-weight: 500;
}

.players-heading p {
    margin: 4px 0 0;
    color: #8f8883;
    font-size: 11px;
}

.players-count {
    color: #d7b783;
    font-size: 15px;
}

.players-list {
    display: grid;
    gap: 9px;
}

.player-card {
    display: flex;
    align-items: center;
    gap: 16px;
    padding: 15px 18px;
    border: 1px solid #ffffff12;
    border-radius: 5px;
    background: #ffffff05;
}

.player-number {
    color: #8b6b53;
    font-family: 'Cormorant Garamond', serif;
    font-size: 22px;
}

.player-info {
    flex: 1;
    min-width: 0;
}

.player-name {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
    font-size: 13px;
}

.host-label,
.you-label {
    padding: 3px 6px;
    border-radius: 2px;
    color: #c7a46d;
    background: #c7a46d18;
    font-size: 8px;
    letter-spacing: 1px;
}

.you-label {
    color: #aaa;
    background: #ffffff12;
}

.connection-status {
    display: flex;
    align-items: center;
    gap: 6px;
    margin-top: 5px;
    color: #8f8883;
    font-size: 10px;
}

.status-dot {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: #a34d4d;
}

.status-dot.connected {
    background: #8baf82;
}

.ready-status {
    color: #a18b7a;
    font-size: 9px;
    letter-spacing: 1px;
}

.ready-status.ready {
    color: #91b58b;
}

.empty-players,
.loading-message {
    padding: 25px;
    color: #968e89;
    text-align: center;
    font-size: 13px;
}

.lobby-notice {
    margin: 25px 0 18px;
    color: #b4a69a;
    text-align: center;
    font-size: 12px;
    line-height: 1.7;
}

.main-button,
.start-button {
    width: 100%;
    min-height: 49px;
    margin-top: 10px;
    border: 1px solid #a87d4d;
    border-radius: 4px;
    color: #e8d4b5;
    background: #70452f;
    font-family: inherit;
    font-size: 12px;
    letter-spacing: 1px;
    cursor: pointer;
    transition: 0.2s;
}

.main-button:hover,
.start-button:not(:disabled):hover {
    background: #87583a;
}

.main-button.ready {
    border-color: #667e60;
    background: #394b35;
}

.start-button {
    color: #d7b783;
    background: transparent;
}

.start-button:disabled,
.main-button:disabled {
    opacity: 0.4;
    cursor: not-allowed;
}

.host-hint {
    color: #817a75;
    text-align: center;
    font-size: 10px;
    line-height: 1.7;
}

.error-message,
.success-message {
    margin-top: 16px;
    text-align: center;
    font-size: 12px;
}

.error-message {
    color: #e47b7b;
}

.success-message {
    color: #91b58b;
}

.lobby-footer {
    margin-top: 80px;
    color: #655b55;
    text-align: center;
    font-size: 9px;
    letter-spacing: 3px;
}

@media (max-width: 600px) {
    .lobby {
        padding: 22px 18px;
    }

    .lobby-content {
        margin: 45px auto;
    }

    .room-code-card {
        padding: 17px;
    }

    .room-code {
        font-size: 25px;
        letter-spacing: 4px;
    }

    .copy-button {
        padding: 10px;
        font-size: 10px;
    }

    .player-card {
        gap: 10px;
        padding: 13px 10px;
    }

    .ready-status {
        font-size: 8px;
    }
}

.leave-button {
    display: block;
    width: 100%;
    margin-top: 16px;
    padding: 14px 20px;
    background: transparent;
    border: 1px solid rgba(180, 60, 60, 0.45);
    border-radius: 8px;
    color: #c77b7b;
    font-size: 14px;
    cursor: pointer;
    transition: 0.2s ease;
}

.leave-button:hover {
    background: rgba(180, 60, 60, 0.12);
    border-color: #b94a4a;
    color: #e58b8b;
}

.leave-button:disabled {
    opacity: 0.5;
    cursor: not-allowed;
}


.remove-player-button {
    padding: 7px 10px;
    border: 1px solid rgba(180, 60, 60, 0.45);
    border-radius: 4px;
    color: #c77b7b;
    background: transparent;
    font-size: 10px;
    cursor: pointer;
    transition: 0.2s ease;
}

.remove-player-button:hover {
    background: rgba(180, 60, 60, 0.12);
    border-color: #b94a4a;
    color: #e58b8b;
}

.remove-player-button:disabled {
    opacity: 0.5;
    cursor: not-allowed;
}


.kicked-screen {
    min-height: 100vh;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 24px;
    color: #eee8df;
    background:
        radial-gradient(ellipse at 50% 30%, #321b20 0%, transparent 55%),
        #100e0e;
    font-family: 'Manrope', sans-serif;
}

.kicked-content {
    width: 100%;
    max-width: 460px;
    text-align: center;
}

.kicked-logo {
    margin-bottom: 45px;
    color: #c6a16b;
    font-family: 'Cormorant Garamond', serif;
    font-size: 38px;
    letter-spacing: 8px;
}

.kicked-content h1 {
    margin-bottom: 18px;
    font-family: 'Cormorant Garamond', serif;
    font-size: clamp(32px, 6vw, 46px);
    font-weight: 500;
}

.kicked-content p {
    margin-bottom: 32px;
    color: #968e89;
    font-size: 14px;
    line-height: 1.8;
}

.kicked-button {
    width: 100%;
    min-height: 50px;
    border: 1px solid #a87d4d;
    border-radius: 4px;
    color: #e8d4b5;
    background: #70452f;
    font-family: inherit;
    font-size: 12px;
    letter-spacing: 1px;
    cursor: pointer;
    transition: 0.2s;
}

.kicked-button:hover {
    background: #87583a;
}


.player-actions {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-left: 12px;
}

.transfer-player-button {
    padding: 7px 10px;
    border: 1px solid #a87d4d;
    border-radius: 4px;
    color: #d7b783;
    background: transparent;
    font-size: 10px;
    cursor: pointer;
    transition: 0.2s ease;
}

.transfer-player-button:hover {
    background: #70452f;
}

.transfer-player-button:disabled {
    opacity: 0.5;
    cursor: not-allowed;
}

</style>
