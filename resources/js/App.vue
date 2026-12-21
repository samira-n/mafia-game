
<template>
    <GameScreen
        v-if="gameActive"
        :room-code="roomCode"
        :is-host="isHost"
        :room-mode="roomMode"
    />

    <RoomLobby
        v-else-if="roomActive"
        :room-code="roomCode"
        :is-host="isHost"
        :room-mode="roomMode"
        @game-started="gameActive = true"
        @left-room="handleLeftRoom"
        @host-changed="handleHostChanged"
    />

    <main v-else class="landing">
        <div class="background-glow"></div>
        <div class="background-line"></div>

        <header class="header">
            <a href="/" class="logo">
                <span class="logo-mark">M</span>
                <span>MAFIA<span class="logo-dot">.</span></span>
            </a>

            <div class="header-caption">
                <span class="status-dot"></span>
                ОНЛАЙН-ИГРА
            </div>
        </header>

        <section class="hero">
            <div class="hero-content">
                <div class="eyebrow">
                    <span></span>
                    ВАШ ГОРОД. ВАШИ ПРАВИЛА.
                </div>

                <h1>
                    ГОРОД<br>
                    <span>ЗАСЫПАЕТ.</span>
                </h1>

                <p class="hero-description">
                    Когда наступает ночь, каждый скрывает свои секреты.
                    Доверяй интуиции, следи за словами и помни:
                    здесь не всё так очевидно.
                </p>

                <div class="hero-actions">
                    <button
                        class="action-card create-card"
                        @click="activePanel = 'create'"
                    >
                        <span class="card-number">01 / СОЗДАНИЕ</span>
                        <span class="card-icon">♠</span>
                        <span class="card-title">Создать комнату</span>
                        <span class="card-description">
                            Собери свою компанию
                        </span>
                        <span class="card-arrow">↗</span>
                    </button>

                    <button
                        class="action-card join-card"
                        @click="activePanel = 'join'"
                    >
                        <span class="card-number">02 / ПРИСОЕДИНЕНИЕ</span>
                        <span class="card-icon">♣</span>
                        <span class="card-title">Войти в игру</span>
                        <span class="card-description">
                            У тебя уже есть код комнаты?
                        </span>
                        <span class="card-arrow">↗</span>
                    </button>
                </div>

                <div class="hero-footer">
                    <span>5–20 ИГРОКОВ</span>
                    <span class="footer-divider"></span>
                    <span>ОДИН ГОРОД</span>
                    <span class="footer-divider"></span>
                    <span>НИКТО НЕ В БЕЗОПАСНОСТИ</span>
                </div>
            </div>

            <div class="hero-art">
                <div class="art-frame">
                    <div class="art-circle"></div>
                    <div class="art-number">№ 001</div>
                    <div class="art-suit">♠</div>
                    <div class="art-caption">
                        <span>THE CITY NEVER SLEEPS</span>
                        <span>EST. 1920</span>
                    </div>
                </div>
                <div class="art-side-text">TRUST NO ONE</div>
            </div>
        </section>

        <footer class="page-footer">
            <span>MAFIA ONLINE</span>
            <span>НОЧЬ ТОЛЬКО НАЧИНАЕТСЯ</span>
            <span>© 2026</span>
        </footer>

        <div v-if="activePanel" class="modal-overlay" @click.self="activePanel = null">
            <section class="modal">
                <button class="modal-close" @click="activePanel = null">
                    ×
                </button>

                <template v-if="activePanel === 'create'">
                    <div class="modal-eyebrow">НОВАЯ ИГРА / 01</div>
                    <h2>Создать комнату</h2>
                    <p class="modal-description">
                        Стань хозяином этого города.
                    </p>

                    <label class="field-label">ТВОЁ ИМЯ</label>
                    <input
                        v-model="createForm.nickname"
                        class="field-input"
                        placeholder="Например, Дон Корлеоне"
                        maxlength="30"
                    >

                    <label class="field-label">РЕЖИМ ИГРЫ</label>
                    <div class="mode-options">
                        <button
                            type="button"
                            :class="{ selected: createForm.mode === 'automatic' }"
                            @click="createForm.mode = 'automatic'"
                        >
                            <strong>Автоматический</strong>
                            <span>Ты играешь вместе со всеми</span>
                        </button>

                        <button
                            type="button"
                            :class="{ selected: createForm.mode === 'moderator' }"
                            @click="createForm.mode = 'moderator'"
                        >
                            <strong>С ведущим</strong>
                            <span>Ты управляешь игрой</span>
                        </button>
                    </div>

                    <label class="field-label">МАКСИМУМ ИГРОКОВ</label>
                    <select v-model.number="createForm.maxPlayers" class="field-input">
                        <option v-for="n in 16" :key="n + 4" :value="n + 4">
                            {{ n + 4 }} игроков
                        </option>
                    </select>

                    <p v-if="errorMessage" class="modal-notice error-message">
                        {{ errorMessage }}
                    </p>

                    <p v-if="successMessage" class="modal-notice">
                        {{ successMessage }}
                    </p>

                    <button
                        class="modal-submit"
                        :disabled="!createForm.nickname.trim() || loading"
                        @click="createRoom"
                    >
                        {{ loading ? 'Создаём комнату...' : 'Создать комнату' }}
                        <span v-if="!loading">↗</span>
                    </button>
                </template>

                <template v-else>
                    <div class="modal-eyebrow">ВОЗВРАЩЕНИЕ В ИГРУ / 02</div>
                    <h2>Войти в комнату</h2>
                    <p class="modal-description">
                        Введи код комнаты, который тебе прислали.
                    </p>

                    <label class="field-label">КОД КОМНАТЫ</label>
                    <input
                        v-model="joinForm.code"
                        class="field-input code-input"
                        placeholder="Например, CL0VZA"
                        maxlength="6"
                        @input="joinForm.code = joinForm.code.toUpperCase().replace(/[^A-Z0-9]/g, '')"
                    >

                    <label class="field-label">ТВОЁ ИМЯ</label>
                    <input
                        v-model="joinForm.nickname"
                        class="field-input"
                        placeholder="Как тебя называть?"
                        maxlength="30"
                    >

                    <p v-if="errorMessage" class="modal-notice error-message">
                        {{ errorMessage }}
                    </p>

                    <p v-if="successMessage" class="modal-notice">
                        {{ successMessage }}
                    </p>

                    <button
                        class="modal-submit"
                        :disabled="joinForm.code.length !== 6 || !joinForm.nickname.trim() || loading"
                        @click="joinRoom"
                    >
                        {{ loading ? 'Подключаемся...' : 'Присоединиться' }}
                        <span v-if="!loading">↗</span>
                    </button>
                </template>

                <p v-if="notice" class="modal-notice">{{ notice }}</p>
            </section>
        </div>
    </main>
