<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue';
import { gameService } from '../services/gameService';

const props = defineProps({
    roomCode: {
        type: String,
        required: true,
    },
    isHost: {
        type: Boolean,
        default: false,
    },
    roomMode: {
        type: String,
        default: 'automatic',
    },
});

const playerToken = () => sessionStorage.getItem('mafia_player_token');
const hostToken = () => sessionStorage.getItem('mafia_host_token');

// Ведущий без токена игрока — это модератор.
const isModerator = computed(() =>
    props.isHost && props.roomMode === 'moderator'
);

const game = ref(null);
const myRole = ref(null);
const players = ref([]);
const loading = ref(true);
const error = ref('');

const mafiaMeeting = ref(null);
const mafiaProposal = ref(null);
const mafiaMembers = ref([]);

const selectedTargetId = ref(null);
const mafiaActionLoading = ref(false);
const mafiaMessage = ref('');
const mafiaError = ref('');

let pollingTimer = null;

const roleNames = {
    mafia: 'Мафия',
    don: 'Дон',
    doctor: 'Доктор',
    commissioner: 'Комиссар',
    citizen: 'Мирный житель',
};

const phaseNames = {
    night: 'Ночь',
    voting: 'Голосование',
};

const nightStepNames = {
    mafia: 'Ход мафии',
    doctor: 'Ход доктора',
    commissioner: 'Ход комиссара',
};

const roleName = computed(() => {
    if (!myRole.value) return 'Не определена';

    return roleNames[myRole.value.role] || myRole.value.role;
});

const phaseName = computed(() => {
    if (!game.value) return '';

    return phaseNames[game.value.phase] || game.value.phase;
});

const nightStepName = computed(() => {
    if (!game.value || !game.value.night_step) return '';

    return nightStepNames[game.value.night_step] || game.value.night_step;
});

const isAlive = computed(() => {
    return myRole.value?.is_alive ?? true;
});

const winnerName = computed(() => {
    if (!game.value?.winner) return '';

    return game.value.winner === 'mafia' ? 'Мафия' : 'Мирные жители';
});

const isMafia = computed(() => {
    return !isModerator.value &&
        myRole.value?.team === 'mafia' &&
        isAlive.value;
});

const currentPlayer = computed(() => {
    const nickname = sessionStorage.getItem('mafia_nickname');

    return players.value.find(
        player => player.nickname === nickname
    );
});

const isProposalAuthor = computed(() => {
    return mafiaProposal.value &&
        currentPlayer.value &&
        Number(mafiaProposal.value.proposer_id) === Number(currentPlayer.value.id);
});

const hasResponded = computed(() => {
    if (!mafiaProposal.value || !currentPlayer.value) {
        return false;
    }

    return mafiaProposal.value.responses?.some(
        response => Number(response.game_player_id) === Number(currentPlayer.value.id)
    ) ?? false;
});

const canRespondToProposal = computed(() => {
    return isMafia.value &&
        mafiaProposal.value?.status === 'pending' &&
        !isProposalAuthor.value &&
        !hasResponded.value;
});

const availableTargets = computed(() => {
    const mafiaIds = mafiaMembers.value.map(member =>
        Number(member.id)
    );

    return players.value.filter(player =>
        player.is_alive &&
        !mafiaIds.includes(Number(player.id))
    );
});

async function fetchGame() {
    try {
        error.value = '';

        let result;

        if (isModerator.value) {
            result = await gameService.getHostGame(
            props.roomCode,
            hostToken()
        );

            const gameData = result.game ?? result;

            game.value = gameData;
            players.value = gameData.players ?? [];
        } else {
            result = await gameService.getGame(
                props.roomCode,
                playerToken()
            );

            const gameData = result.game ?? result;

            game.value = gameData;
            players.value = gameData.players ?? [];

            // Получаем личную роль, пока игра активна.
            if (gameData.status === 'active' && !myRole.value) {
                const roleResult = await gameService.getMyRole(
                    props.roomCode,
                    playerToken()
                );

                myRole.value = roleResult.player ?? null;
            }

            // Загружаем состояние совещания, если текущий игрок — мафия.
            if (
                myRole.value?.team === 'mafia' &&
                myRole.value?.is_alive &&
                gameData.status === 'active' &&
                gameData.phase === 'night'
            ) {
                const meetingResult = await gameService.getMafiaMeeting(
                    props.roomCode,
                    playerToken()
                );

                mafiaMembers.value = meetingResult.mafia_members ?? [];
                mafiaMeeting.value = meetingResult.meeting ?? null;
                mafiaProposal.value = meetingResult.proposal ?? null;
            }
        }
    } catch (err) {
        console.error('Ошибка загрузки игры:', err);

        error.value =
            err.response?.data?.message ||
            'Не удалось загрузить состояние игры.';
    } finally {
        loading.value = false;
    }
}

