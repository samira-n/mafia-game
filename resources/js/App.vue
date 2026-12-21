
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
            <a href="/" class="logo">...</a>

            <div class="header-caption">...</div>

            <button class="profile-button" @click="activePanel = 'profile'">
                <img :src="profile.avatar" alt="Аватар профиля">
                <span>{{ profile.nickname || 'Мой профиль' }}</span>
            </button>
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
                    <span>5–12 ИГРОКОВ</span>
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

                <template v-if="activePanel === 'profile'">
                    <h2 class="modal-title">МОЙ ПРОФИЛЬ</h2>

                    <div class="profile-preview">
                        <img
                            :src="profile.avatar"
                            alt="Текущая аватарка"
                            @click="avatarPreviewOpen = true"
                        >
                    </div>

                    <div
                        v-if="avatarPreviewOpen"
                        class="avatar-lightbox"
                        @click.self="avatarPreviewOpen = false"
                    >
                        <button
                            class="avatar-lightbox-close"
                            @click="avatarPreviewOpen = false"
                        >
                            ×
                        </button>

                        <img :src="profile.avatar" alt="Увеличенная аватарка">
                    </div>

                    <label class="field-label">ВЫБЕРИ АВАТАР</label>

                    <div class="avatar-options">
                        <button
                            v-for="avatar in defaultAvatars"
                            :key="avatar.id"
                            type="button"
                            class="avatar-option"
                            :class="{ active: profile.avatar === avatar.src }"
                            @click="selectDefaultAvatar(avatar)"
                        >
                            <img :src="avatar.src" :alt="avatar.name">
                        </button>
                    </div>

                    <button class="upload-avatar-button" type="button" @click="openAvatarPicker">
                        Загрузить свою аватарку
                    </button>

                    <input
                        ref="avatarFileInput"
                        type="file"
                        accept="image/png,image/jpeg,image/webp"
                        hidden
                        @change="uploadAvatar"
                    >

                    <label class="field-label" for="profile-nickname">ОТОБРАЖАЕМОЕ ИМЯ</label>
                    <input
                        id="profile-nickname"
                        v-model="profile.nickname"
                        class="field-input"
                        type="text"
                        maxlength="20"
                        placeholder="Введи своё имя"
                        @input="profileChanged = true"
                    >

                    <p v-if="errorMessage" class="error-message">{{ errorMessage }}</p>
                    <p v-if="successMessage" class="success-message">{{ successMessage }}</p>

                    <button
                        class="primary-button"
                        type="button"
                        :disabled="!profile.nickname.trim()"
                        @click="saveProfile"
                    >
                        СОХРАНИТЬ
                    </button>
                </template>

                <template v-else-if="activePanel === 'create'">
                    <div class="modal-eyebrow">НОВАЯ ИГРА / 01</div>
                    <h2>Создать комнату</h2>
                    <p class="modal-description">
                        Стань хозяином этого города.
                    </p>

                    <div v-if="!profile.nickname.trim()" class="profile-required">
                        <p>Сначала настрой отображаемое имя в профиле.</p>
                        <button type="button" @click="activePanel = 'profile'">
                            ОТКРЫТЬ ПРОФИЛЬ →
                        </button>
                    </div>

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
                        <option v-for="n in 8" :key="n + 4" :value="n + 4">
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
                        :disabled="!profile.nickname.trim() || loading"
                        @click="createRoom"
                    >
                        {{ loading ? 'Создаём комнату...' : 'Создать комнату' }}
                        <span v-if="!loading">↗</span>
                    </button>
                </template>

                <template v-else-if="activePanel === 'join'">
                    <div class="modal-eyebrow">ВОЗВРАЩЕНИЕ В ИГРУ / 02</div>
                    <h2>Войти в комнату</h2>
                    <p class="modal-description">
                        Введи код комнаты, который тебе прислали.
                    </p>

                    <div v-if="!profile.nickname.trim()" class="profile-required">
                        <p>Сначала настрой отображаемое имя в профиле.</p>
                        <button type="button" @click="activePanel = 'profile'">
                            ОТКРЫТЬ ПРОФИЛЬ →
                        </button>
                    </div>

                    <label class="field-label">КОД КОМНАТЫ</label>
                    <input
                        v-model="joinForm.code"
                        class="field-input code-input"
                        placeholder="Например, CL0VZA"
                        maxlength="6"
                        @input="joinForm.code = joinForm.code.toUpperCase().replace(/[^A-Z0-9]/g, '')"
                    >

                    <p v-if="errorMessage" class="modal-notice error-message">
                        {{ errorMessage }}
                    </p>

                    <p v-if="successMessage" class="modal-notice">
                        {{ successMessage }}
                    </p>

                    <button
                        class="modal-submit"
                        :disabled="joinForm.code.length !== 6 || !profile.nickname.trim() || loading"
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