</template>

<script setup>
import RoomLobby from './views/RoomLobby.vue';
import GameScreen from './views/GameScreen.vue';
import { ref } from 'vue';
import { roomService } from './services/roomService';

const roomCode = ref(sessionStorage.getItem('mafia_room_code') || '');
const isHost = ref(!!sessionStorage.getItem('mafia_host_token'));
const roomMode = ref(sessionStorage.getItem('mafia_room_mode') || 'automatic');
const gameActive = ref(false);
const roomActive = ref(
    !!roomCode.value &&
    (
        !!sessionStorage.getItem('mafia_player_token') ||
        !!sessionStorage.getItem('mafia_host_token')
    )
);

const activePanel = ref(null);
const notice = ref('');

const createForm = ref({
    nickname: '',
    mode: 'automatic',
    maxPlayers: 10,
});

const joinForm = ref({
    code: '',
    nickname: '',
});

const loading = ref(false);
const errorMessage = ref('');
const successMessage = ref('');

async function createRoom() {
    loading.value = true;
    errorMessage.value = '';
    successMessage.value = '';

    try {
        const result = await roomService.createRoom({
            host_nickname: createForm.value.nickname.trim(),
            mode: createForm.value.mode,
            settings: {
                max_players: createForm.value.maxPlayers,
            },
        });

        // Сохраняем информацию о комнате
        sessionStorage.setItem('mafia_room_code', result.room.code);
        sessionStorage.setItem('mafia_host_token', result.host_token);

        sessionStorage.setItem('mafia_room_mode', result.room.mode);
        roomMode.value = result.room.mode;

        // В автоматическом режиме создатель также является игроком
        if (result.player_token) {
            sessionStorage.setItem('mafia_player_token', result.player_token);
        }

        sessionStorage.setItem('mafia_nickname', createForm.value.nickname.trim());

        roomCode.value = result.room.code;
        isHost.value = true;
        roomActive.value = true;

        successMessage.value = `Комната ${result.room.code} успешно создана!`;

        console.log('Созданная комната:', result);

    } catch (error) {
        errorMessage.value =
            error.response?.data?.message ||
            'Не удалось создать комнату. Проверь подключение к серверу.';
    } finally {
        loading.value = false;
    }
}

async function joinRoom() {
    loading.value = true;
    errorMessage.value = '';
    successMessage.value = '';

    try {
        const code = joinForm.value.code.trim().toUpperCase();

        const result = await roomService.joinRoom(code, {
            nickname: joinForm.value.nickname.trim(),
        });

        sessionStorage.setItem('mafia_room_code', code);
        sessionStorage.setItem('mafia_player_token', result.player_token);
        sessionStorage.setItem('mafia_nickname', joinForm.value.nickname.trim());

        const roomResult = await roomService.getRoom(code);
        sessionStorage.setItem('mafia_room_mode', roomResult.room.mode);
        roomMode.value = roomResult.room.mode;

        roomCode.value = code;
        isHost.value = false;
        roomActive.value = true;

        successMessage.value = 'Ты успешно присоединился к комнате!';

        console.log('Присоединение к комнате:', result);

    } catch (error) {
        errorMessage.value =
            error.response?.data?.message ||
            'Не удалось присоединиться к комнате.';
    } finally {
        loading.value = false;
    }
}

function showNotice() {
    notice.value = 'Следующий шаг — подключение формы к Laravel API.';
}

function handleHostChanged(value) {
    isHost.value = value;
}

function handleLeftRoom() {
    roomActive.value = false;
    gameActive.value = false;
    roomCode.value = '';
    isHost.value = false;

    sessionStorage.removeItem('mafia_room_code');
    sessionStorage.removeItem('mafia_host_token');
    sessionStorage.removeItem('mafia_player_token');
    sessionStorage.removeItem('mafia_nickname');
    sessionStorage.removeItem('mafia_room_mode');
    roomMode.value = 'automatic';

    // Закрываем все модальные окна
    activePanel.value = null;

    // Очищаем сообщения
    errorMessage.value = '';
    successMessage.value = '';
    notice.value = '';

    // Сбрасываем данные формы входа
    joinForm.value = {
        code: '',
        nickname: '',
    };
}
</script>