async function submitMafiaProposal() {
    if (!selectedTargetId.value) {
        mafiaError.value = 'Выберите игрока.';
        return;
    }

    mafiaActionLoading.value = true;
    mafiaError.value = '';
    mafiaMessage.value = '';

    try {
        await gameService.proposeMafiaTarget(
            props.roomCode,
            selectedTargetId.value
        );

        mafiaMessage.value = 'Предложение отправлено.';
        selectedTargetId.value = null;

        await fetchGame();
    } catch (err) {
        mafiaError.value =
            err.response?.data?.message ||
            err.response?.data?.errors?.target?.[0] ||
            'Не удалось отправить предложение.';
    } finally {
        mafiaActionLoading.value = false;
    }
}

async function submitNoKillProposal() {
    mafiaActionLoading.value = true;
    mafiaError.value = '';
    mafiaMessage.value = '';

    try {
        await gameService.proposeNoKill(props.roomCode);

        mafiaMessage.value = 'Предложение не убивать отправлено.';

        await fetchGame();
    } catch (err) {
        mafiaError.value =
            err.response?.data?.message ||
            'Не удалось отправить предложение.';
    } finally {
        mafiaActionLoading.value = false;
    }
}

async function respondToMafiaProposal(responseValue) {
    if (!mafiaProposal.value) return;

    mafiaActionLoading.value = true;
    mafiaError.value = '';
    mafiaMessage.value = '';

    try {
        await gameService.respondToProposal(
            props.roomCode,
            mafiaProposal.value.id,
            responseValue
        );

        mafiaMessage.value = 'Ваш ответ сохранён.';

        await fetchGame();
    } catch (err) {
        mafiaError.value =
            err.response?.data?.message ||
            'Не удалось сохранить ответ.';
    } finally {
        mafiaActionLoading.value = false;
    }
}

onMounted(async () => {
    await fetchGame();

    pollingTimer = setInterval(fetchGame, 5000);
});

onUnmounted(() => {
    if (pollingTimer) {
        clearInterval(pollingTimer);
    }
});
</script>