const avatarPreviewOpen = ref(false);

const defaultAvatars = [
    {
        id: 'male',
        name: 'Мужской',
        src: '/avatars/male.png',
    },
    {
        id: 'female',
        name: 'Женский',
        src: '/avatars/female.png',
    },
];

const savedProfile = JSON.parse(
    localStorage.getItem('mafia_profile') || 'null'
);

const profile = ref({
    nickname: savedProfile?.nickname || '',
    avatar: savedProfile?.avatar || '/avatars/male.png',
});

const avatarFileInput = ref(null);

const profileChanged = ref(false);

function saveProfile() {
    if (!profile.value.nickname.trim()) {
        errorMessage.value = 'Введите отображаемое имя.';
        return;
    }

    localStorage.setItem('mafia_profile', JSON.stringify({
        nickname: profile.value.nickname.trim(),
        avatar: profile.value.avatar,
    }));

    profile.value.nickname = profile.value.nickname.trim();
    profileChanged.value = false;
    errorMessage.value = '';
    successMessage.value = 'Профиль успешно сохранён!';
}

function selectDefaultAvatar(avatar) {
    profile.value.avatar = avatar.src;
    profileChanged.value = true;
}

function openAvatarPicker() {
    avatarFileInput.value?.click();
}

function uploadAvatar(event) {
    const file = event.target.files?.[0];

    if (!file) return;

    if (!['image/png', 'image/jpeg', 'image/webp'].includes(file.type)) {
        errorMessage.value = 'Выберите изображение PNG, JPG или WEBP.';
        event.target.value = '';
        return;
    }

    if (file.size > 2 * 1024 * 1024) {
        errorMessage.value = 'Размер изображения не должен превышать 2 МБ.';
        event.target.value = '';
        return;
    }

    const reader = new FileReader();

    reader.onload = () => {
        profile.value.avatar = reader.result;
        profileChanged.value = true;
        errorMessage.value = '';
    };

    reader.readAsDataURL(file);
    event.target.value = '';
}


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
            host_nickname: profile.value.nickname.trim(),
            avatar: profile.value.avatar,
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

        sessionStorage.setItem('mafia_nickname', profile.value.nickname.trim());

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
            nickname: profile.value.nickname.trim(),
            avatar: profile.value.avatar,
        });

        sessionStorage.setItem('mafia_room_code', code);
        sessionStorage.setItem('mafia_player_token', result.player_token);
        sessionStorage.setItem('mafia_nickname', profile.value.nickname.trim());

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

<style scoped>
.profile-button {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 7px 14px 7px 7px;
    border: 1px solid rgba(255, 255, 255, 0.12);
    border-radius: 40px;
    background: rgba(255, 255, 255, 0.04);
    color: #eee;
    cursor: pointer;
    font: inherit;
    transition: 0.25s ease;
}

.profile-button:hover {
    background: rgba(255, 255, 255, 0.09);
    border-color: rgba(190, 150, 100, 0.6);
}

.profile-button img {
    width: 38px;
    height: 38px;
    object-fit: cover;
    border-radius: 50%;
}