<template>
    <div class="game-screen">
        <header class="game-header">
            <div class="brand">
                <span class="brand-mark">M</span>
                <span>LA FAMIGLIA</span>
            </div>

            <div class="room-info">
                <span>КОМНАТА</span>
                <strong>{{ roomCode }}</strong>
            </div>
        </header>

        <main class="game-content">
            <div v-if="loading" class="message">
                Загружаем игру...
            </div>

            <div v-else-if="error" class="message error">
                {{ error }}
                <button @click="fetchGame">Повторить</button>
            </div>

            <template v-else-if="game">
                <section class="game-heading">
                    <p class="eyebrow">ГОРОД ЗАСЫПАЕТ</p>

                    <h1>
                        {{ game.status === 'finished'
                            ? 'Игра окончена'
                            : phaseName
                        }}
                    </h1>

                    <p v-if="game.status === 'finished'" class="phase-description">
                        Победили: {{ winnerName }}
                    </p>

                    <p v-else class="phase-description">
                        {{ game.phase === 'night'
                            ? nightStepName
                            : 'Город решает, кто покинет игру'
                        }}
                    </p>
                </section>

                <section class="game-stats">
                    <div class="stat-card">
                        <span>РАУНД</span>
                        <strong>{{ game.round }}</strong>
                    </div>

                    <div class="stat-card">
                        <span>ИГРОКОВ</span>
                        <strong>{{ players.length }}</strong>
                    </div>

                    <div class="stat-card">
                        <span>В ИГРЕ</span>
                        <strong>
                            {{ players.filter(player => player.is_alive).length }}
                        </strong>
                    </div>
                </section>

                <section v-if="isModerator" class="moderator-notice">
                    <span class="notice-icon">✦</span>
                    Вы играете в режиме модератора. Вам доступны роли всех участников.
                </section>

                <section v-else class="role-card">
                    <p class="eyebrow">ВАША РОЛЬ</p>

                    <h2>{{ roleName }}</h2>

                    <p v-if="!isAlive" class="dead-label">
                        Вы выбыли из игры
                    </p>

                    <p v-else class="role-description">
                        Ваша роль — ваша главная тайна. Не раскрывайте её раньше времени.
                    </p>
                </section>

                <section class="players-section">
                    <div class="section-heading">
                        <h2>Участники игры</h2>
                        <span>{{ players.length }} игроков</span>
                    </div>

                    <div class="players-list">
                        <div
                            v-for="(player, index) in players"
                            :key="player.id"
                            class="player-row"
                            :class="{ 'player-dead': !player.is_alive }"
                        >
                            <div class="player-number">
                                {{ String(index + 1).padStart(2, '0') }}
                            </div>

                            <div class="player-details">
                                <strong>{{ player.nickname }}</strong>
                                <span>
                                    {{ player.is_alive ? 'В игре' : 'Выбыл' }}
                                </span>
                            </div>

                            <div class="player-role" v-if="isModerator">
                                {{ roleNames[player.role] || player.role || '—' }}
                            </div>

                            <div
                                class="player-status"
                                :class="{ dead: !player.is_alive }"
                            >
                                {{ player.is_alive ? '●' : '✕' }}
                            </div>
                        </div>
                    </div>
                </section>

                <!-- Панель мафии -->
                <section
                    v-if="isMafia && game.phase === 'night' && game.night_step === 'mafia'"
                    class="mafia-panel"
                >
                    <div class="mafia-panel-header">
                        <p class="eyebrow">СЕКРЕТНОЕ СОВЕЩАНИЕ</p>
                        <h2>Семья принимает решение</h2>
                        <p>Выберите следующую жертву или предложите пропустить убийство.</p>
                    </div>

                    <!-- Союзники -->
                    <div class="mafia-members">
                        <h3>Ваша семья</h3>

                        <div class="mafia-members-list">
                            <div
                                v-for="member in mafiaMembers"
                                :key="member.id"
                                class="mafia-member"
                            >
                                <span class="member-icon">♠</span>
                                {{ member.nickname }}
                                <span
                                    v-if="Number(member.id) === Number(currentPlayer?.id)"
                                    class="you-label"
                                >
                                    ВЫ
                                </span>
                            </div>
                        </div>
                    </div>

                    <!-- Таймер -->
                    <div class="meeting-timer">
                        <span>ОСТАЛОСЬ ВРЕМЕНИ</span>
                        <strong>{{ mafiaMeeting?.remaining_seconds ?? 0 }} сек.</strong>
                    </div>

                    <!-- Предложение ещё не создано -->
                    <div
                        v-if="!mafiaProposal && mafiaMeeting?.status === 'open'"
                        class="mafia-proposal-form"
                    >
                        <h3>Кого устраним этой ночью?</h3>

                        <div class="target-list">
                            <button
                                v-for="player in availableTargets"
                                :key="player.id"
                                type="button"
                                class="target-button"
                                :class="{ selected: selectedTargetId === player.id }"
                                @click="selectedTargetId = player.id"
                            >
                                <span>{{ player.nickname }}</span>
                                <span v-if="selectedTargetId === player.id">✓</span>
                            </button>
                        </div>

                        <div class="mafia-actions">
                            <button
                                class="mafia-button primary"
                                :disabled="!selectedTargetId || mafiaActionLoading"
                                @click="submitMafiaProposal"
                            >
                                Предложить убийство
                            </button>

                            <button
                                class="mafia-button secondary"
                                :disabled="mafiaActionLoading"
                                @click="submitNoKillProposal"
                            >
                                Никого не убивать
                            </button>
                        </div>
                    </div>

                    <!-- Существующее предложение -->
                    <div v-if="mafiaProposal" class="current-proposal">
                        <p class="eyebrow">ТЕКУЩЕЕ ПРЕДЛОЖЕНИЕ</p>

                        <h3>
                            {{ mafiaProposal.proposal_type === 'no_kill'
                                ? 'Пропустить убийство'
                                : `Устранить: ${mafiaProposal.target?.nickname ?? 'Игрок'}`
                            }}
                        </h3>

                        <p class="proposal-author">
                            Инициатор: {{ mafiaProposal.proposer?.nickname }}
                        </p>

                        <div class="proposal-status">
                            Статус:
                            {{
                                mafiaProposal.status === 'pending'
                                    ? 'Ожидает решения'
                                    : mafiaProposal.status === 'accepted'
                                        ? 'Принято'
                                        : 'Отклонено'
                            }}
                        </div>

                        <div class="responses-list">
                            <div
                                v-for="response in mafiaProposal.responses"
                                :key="response.game_player_id"
                                class="response-row"
                            >
                                <span>{{ response.nickname }}</span>

                                <span
                                    :class="response.response === 'confirm'
                                        ? 'response-confirm'
                                        : 'response-reject'"
                                >
                                    {{ response.response === 'confirm'
                                        ? 'Согласен'
                                        : 'Против'
                                    }}
                                </span>
                            </div>
                        </div>

                        <div v-if="isProposalAuthor" class="waiting-message">
                            Вы инициатор предложения. Ожидаем решения остальных участников.
                        </div>

                        <div v-else-if="canRespondToProposal" class="mafia-actions">
                            <button
                                class="mafia-button primary"
                                :disabled="mafiaActionLoading"
                                @click="respondToMafiaProposal('confirm')"
                            >
                                Согласиться
                            </button>

                            <button
                                class="mafia-button secondary"
                                :disabled="mafiaActionLoading"
                                @click="respondToMafiaProposal('reject')"
                            >
                                Отклонить
                            </button>
                        </div>

                        <div v-else-if="hasResponded" class="waiting-message">
                            Ваш ответ уже сохранён. Ожидаем остальных участников.
                        </div>
                    </div>

                    <p v-if="mafiaMessage" class="mafia-message">
                        {{ mafiaMessage }}
                    </p>

                    <p v-if="mafiaError" class="mafia-error">
                        {{ mafiaError }}
                    </p>
                </section>

                <section
                    v-if="!isModerator && game.status === 'active'"
                    class="action-placeholder"
                >
                    <p class="eyebrow">ВАШ ХОД</p>
                    <h2>Время принимать решения</h2>
                    <p>
                        Здесь появятся действия, доступные вашей роли на текущем этапе игры.
                    </p>
                </section>
            </template>
        </main>
    </div>
</template>

<style scoped>
.game-screen {
    min-height: 100vh;
    background:
        radial-gradient(ellipse at 50% 0%, rgba(105, 23, 35, 0.22), transparent 55%),
        #100d0e;
    color: #f2e9df;
    font-family: Arial, sans-serif;
    padding-bottom: 60px;
}

.game-header {
    height: 76px;
    padding: 0 6%;
    display: flex;
    align-items: center;
    justify-content: space-between;
    border-bottom: 1px solid rgba(201, 164, 104, 0.16);
}

.brand {
    display: flex;
    align-items: center;
    gap: 12px;
    color: #d5b477;
    letter-spacing: 3px;
    font-size: 13px;
    font-weight: 700;
}

.brand-mark {
    width: 34px;
    height: 34px;
    display: grid;
    place-items: center;
    border: 1px solid #a77d45;
    color: #d5b477;
    font-family: Georgia, serif;
    font-size: 20px;
}

.room-info {
    display: flex;
    align-items: center;
    gap: 12px;
    font-size: 11px;
    letter-spacing: 2px;
    color: #8d817a;
}

.room-info strong {
    color: #d5b477;
    font-size: 14px;
}

.game-content {
    width: min(900px, 90%);
    margin: 0 auto;
}

.game-heading {
    text-align: center;
    padding: 65px 0 35px;
}

.eyebrow {
    color: #b58b54;
    font-size: 10px;
    letter-spacing: 4px;
    font-weight: 700;
}