.profile-button span {
    font-size: 12px;
    letter-spacing: 0.5px;
}

.profile-preview {
    display: flex;
    justify-content: center;
    margin: 20px 0;
}

.profile-preview img {
    width: 120px;
    height: 120px;
    object-fit: cover;
    border-radius: 8px;
    border: 2px solid rgba(190, 150, 100, 0.7);
}

.avatar-options {
    display: flex;
    gap: 12px;
    margin: 12px 0 18px;
}

.avatar-option {
    width: 76px;
    height: 76px;
    padding: 3px;
    overflow: hidden;
    cursor: pointer;
    background: transparent;
    border: 2px solid rgba(255, 255, 255, 0.15);
    border-radius: 6px;
    transition: 0.2s ease;
}

.avatar-option:hover,
.avatar-option.active {
    border-color: #bd9569;
}

.avatar-option img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    border-radius: 3px;
}

.upload-avatar-button {
    width: 100%;
    padding: 12px;
    margin-bottom: 22px;
    color: #bd9569;
    background: transparent;
    border: 1px dashed rgba(189, 149, 105, 0.5);
    cursor: pointer;
    font: inherit;
    font-size: 12px;
    transition: 0.2s ease;
}

.upload-avatar-button:hover {
    background: rgba(189, 149, 105, 0.08);
}

.profile-preview + .field-label {
    display: block;
}

.modal .primary-button {
    width: 100%;
    margin-top: 20px;
    padding: 15px;
    color: #171411;
    background: #bd9569;
    border: none;
    cursor: pointer;
    font: inherit;
    font-weight: 700;
    letter-spacing: 1px;
    transition: 0.2s ease;
}

.modal .primary-button:hover {
    background: #d2ad82;
}

.modal .primary-button:disabled {
    opacity: 0.4;
    cursor: not-allowed;
}

@media (max-width: 600px) {
    .profile-button span {
        display: none;
    }

    .profile-button {
        padding: 5px;
    }

    .profile-button img {
        width: 34px;
        height: 34px;
    }
}

/* Окно профиля */
.modal:has(.profile-preview) {
    width: min(520px, calc(100vw - 32px));
}

/* Крупная аватарка */
.profile-preview img {
    width: 170px;
    height: 170px;
    object-fit: cover;
    border-radius: 4px;
    border: 1px solid rgba(189, 149, 105, 0.7);
    cursor: zoom-in;
    transition: 0.2s ease;
}

.profile-preview img:hover {
    border-color: #d2ad82;
}

/* Более строгие формы */
.avatar-option {
    border-radius: 3px;
}

.avatar-option img {
    border-radius: 1px;
}

.profile-button {
    border-radius: 5px;
}

.profile-button img {
    border-radius: 3px;
}

.avatar-lightbox {
    position: fixed;
    inset: 0;
    z-index: 1000;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 24px;
    background: rgba(0, 0, 0, 0.92);
    cursor: zoom-out;
}

.avatar-lightbox img {
    display: block;
    max-width: min(80vw, 600px);
    max-height: 85vh;
    width: auto;
    height: auto;
    object-fit: contain;
    border: 1px solid rgba(189, 149, 105, 0.7);
    border-radius: 3px;
}

.avatar-lightbox-close {
    position: absolute;
    top: 24px;
    right: 30px;
    color: #eee;
    background: transparent;
    border: none;
    font-size: 36px;
    cursor: pointer;
}

.profile-required {
    margin: 20px 0;
    padding: 14px;
    border-left: 2px solid #bd9569;
    background: rgba(189, 149, 105, 0.06);
}

.profile-required p {
    margin: 0 0 10px;
    color: #b8afa4;
    font-size: 13px;
    line-height: 1.5;
}

.profile-required button {
    padding: 0;
    color: #bd9569;
    background: transparent;
    border: none;
    cursor: pointer;
    font-size: 11px;
    letter-spacing: 1px;
}

.profile-required button:hover {
    color: #d2ad82;
}
</style>