.game-heading h1 {
    margin: 15px 0 10px;
    font-family: Georgia, serif;
    font-size: clamp(38px, 7vw, 64px);
    font-weight: 400;
    text-transform: uppercase;
}

.phase-description {
    color: #a99c92;
    font-size: 14px;
}

.game-stats {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 12px;
    margin-bottom: 25px;
}

.stat-card {
    padding: 20px;
    text-align: center;
    background: #191415;
    border: 1px solid rgba(201, 164, 104, 0.16);
}

.stat-card span {
    display: block;
    color: #897b73;
    font-size: 10px;
    letter-spacing: 2px;
}

.stat-card strong {
    display: block;
    margin-top: 10px;
    color: #d5b477;
    font-family: Georgia, serif;
    font-size: 30px;
    font-weight: 400;
}

.role-card {
    padding: 35px 20px;
    margin-bottom: 35px;
    text-align: center;
    background: linear-gradient(135deg, #281719, #171112);
    border: 1px solid rgba(181, 139, 84, 0.35);
}

.role-card h2 {
    margin: 15px 0 10px;
    color: #d5b477;
    font-family: Georgia, serif;
    font-size: 36px;
    font-weight: 400;
}

.role-description,
.dead-label {
    color: #a99c92;
    font-size: 13px;
}

.dead-label {
    color: #d27b7b;
}

.moderator-notice {
    padding: 18px 20px;
    margin-bottom: 35px;
    background: #1c1713;
    border: 1px solid rgba(181, 139, 84, 0.3);
    color: #c8b99f;
    font-size: 13px;
    line-height: 1.6;
}

.notice-icon {
    color: #d5b477;
    margin-right: 8px;
}

.players-section {
    margin-top: 35px;
}

.section-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 15px;
}

.section-heading h2 {
    font-family: Georgia, serif;
    font-size: 25px;
    font-weight: 400;
}

.section-heading span {
    color: #897b73;
    font-size: 12px;
}

.players-list {
    border-top: 1px solid rgba(201, 164, 104, 0.18);
}

.player-row {
    min-height: 68px;
    display: flex;
    align-items: center;
    gap: 18px;
    padding: 12px 15px;
    border-bottom: 1px solid rgba(201, 164, 104, 0.12);
}

.player-number {
    color: #9c7545;
    font-family: Georgia, serif;
    font-size: 18px;
}

.player-details {
    display: flex;
    flex: 1;
    flex-direction: column;
    gap: 5px;
}

.player-details strong {
    font-size: 14px;
    font-weight: 500;
}

.player-details span {
    color: #8d817a;
    font-size: 11px;
}

.player-role {
    color: #d5b477;
    font-size: 12px;
}

.player-status {
    color: #8da77d;
    font-size: 12px;
}

.player-status.dead {
    color: #a15b5b;
}

.player-dead .player-details strong {
    color: #766d69;
    text-decoration: line-through;
}

.action-placeholder {
    margin-top: 35px;
    padding: 30px;
    text-align: center;
    background: #191415;
    border: 1px solid rgba(201, 164, 104, 0.16);
}

.action-placeholder h2 {
    margin: 12px 0;
    font-family: Georgia, serif;
    font-size: 25px;
    font-weight: 400;
}

.action-placeholder p:last-child {
    color: #a99c92;
    font-size: 13px;
    line-height: 1.6;
}

.message {
    padding: 60px 20px;
    text-align: center;
    color: #c8b99f;
}

.message.error {
    color: #d27b7b;
}

.message button {
    display: block;
    margin: 18px auto 0;
    padding: 10px 20px;
    background: #6d2830;
    border: none;
    color: white;
    cursor: pointer;
}

@media (max-width: 600px) {
    .game-header {
        padding: 0 5%;
    }

    .brand {
        font-size: 10px;
        letter-spacing: 2px;
    }

    .game-heading {
        padding-top: 45px;
    }

    .stat-card {
        padding: 15px 8px;
    }

    .player-row {
        gap: 12px;
        padding: 12px 8px;
    }

    .player-role {
        max-width: 100px;
        text-align: right;
    }
}

.mafia-panel {
    margin-top: 35px;
    padding: 30px;
    background: linear-gradient(145deg, #261517, #171112);
    border: 1px solid rgba(181, 139, 84, 0.4);
}

.mafia-panel-header {
    text-align: center;
    margin-bottom: 30px;
}

.mafia-panel-header h2 {
    margin: 12px 0;
    font-family: Georgia, serif;
    font-size: 30px;
    font-weight: 400;
    color: #d5b477;
}

.mafia-panel-header > p:last-child {
    color: #a99c92;
    font-size: 13px;
}

.mafia-members {
    margin-bottom: 25px;
}

.mafia-members h3,
.mafia-proposal-form h3 {
    font-family: Georgia, serif;
    font-size: 21px;
    font-weight: 400;
    margin-bottom: 15px;
}

.mafia-members-list {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
}

.mafia-member {
    display: flex;
    align-items: center;
    gap: 9px;
    padding: 10px 14px;
    background: #171112;
    border: 1px solid rgba(181, 139, 84, 0.2);
    font-size: 12px;
}

.member-icon {
    color: #d5b477;
}

.you-label {
    color: #d5b477;
    font-size: 9px;
    letter-spacing: 1px;
}

.meeting-timer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 18px 0;
    margin-bottom: 25px;
    border-top: 1px solid rgba(181, 139, 84, 0.2);
    border-bottom: 1px solid rgba(181, 139, 84, 0.2);
}

.meeting-timer span {
    color: #897b73;
    font-size: 10px;
    letter-spacing: 2px;
}

.meeting-timer strong {
    color: #d5b477;
    font-size: 22px;
}

.target-list {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 10px;
    margin: 20px 0;
}

.target-button {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 14px;
    background: #171112;
    border: 1px solid rgba(181, 139, 84, 0.2);
    color: #f2e9df;
    cursor: pointer;
    text-align: left;
}

.target-button:hover,
.target-button.selected {
    border-color: #b58b54;
    background: #30201d;
}

.target-button.selected {
    color: #d5b477;
}

.mafia-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    margin-top: 20px;
}

.mafia-button {
    flex: 1;
    min-height: 46px;
    padding: 12px 18px;
    cursor: pointer;
    font-size: 12px;
    letter-spacing: 0.5px;
    transition: 0.2s;
}

.mafia-button.primary {
    background: #762d36;
    border: 1px solid #9a4650;
    color: white;
}

.mafia-button.primary:hover:not(:disabled) {
    background: #903a45;
}

.mafia-button.secondary {
    background: transparent;
    border: 1px solid rgba(181, 139, 84, 0.45);
    color: #d5b477;
}

.mafia-button.secondary:hover:not(:disabled) {
    background: rgba(181, 139, 84, 0.1);
}

.mafia-button:disabled {
    opacity: 0.4;
    cursor: not-allowed;
}

.current-proposal {
    padding: 22px;
    background: #171112;
    border: 1px solid rgba(181, 139, 84, 0.25);
}

.current-proposal h3 {
    margin: 12px 0;
    color: #d5b477;
    font-family: Georgia, serif;
    font-size: 25px;
    font-weight: 400;
}

.proposal-author {
    color: #a99c92;
    font-size: 12px;
}

.proposal-status {
    margin-top: 18px;
    color: #d5b477;
    font-size: 12px;
}

.responses-list {
    margin-top: 15px;
}

.response-row {
    display: flex;
    justify-content: space-between;
    padding: 12px 0;
    border-bottom: 1px solid rgba(181, 139, 84, 0.12);
    font-size: 12px;
}

.response-confirm {
    color: #91aa7c;
}

.response-reject {
    color: #d27b7b;
}

.waiting-message {
    margin-top: 20px;
    padding: 15px;
    background: rgba(181, 139, 84, 0.08);
    color: #c8b99f;
    font-size: 12px;
    line-height: 1.6;
}

.mafia-message {
    margin-top: 15px;
    color: #91aa7c;
    font-size: 12px;
}

.mafia-error {
    margin-top: 15px;
    color: #d27b7b;
    font-size: 12px;
}

@media (max-width: 600px) {
    .mafia-panel {
        padding: 20px 15px;
    }

    .target-list {
        grid-template-columns: 1fr;
    }

    .mafia-actions {
        flex-direction: column;
    }

    .mafia-panel-header h2 {
        font-size: 25px;
    }
}
</style>