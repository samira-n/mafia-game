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

const emit = defineEmits(['left-room', 'host-changed']);

async function leaveRoom() {
    const isModeratorHost =
        props.isHost && props.roomMode === 'moderator';

    const message = isModeratorHost
        ? 'Вы действительно хотите покинуть игру? Комната будет полностью удалена, а все игроки вернутся на главную страницу.'
        : 'Вы действительно хотите покинуть комнату?';

    const confirmed = window.confirm(message);

    if (!confirmed) return;

    try {
        if (isModeratorHost) {
            await gameService.leaveHost(
                props.roomCode,
                hostToken()
            );
        } else {
            await gameService.leaveRoom(
                props.roomCode,
                playerToken()
            );
        }

        emit('left-room');
    } catch (error) {
        console.error('Ошибка выхода из комнаты:', error);

        alert(
            error.response?.data?.message ||
            'Не удалось покинуть комнату. Попробуйте ещё раз.'
        );
    }
}

const playerToken = () => sessionStorage.getItem('mafia_player_token');
const hostToken = () => sessionStorage.getItem('mafia_host_token');

// Ведущий без токена игрока — это модератор.
const isModerator = computed(() =>
    props.isHost && props.roomMode === 'moderator'
);

const game = ref(null);
const myRole = ref(null);
const players = ref([]);
const host = ref(null);

// Серверное время начала текущего перехода.
const transitionStartedAt = ref(null);

const visiblePlayers = computed(() =>
    players.value.filter(player => !player.left_at)
);

const playerPositions = computed(() => {
    const count = visiblePlayers.value.length;
    const topCount = Math.ceil(count / 2);

    return visiblePlayers.value.map((player, index) => {
        const isTop = index < topCount;

        const rowIndex = isTop
            ? index
            : index - topCount;

        const rowCount = isTop
            ? topCount
            : count - topCount;

        const left = rowCount === 1
            ? 50
            : 25 + (rowIndex * 50) / (rowCount - 1);

        return {
            top: isTop ? '-10%' : '110%',
            left: `${left}%`,
        };
    });
});

const loading = ref(true);
const error = ref('');

const mafiaMeeting = ref(null);
const mafiaProposal = ref(null);
const mafiaMembers = ref([]);

// Состояние доктора
const doctorState = ref(null);
const doctorActionLoading = ref(false);
const doctorError = ref('');
const doctorMessage = ref('');

// Состояние комиссара
const commissionerState = ref(null);
const commissionerActionLoading = ref(false);
const commissionerError = ref('');
const commissionerMessage = ref('');

// Состояние дневного голосования
const votingLoading = ref(false);
const votingError = ref('');
const votingMessage = ref('');
const selectedVoteTargetId = ref(null);
const votingState = ref(null);

const selectedTargetId = ref(null);
const doctorSelectedTargetId = ref(null);
const commissionerSelectedTargetId = ref(null);
const mafiaActionLoading = ref(false);
const mafiaMessage = ref('');
const mafiaError = ref('');

// Управление паузой игры
const pauseLoading = ref(false);
const pauseError = ref('');

let pollingTimer = null;

let clockTimer = null;
const currentTime = ref(Date.now());
const serverTimeOffset = ref(0);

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

const roundLabel = computed(() => {
    if (!game.value?.round) return '';

    return `РАУНД ${game.value.round}`;
});

const transitionScene = computed(() => {
    console.log('TRANSITION DEBUG', {
        transitionStartedAt: transitionStartedAt.value,
        currentTime: currentTime.value,
        elapsed: currentTime.value - new Date(transitionStartedAt.value).getTime(),
        phase: game.value?.phase,
        nightStep: game.value?.night_step,
    });
    if (!game.value || !transitionStartedAt.value) {
        return null;
    }

    const startedAt = new Date(transitionStartedAt.value).getTime();

    if (Number.isNaN(startedAt)) {
        return null;
    }

    const elapsed =
        currentTime.value + serverTimeOffset.value - startedAt;
    const stageDuration = 3000;
    const totalDuration = stageDuration * 2;

    if (elapsed < 0 || elapsed >= totalDuration) {
        return null;
    }

    const step = game.value.night_step;

    let messages = [];

    if (game.value.phase === 'night') {
        if (step === 'mafia') {
            messages = [
                'ГОРОД ЗАСЫПАЕТ... ПРОСЫПАЕТСЯ МАФИЯ',
                'ХОД МАФИИ',
            ];
        } else if (step === 'doctor') {
            messages = [
                'МАФИЯ СДЕЛАЛА ХОД',
                'ХОД ДОКТОРА',
            ];
        } else if (step === 'commissioner') {
            messages = [
                'ДОКТОР СДЕЛАЛ ХОД',
                'ХОД КОМИССАРА',
            ];
        }
    } else if (game.value.phase === 'voting') {
        messages = [
            'КОМИССАР СДЕЛАЛ ХОД',
            'ГОРОД ПРОСЫПАЕТСЯ',
        ];
    }

    if (messages.length === 0) {
        return null;
    }

    const stage = Math.floor(elapsed / stageDuration);
    const stageElapsed = elapsed % stageDuration;

    return {
        message: messages[stage],
        round: roundLabel.value,
        opacity: Math.min(
            stageElapsed / 500,
            (stageDuration - stageElapsed) / 500,
            1
        ),
    };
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

// Предварительный голос текущего игрока.
const myVote = computed(() =>
    votingState.value?.votes?.find(
        vote => Number(vote.voter_id) === Number(currentPlayer.value?.id)
    ) ?? null
);

// Можно ли менять или подтверждать свой выбор.
const canEditVote = computed(() =>
    isAlive.value &&
    game.value?.phase === 'voting' &&
    !myVote.value?.is_confirmed
);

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

    return visiblePlayers.value.filter(player =>
        player.is_alive &&
        !mafiaIds.includes(Number(player.id))
    );
});

// Игроки, которых доктор может выбрать для лечения.
const doctorTargets = computed(() =>
    visiblePlayers.value.filter(player => player.is_alive)
);

// Игроки, которых комиссар может проверить.
const commissionerTargets = computed(() =>
    visiblePlayers.value.filter(player => player.is_alive)
);

async function fetchGame() {
    try {
        error.value = '';

        const requestStartedAt = Date.now();

        let result;

        if (isModerator.value) {
            result = await gameService.getHostGame(
            props.roomCode,
            hostToken()
        );

            const gameData = result.game ?? result;

            const requestFinishedAt = Date.now();

            if (gameData.server_time) {
                const serverTime = new Date(gameData.server_time).getTime();
                const requestMiddleTime =
                    (requestStartedAt + requestFinishedAt) / 2;

                serverTimeOffset.value = serverTime - requestMiddleTime;
            }

            host.value = result.host ?? null;
            game.value = gameData;
            transitionStartedAt.value = gameData.transition_started_at ?? null;
            players.value = gameData.players ?? [];
            votingState.value = gameData.voting_state ?? null;
        } else {
            result = await gameService.getGame(
                props.roomCode,
                playerToken()
            );

            const gameData = result.game ?? result;

            const requestFinishedAt = Date.now();

            if (gameData.server_time) {
                const serverTime = new Date(gameData.server_time).getTime();
                const requestMiddleTime =
                    (requestStartedAt + requestFinishedAt) / 2;

                serverTimeOffset.value = serverTime - requestMiddleTime;
            }

            host.value = result.host ?? null;
            game.value = gameData;
            transitionStartedAt.value = gameData.transition_started_at ?? null;
            players.value = gameData.players ?? [];

            // Синхронизируем административные права автоматической комнаты.
            if (props.roomMode === 'automatic') {
                const nickname = sessionStorage.getItem('mafia_nickname');

                const currentPlayer = players.value.find(
                    player => player.nickname === nickname
                );

                if (currentPlayer?.is_host) {
                    const token = playerToken();

                    if (token) {
                        sessionStorage.setItem('mafia_host_token', token);
                        emit('host-changed', true);
                    }
                } else {
                    sessionStorage.removeItem('mafia_host_token');
                    emit('host-changed', false);
                }
            }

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

            // Загружаем состояние доктора.
            if (
                myRole.value?.role === 'doctor' &&
                myRole.value?.is_alive &&
                gameData.status === 'active' &&
                gameData.phase === 'night'
            ) {
                doctorState.value = await gameService.getDoctorState(
                    props.roomCode
                );
            }

            // Загружаем состояние комиссара.
            if (
                myRole.value?.role === 'commissioner' &&
                myRole.value?.is_alive &&
                gameData.status === 'active' &&
                gameData.phase === 'night'
            ) {
                commissionerState.value = await gameService.getCommissionerState(
                    props.roomCode
                );
            }

            // Загружаем публичное состояние голосования.
            if (
                gameData.status === 'active' &&
                gameData.phase === 'voting'
            ) {
                votingState.value = await gameService.getVotingState(
                    props.roomCode
                );
            } else {
                votingState.value = null;
            }
        }
    } catch (err) {
        console.error('Ошибка загрузки игры:', err);

        // Если комната ведущего удалена, очищаем сессию
        // и возвращаем его на главную страницу.
        if ([401, 404].includes(err.response?.status)) {
            emit('left-room');
            return;
        }

        error.value =
            err.response?.data?.message ||
            'Не удалось загрузить состояние игры.';
    } finally {
        loading.value = false;
    }
}

// Доктор выбирает игрока для лечения.
async function doctorSave(targetId) {
    if (doctorActionLoading.value) return;

    doctorActionLoading.value = true;
    doctorError.value = '';
    doctorMessage.value = '';

    try {
        const result = await gameService.savePlayer(
            props.roomCode,
            targetId
        );

        doctorMessage.value = result.message || 'Игрок выбран для лечения.';
        await fetchGame();
    } catch (err) {
        doctorError.value =
            err.response?.data?.message ||
            'Не удалось выполнить действие доктора.';
    } finally {
        doctorActionLoading.value = false;
    }
}

// Комиссар проверяет игрока.
async function commissionerCheck(targetId) {
    if (commissionerActionLoading.value) return;

    commissionerActionLoading.value = true;
    commissionerError.value = '';
    commissionerMessage.value = '';

    try {
        const result = await gameService.checkPlayer(
            props.roomCode,
            targetId
        );

        commissionerMessage.value = result.message || 'Проверка выполнена.';
        await fetchGame();
    } catch (err) {
        commissionerError.value =
            err.response?.data?.message ||
            'Не удалось выполнить проверку.';
    } finally {
        commissionerActionLoading.value = false;
    }
}

// Комиссар подтверждает, что запомнил результат проверки.
async function commissionerConfirm() {
    if (commissionerActionLoading.value) return;

    commissionerActionLoading.value = true;
    commissionerError.value = '';
    commissionerMessage.value = '';

    try {
        const result = await gameService.confirmCommissioner(
            props.roomCode
        );

        commissionerMessage.value =
            result.message || 'Результат проверки подтверждён.';

        await fetchGame();
    } catch (err) {
        commissionerError.value =
            err.response?.data?.message ||
            'Не удалось подтвердить результат проверки.';
    } finally {
        commissionerActionLoading.value = false;
    }
}

// Сохранить или изменить предварительный голос.
async function submitVote(targetId) {
    if (votingLoading.value) return;

    votingLoading.value = true;
    votingError.value = '';
    votingMessage.value = '';

    try {
        await gameService.vote(props.roomCode, targetId);

        selectedVoteTargetId.value = targetId;
        votingMessage.value = 'Предварительный выбор сохранён.';

        votingState.value = await gameService.getVotingState(
            props.roomCode
        );
    } catch (err) {
        votingError.value =
            err.response?.data?.message ||
            'Не удалось сохранить голос.';
    } finally {
        votingLoading.value = false;
    }
}

// Окончательно подтвердить голос.
async function confirmVote() {
    if (votingLoading.value) return;

    votingLoading.value = true;
    votingError.value = '';
    votingMessage.value = '';

    try {
        const result = await gameService.confirmVote(props.roomCode);

        votingMessage.value = result.message || 'Голос подтверждён.';
        await fetchGame();
    } catch (err) {
        votingError.value =
            err.response?.data?.message ||
            'Не удалось подтвердить голос.';
    } finally {
        votingLoading.value = false;
    }
}

// Отменить предварительный выбор.
async function cancelVote() {
    if (votingLoading.value) return;

    votingLoading.value = true;
    votingError.value = '';
    votingMessage.value = '';

    try {
        await gameService.cancelVote(props.roomCode);

        selectedVoteTargetId.value = null;
        votingMessage.value = 'Предварительный выбор отменён.';

        votingState.value = await gameService.getVotingState(
            props.roomCode
        );
    } catch (err) {
        votingError.value =
            err.response?.data?.message ||
            'Не удалось отменить голос.';
    } finally {
        votingLoading.value = false;
    }
}

// Поставить игру на паузу
async function pauseGame() {
    pauseLoading.value = true;
    pauseError.value = '';

    try {
        await gameService.pauseGame(props.roomCode);
        await fetchGame();
    } catch (err) {
        pauseError.value =
            err.response?.data?.message ||
            'Не удалось поставить игру на паузу.';
    } finally {
        pauseLoading.value = false;
    }
}

// Возобновить игру
async function resumeGame() {
    pauseLoading.value = true;
    pauseError.value = '';

    try {
        await gameService.resumeGame(props.roomCode);
        await fetchGame();
    } catch (err) {
        pauseError.value =
            err.response?.data?.message ||
            'Не удалось возобновить игру.';
    } finally {
        pauseLoading.value = false;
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
    clockTimer = setInterval(() => {
        currentTime.value = Date.now();
    }, 100);

    await fetchGame();

    pollingTimer = setInterval(fetchGame, 2000);
});

onUnmounted(() => {
    if (pollingTimer) {
        clearInterval(pollingTimer);
    }

    if (clockTimer) {
        clearInterval(clockTimer);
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

            <div class="header-actions">
                <div class="room-info">
                    <span>КОМНАТА</span>
                    <strong>{{ roomCode }}</strong>
                </div>

                <button
                    v-if="isHost && game?.status === 'active'"
                    class="pause-icon-button"
                    :class="{ 'is-paused': !!game.paused_at }"
                    :disabled="pauseLoading"
                    :aria-label="game.paused_at ? 'Продолжить игру' : 'Поставить игру на паузу'"
                    :title="game.paused_at ? 'Продолжить игру' : 'Пауза'"
                    @click="game.paused_at ? resumeGame() : pauseGame()"
                >
                    <span v-if="!game.paused_at">Ⅱ</span>
                    <span v-else>▶</span>
                </button>
                <button
                    type="button"
                    class="leave-icon-button"
                    aria-label="Покинуть комнату"
                    title="Покинуть комнату"
                    @click="leaveRoom"
                >
                    <span>↪</span>
                </button>
            </div>
        </header>
        <div
            v-if="transitionScene && !game?.paused_at"
            class="transition-overlay"
        >
            <div
                class="transition-content"
                :style="{ opacity: transitionScene.opacity }"
            >
                <p class="transition-round">
                    {{ transitionScene.round }}
                </p>

                <h1>{{ transitionScene.message }}</h1>
            </div>
        </div>
        <div v-if="game?.paused_at" class="pause-overlay">
            <div class="pause-overlay-content">
                <span class="pause-decoration"></span>
                <h1>ПАУЗА</h1>
                <span class="pause-overlay-subtitle">ИГРА ВРЕМЕННО ПРИОСТАНОВЛЕНА</span>
                <img src="/public/gifs/cat-cat-dance.gif" alt="cat-cat-dance.gif" width="300" height="300">
            </div>
        </div>

        <main class="game-content">
            <div v-if="loading" class="message">
                Загружаем игру...
            </div>

            <div v-else-if="error" class="message error">
                {{ error }}
                <button @click="fetchGame">Повторить</button>
            </div>

            <template v-else-if="game">
                
                <section class="scene-topbar">
                    <div class="scene-phase">
                        <span class="eyebrow">ТЕКУЩАЯ ФАЗА</span>
                        <h1>
                            {{ game.status === 'finished'
                                ? 'Игра окончена'
                                : phaseName
                            }}
                        </h1>
                        <span class="scene-subtitle">
                            {{ game.status === 'finished'
                                ? `Победили: ${winnerName}`
                                : nightStepName || 'Город решает свою судьбу'
                            }}
                        </span>
                    </div>

                    <div class="scene-info">
                        <div class="scene-info-item">
                            <span>РАУНД</span>
                            <strong>{{ game.round }}</strong>
                        </div>

                        <div class="scene-info-item">
                            <span>ИГРОКОВ</span>
                            <strong>{{ visiblePlayers.length }}</strong>
                        </div>

                        <div class="scene-info-item">
                            <span>В ИГРЕ</span>
                            <strong>
                                {{ visiblePlayers.filter(player => player.is_alive).length }}
                            </strong>
                        </div>
                    </div>

                    <div class="scene-role">
                        <span>{{ isModerator ? 'ВАШ СТАТУС' : 'ВАША РОЛЬ' }}</span>
                        <strong>
                            {{ isModerator ? 'Ведущий' : roleName }}
                        </strong>
                    </div>
                                </section>
            

                <section class="players-section">
                    <div class="game-table-area">
                        <!-- Отдельное место ведущего -->
                        <div v-if="isModerator && host" class="host-seat">
                            <div class="host-avatar">
                                <img
                                    v-if="host.avatar"
                                    :src="host.avatar.startsWith('avatars/') ? `/storage/${host.avatar}` : host.avatar"
                                    :alt="`Ведущий ${host.nickname}`"
                                >
                                <span v-else>
                                    {{ host.nickname?.charAt(0).toUpperCase() }}
                                </span>
                            </div>

                            <strong>{{ host.nickname }}</strong>
                            <span>ВЕДУЩИЙ</span>
                        </div>

                        <!-- Игровой стол -->
                        <div class="mafia-table">
                            <div class="table-surface"></div>

                            <!-- Игроки -->
                            <div
                                v-for="(player, index) in visiblePlayers"
                                :key="player.id"
                                class="table-player"
                                :style="playerPositions[index]"
                                :class="{ 'player-dead': !player.is_alive }"
                            >
                                <div class="player-avatar">
                                    <img
                                        v-if="player.avatar"
                                        :src="player.avatar.startsWith('avatars/') ? `/storage/${player.avatar}` : player.avatar"
                                        :alt="`Аватар ${player.nickname}`"
                                        :class="{ 'avatar-dead': !player.is_alive }"
                                    >
                                    <span v-else>
                                        {{ player.nickname.charAt(0).toUpperCase() }}
                                    </span>
                                </div>

                                <strong>{{ player.nickname }}</strong>

                                <span class="table-player-status">
                                    {{ player.is_alive ? 'В игре' : 'Выбыл' }}
                                </span>

                                <span v-if="isModerator" class="table-player-role">
                                    {{ roleNames[player.role] || player.role || '—' }}
                                </span>
                            </div>
                        </div>
                    </div>
                </section>


                <!-- Панель мафии -->
                <section
                    v-if="isMafia && game.phase === 'night' && game.night_step === 'mafia'"
                    class="mafia-panel"
                >
                    <div class="mafia-modal">
                    <div class="mafia-panel-header">
                        <p class="eyebrow">{{ roundLabel }}</p>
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
                                :disabled="!!game.paused_at"
                                @click="selectedTargetId = player.id"
                            >
                                <span>{{ player.nickname }}</span>
                                <span v-if="selectedTargetId === player.id">✓</span>
                            </button>
                        </div>

                        <div class="mafia-actions">
                            <button
                                class="mafia-button primary"
                                :disabled="!!game.paused_at || !selectedTargetId || mafiaActionLoading"
                                @click="submitMafiaProposal"
                            >
                                Предложить убийство
                            </button>

                            <button
                                class="mafia-button secondary"
                                :disabled="!!game.paused_at || mafiaActionLoading"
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
                                :disabled="!!game.paused_at || mafiaActionLoading"
                                @click="respondToMafiaProposal('confirm')"
                            >
                                Согласиться
                            </button>

                            <button
                                class="mafia-button secondary"
                                :disabled="!!game.paused_at || mafiaActionLoading"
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
                    </div>
                </section>
                                <!-- Панель доктора -->
                <section
                    v-if="
                        myRole?.role === 'doctor' &&
                        isAlive &&
                        game.phase === 'night' &&
                        game.night_step === 'doctor'
                    "
                    class="mafia-panel"
                >
                    <div class="mafia-modal">
                        <div class="mafia-panel-header">
                            <p class="eyebrow">{{ roundLabel }}</p>
                            <p class="eyebrow">СЕКРЕТНАЯ МИССИЯ</p>
                            <h2>Доктор на дежурстве</h2>
                            <p>Выберите игрока, которого хотите спасти этой ночью.</p>
                        </div>

                        <div v-if="!doctorState?.has_acted">
                            <h3>Кого будем лечить?</h3>

                            <div class="target-list">
                                <button
                                    v-for="player in doctorTargets"
                                    :key="player.id"
                                    type="button"
                                    class="target-button"
                                    :class="{
                                        selected: Number(doctorSelectedTargetId) === Number(player.id)
                                    }"
                                    :disabled="!!game.paused_at || doctorActionLoading"
                                    @click="doctorSelectedTargetId = player.id"
                                >
                                    <span>{{ player.nickname }}</span>
                                    <span
                                        v-if="Number(doctorSelectedTargetId) === Number(player.id)"
                                    >
                                        ✓
                                    </span>
                                </button>
                            </div>

                            <div class="mafia-actions">
                                <button
                                    class="mafia-button primary"
                                    :disabled="
                                        !!game.paused_at ||
                                        !doctorSelectedTargetId ||
                                        doctorActionLoading
                                    "
                                    @click="doctorSave(doctorSelectedTargetId)"
                                >
                                    {{ doctorActionLoading ? 'Сохраняем...' : 'Подтвердить лечение' }}
                                </button>
                            </div>
                        </div>

                        <div v-else class="waiting-message">
                            <p>Вы уже сделали свой выбор этой ночью.</p>
                            <p v-if="doctorState.action?.target_nickname">
                                Вы выбрали для лечения:
                                <strong>{{ doctorState.action.target_nickname }}</strong>
                            </p>
                            <button
                                type="button"
                                class="mafia-button primary"
                                :disabled="!!game.paused_at || commissionerActionLoading"
                                @click="commissionerConfirm"
                            >
                                {{
                                    commissionerActionLoading
                                        ? 'Подтверждаем...'
                                        : 'Запомнил'
                                }}
                            </button>
                        </div>

                        <p v-if="doctorMessage" class="mafia-message">
                            {{ doctorMessage }}
                        </p>

                        <p v-if="doctorError" class="mafia-error">
                            {{ doctorError }}
                        </p>
                    </div>
                </section>
                                <!-- Панель комиссара -->
                <section
                    v-if="
                        myRole?.role === 'commissioner' &&
                        isAlive &&
                        game.phase === 'night' &&
                        game.night_step === 'commissioner'
                    "
                    class="mafia-panel"
                >
                    <div class="mafia-modal">
                        <div class="mafia-panel-header">
                            <p class="eyebrow">{{ roundLabel }}</p>
                            <p class="eyebrow">СЕКРЕТНАЯ МИССИЯ</p>
                            <h2>Комиссар ведёт расследование</h2>
                            <p>Выберите игрока, чтобы проверить его роль.</p>
                        </div>

                        <div v-if="!commissionerState?.has_checked">
                            <h3>Кого будем проверять?</h3>

                            <div class="target-list">
                                <button
                                    v-for="player in commissionerTargets"
                                    :key="player.id"
                                    type="button"
                                    class="target-button"
                                    :class="{
                                        selected: Number(commissionerSelectedTargetId) === Number(player.id)
                                    }"
                                    :disabled="!!game.paused_at || commissionerActionLoading"
                                    @click="commissionerSelectedTargetId = player.id"
                                >
                                    <span>{{ player.nickname }}</span>
                                    <span
                                        v-if="
                                            Number(commissionerSelectedTargetId) === Number(player.id)
                                        "
                                    >
                                        ✓
                                    </span>
                                </button>
                            </div>

                            <div class="mafia-actions">
                                <button
                                    class="mafia-button primary"
                                    :disabled="
                                        !!game.paused_at ||
                                        !commissionerSelectedTargetId ||
                                        commissionerActionLoading
                                    "
                                    @click="commissionerCheck(commissionerSelectedTargetId)"
                                >
                                    {{
                                        commissionerActionLoading
                                            ? 'Проверяем...'
                                            : 'Проверить игрока'
                                    }}
                                </button>
                            </div>
                        </div>

                        <div v-else class="waiting-message commissioner-result-panel">
                            <p class="commissioner-status">ПРОВЕРКА ЗАВЕРШЕНА</p>

                            <template v-if="commissionerState?.result">
                                <p class="commissioner-target">
                                    {{ commissionerState.result.target_nickname }}
                                </p>

                                <h3
                                    :class="
                                        commissionerState.result.result === 'mafia'
                                            ? 'commissioner-result-mafia'
                                            : 'commissioner-result-town'
                                    "
                                >
                                    {{
                                        commissionerState.result.result === 'mafia'
                                            ? 'МАФИЯ'
                                            : 'НЕ МАФИЯ'
                                    }}
                                </h3>
                            </template>

                            <button
                                type="button"
                                class="mafia-button primary commissioner-confirm-button"
                                :disabled="!!game.paused_at || commissionerActionLoading"
                                @click="commissionerConfirm"
                            >
                                {{ commissionerActionLoading ? 'ПОДТВЕРЖДЕНИЕ...' : 'ЗАПОМНИЛ' }}
                            </button>
                        </div>

                        <p v-if="commissionerError" class="mafia-error">
                            {{ commissionerError }}
                        </p>
                    </div>
                </section>

            </template>
                            <!-- Публичная панель голосования -->
                <section
                    v-if="game.phase === 'voting' && votingState"
                    class="mafia-panel"
                >
                    <div class="mafia-modal">
                        <div class="mafia-panel-header">
                            <p class="eyebrow">{{ roundLabel }}</p>
                            <h2>Голосование города</h2>
                            <p>
                                Каждый видит выбор остальных игроков.
                            </p>
                        </div>

                        <div class="voting-progress">
                            Подтвердили голос:
                            <strong>
                                {{ votingState.confirmed_count }}
                                / {{ votingState.alive_count }}
                            </strong>
                        </div>

                        <div class="voting-list">
                            <h3>Голоса игроков</h3>

                            <div
                                v-for="vote in votingState.votes"
                                :key="vote.voter_id"
                                class="voting-player"
                            >
                                <span>{{ vote.voter_nickname }}</span>

                                <span class="voting-choice">
                                    {{ vote.abstained
                                        ? 'Воздержался'
                                        : vote.target_nickname
                                    }}
                                </span>

                                <span
                                    :class="vote.is_confirmed
                                        ? 'voting-confirmed'
                                        : 'voting-pending'"
                                >
                                    {{ vote.is_confirmed
                                        ? '✓ Готово'
                                        : 'Думает'
                                    }}
                                </span>
                            </div>

                            <div
                                v-for="player in votingState.pending_players"
                                :key="player.player_id"
                                class="voting-player"
                            >
                                <span>{{ player.nickname }}</span>
                                <span class="voting-pending">
                                    Ещё не выбрал
                                </span>
                            </div>
                        </div>

                        <div v-if="canEditVote" class="voting-actions">
                            <h3>Ваш выбор</h3>

                            <div class="target-list">
                                <button
                                    v-for="player in players.filter(player => player.is_alive)"
                                    :key="player.id"
                                    type="button"
                                    class="target-button"
                                    :class="{
                                        selected: Number(myVote?.target_id) === Number(player.id)
                                    }"
                                    :disabled="!!game.paused_at || votingLoading"
                                    @click="submitVote(player.id)"
                                >
                                    {{ player.nickname }}
                                </button>
                            </div>

                            <button
                                type="button"
                                class="target-button"
                                :class="{ selected: myVote?.abstained }"
                                :disabled="!!game.paused_at || votingLoading"
                                @click="submitVote(null)"
                            >
                                Воздержаться
                            </button>

                            <div class="mafia-actions">
                                <button
                                    type="button"
                                    class="mafia-button primary"
                                    :disabled="
                                        !!game.paused_at ||
                                        !myVote ||
                                        votingLoading
                                    "
                                    @click="confirmVote"
                                >
                                    {{ votingLoading
                                        ? 'Подождите...'
                                        : 'Готово'
                                    }}
                                </button>

                                <button
                                    type="button"
                                    class="mafia-button"
                                    :disabled="
                                        !!game.paused_at ||
                                        !myVote ||
                                        votingLoading
                                    "
                                    @click="cancelVote"
                                >
                                    Отменить голос
                                </button>
                            </div>
                        </div>

                        <div v-else-if="myVote?.is_confirmed" class="waiting-message">
                            Вы подтвердили свой голос. Изменить его уже нельзя.
                        </div>

                        <div v-else-if="!isModerator && !isAlive" class="waiting-message">
                            Вы выбыли и можете наблюдать за голосованием.
                        </div>

                        <p v-if="votingMessage" class="mafia-message">
                            {{ votingMessage }}
                        </p>

                        <p v-if="votingError" class="mafia-error">
                            {{ votingError }}
                        </p>
                    </div>
                </section>
        </main>
    </div>
</template>

<style scoped>
.transition-overlay {
    position: fixed;
    inset: 0;
    z-index: 100;
    display: flex;
    align-items: center;
    justify-content: center;
    background: #000;
    animation: transition-background 6s ease forwards;
}

.transition-content {
    width: 90%;
    text-align: center;
    transition: opacity 0.1s linear;
}

.transition-round {
    margin-bottom: 24px;
    color: #b58b54;
    font-size: 12px;
    font-weight: 700;
    letter-spacing: 6px;
}

.transition-content h1 {
    margin: 0;
    color: #f2e9df;
    font-family: Georgia, serif;
    font-size: clamp(28px, 5vw, 64px);
    font-weight: 400;
    letter-spacing: 4px;
    line-height: 1.3;
    text-transform: uppercase;
}

@keyframes transition-background {
    0%, 91.66% {
        background: #000;
    }

    100% {
        background: rgba(0, 0, 0, 0);
    }
}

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
    position: relative;
    z-index: 30;
    height: 76px;
    padding: 0 35px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    background: rgba(16, 13, 14, 0.95);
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

.header-actions {
    display: flex;
    align-items: center;
    gap: 24px;
}

.pause-icon-button {
    width: 48px;
    height: 48px;
    display: grid;
    place-items: center;
    background: rgba(181, 139, 84, 0.08);
    border: 1px solid rgba(181, 139, 84, 0.5);
    border-radius: 3px;
    color: #d5b477;
    font-size: 25px;
    cursor: pointer;
    transition: all 0.25s ease;
}
.leave-icon-button {
    width: 48px;
    height: 48px;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 0;
    border: 1px solid rgba(180, 75, 75, 0.6);
    border-radius: 3px;
    background: rgba(100, 30, 30, 0.35);
    color: #e58b8b;
    font-size: 28px;
    cursor: pointer;
    transition: all 0.2s ease;
}

.leave-icon-button:hover {
    background: rgba(150, 40, 40, 0.65);
    border-color: #c66b6b;
    color: #fff;
}

.pause-icon-button:hover:not(:disabled) {
    background: rgba(181, 139, 84, 0.2);
    border-color: #d5b477;
    box-shadow: 0 0 18px rgba(181, 139, 84, 0.2);
    transform: scale(1.06);
}

.pause-icon-button.is-paused {
    color: #91aa7c;
    border-color: rgba(145, 170, 124, 0.6);
}

.pause-icon-button:disabled {
    opacity: 0.5;
    cursor: wait;
}

.game-content {
    position: relative;
    width: 100%;
    min-height: calc(100vh - 76px);
    margin: 0;
    padding: 0 35px 30px;
    box-sizing: border-box;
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


.game-table-area {
    position: relative;
    width: 100%;
    padding: 10px 0 20px;
    margin: 150px auto 30px;
}

.mafia-table {
    position: relative;
    width: 100%;
    height: 540px;
    margin: 0 auto;
}

.table-surface {
    position: absolute;
    top: 50%;
    left: 50%;
    width: 64%;
    height: 74%;
    transform: translate(-50%, -50%);
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 12px;
    border-radius: 35px;
    background:
        radial-gradient(ellipse at center, rgba(111, 54, 38, 0.9), rgba(43, 22, 20, 0.98) 70%),
        #321b18;
    border: 8px solid #39251e;
    box-shadow:
        0 0 0 2px rgba(181, 139, 84, 0.55),
        0 15px 35px rgba(0, 0, 0, 0.55),
        inset 0 0 35px rgba(0, 0, 0, 0.5);
}

.table-surface span {
    color: #d5b477;
    font-family: Georgia, serif;
    font-size: clamp(17px, 3vw, 27px);
    letter-spacing: 4px;
}

.table-surface small {
    color: rgba(213, 180, 119, 0.55);
    font-size: 8px;
    letter-spacing: 3px;
}

.table-player {
    position: absolute;
    z-index: 2;
    width: 125px;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 5px;
    text-align: center;
    transform: translate(-50%, -50%);
}

.table-player .player-avatar {
    width: 100px;
    height: 100px;
    border-radius: 8px;
    border: 2px solid rgba(201, 164, 104, 0.8);
    box-shadow: 0 6px 18px rgba(0, 0, 0, 0.6);
}

.table-player strong {
    max-width: 110px;
    overflow: hidden;
    color: #f2e9df;
    font-size: 12px;
    font-weight: 500;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.table-player-status {
    color: #91aa7c;
    font-size: 10px;
}

.table-player.player-dead .player-avatar {
    filter: grayscale(100%);
    opacity: 0.55;
}

.table-player.player-dead strong {
    color: #766d69;
    text-decoration: line-through;
}

.table-player.player-dead .table-player-status {
    color: #a15b5b;
}

.table-player-role {
    color: #d5b477;
    font-size: 10px;
}

.host-seat {
    position: relative;
    z-index: 3;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 5px;
    margin-bottom: 15px;
}

.host-avatar {
    width: 58px;
    height: 58px;
    overflow: hidden;
    display: grid;
    place-items: center;
    background: #2a2020;
    border: 2px solid #d5b477;
    border-radius: 6px;
    color: #d5b477;
    font-family: Georgia, serif;
    font-size: 22px;
}

.host-avatar img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.host-seat strong {
    color: #f2e9df;
    font-size: 12px;
}

.host-seat > span {
    color: #d5b477;
    font-size: 9px;
    letter-spacing: 2px;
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

.player-avatar {
    width: 48px;
    height: 48px;
    flex-shrink: 0;
    overflow: hidden;
    display: flex;
    align-items: center;
    justify-content: center;
    background: #2a2020;
    border: 1px solid rgba(201, 164, 104, 0.35);
    border-radius: 5px;
    color: #d5b477;
    font-family: Georgia, serif;
    font-size: 20px;
}

.player-avatar img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.player-avatar img.avatar-dead {
    filter: grayscale(100%);
    opacity: 0.55;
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
    position: fixed;
    inset: 0;
    z-index: 40;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 30px 15px;
    margin: 0;
    background: rgba(0, 0, 0, 0.78);
    backdrop-filter: blur(5px);
    overflow-y: auto;
}

.mafia-modal {
    width: 100%;
    max-width: 650px;
    max-height: calc(100vh - 60px);
    overflow-y: auto;
    padding: 30px;
    background: linear-gradient(145deg, #261517, #171112);
    border: 1px solid rgba(181, 139, 84, 0.5);
    box-shadow: 0 20px 80px rgba(0, 0, 0, 0.7);
    animation: mafiaModalIn 0.3s ease;
}

@keyframes mafiaModalIn {
    from {
        opacity: 0;
        transform: translateY(15px) scale(0.98);
    }

    to {
        opacity: 1;
        transform: translateY(0) scale(1);
    }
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
        padding: 12px;
        align-items: center;
    }

    .mafia-modal {
        padding: 22px 16px;
        max-height: calc(100vh - 24px);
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

@media (max-width: 600px) {
    .game-content {
        padding: 0 12px 20px;
    }

    .game-header {
        padding: 0 15px;
    }
}


.scene-topbar {
    display: grid;
    grid-template-columns: 1fr auto auto;
    align-items: center;
    gap: 35px;
    padding: 22px 10px;
    border-bottom: 1px solid rgba(201, 164, 104, 0.18);
}

.scene-phase h1 {
    margin: 7px 0 4px;
    color: #f2e9df;
    font-family: Georgia, serif;
    font-size: 34px;
    font-weight: 400;
    text-transform: uppercase;
}

.scene-subtitle {
    color: #a99c92;
    font-size: 12px;
}

.scene-info {
    display: flex;
    gap: 28px;
}

.scene-info-item {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 6px;
}

.scene-info-item span,
.scene-role span {
    color: #897b73;
    font-size: 9px;
    letter-spacing: 2px;
}

.scene-info-item strong {
    color: #d5b477;
    font-family: Georgia, serif;
    font-size: 22px;
    font-weight: 400;
}

.scene-role {
    display: flex;
    flex-direction: column;
    gap: 7px;
    padding-left: 25px;
    border-left: 1px solid rgba(201, 164, 104, 0.2);
}

.scene-role strong {
    color: #d5b477;
    font-family: Georgia, serif;
    font-size: 18px;
    font-weight: 400;
}

@media (max-width: 700px) {
    .scene-topbar {
        grid-template-columns: 1fr auto;
        gap: 15px;
    }

    .scene-phase h1 {
        font-size: 27px;
    }

    .scene-info {
        grid-column: 1 / -1;
        justify-content: space-around;
        padding-top: 15px;
        border-top: 1px solid rgba(201, 164, 104, 0.15);
    }

    .scene-role {
        padding-left: 12px;
    }
}

.pause-overlay {
    position: fixed;
    inset: 0;
    z-index: 20;
    display: flex;
    align-items: center;
    justify-content: center;
    background: rgba(5, 3, 4, 0.72);
    backdrop-filter: blur(3px);
    animation: pauseFadeIn 0.4s ease;
}

.pause-overlay-content {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 18px;
    text-align: center;
    animation: pauseTextIn 0.6s ease;
}

.pause-overlay-content h1 {
    margin: 0;
    color: #d5b477;
    font-family: Georgia, serif;
    font-size: clamp(52px, 9vw, 100px);
    font-weight: 400;
    letter-spacing: 16px;
    text-shadow: 0 0 35px rgba(181, 139, 84, 0.25);
}

.pause-decoration {
    width: 90px;
    height: 1px;
    background: linear-gradient(
        90deg,
        transparent,
        #b58b54,
        transparent
    );
}

.pause-overlay-subtitle {
    color: rgba(213, 180, 119, 0.65);
    font-size: 10px;
    letter-spacing: 5px;
}

@keyframes pauseFadeIn {
    from { opacity: 0; }
    to { opacity: 1; }
}

@keyframes pauseTextIn {
    from {
        opacity: 0;
        transform: translateY(12px);
    }
    to {
        opacity: 1;
        transform: translateY(0);
    }
}

.pause-error {
    color: #d27b7b;
    font-size: 13px;
}

@media (max-width: 600px) {
    .header-actions {
        gap: 12px;
    }

    .pause-icon-button {
        width: 42px;
        height: 42px;
        font-size: 22px;
    }

    .pause-overlay-content h1 {
        font-size: 52px;
        letter-spacing: 9px;
    }

    .pause-overlay-subtitle {
        font-size: 8px;
        letter-spacing: 3px;
    }
}

.commissioner-result-mafia {
    color: #ef4444;
    font-weight: 700;
    font-size: 1.1rem;
    margin-top: 12px;
}

.commissioner-result-town {
    color: #22c55e;
    font-weight: 700;
    font-size: 1.1rem;
    margin-top: 12px;
}

.commissioner-result-panel {
    text-align: center;
}

.commissioner-status {
    color: #b58b54;
    font-size: 10px;
    letter-spacing: 3px;
}

.commissioner-target {
    margin-top: 20px;
    color: #f2e9df;
    font-family: Georgia, serif;
    font-size: 22px;
}

.commissioner-result-panel h3 {
    margin: 15px 0 25px;
    font-family: Georgia, serif;
    font-size: 28px;
}

.commissioner-confirm-button {
    width: 100%;
    margin-top: 15px;
    letter-spacing: 3px;
}

/* Публичное голосование */

.voting-progress {
    margin: 20px 0;
    padding: 14px;
    background: rgba(181, 139, 84, 0.1);
    border: 1px solid rgba(181, 139, 84, 0.3);
    border-radius: 8px;
    color: #d8c6ad;
    text-align: center;
}

.voting-progress strong {
    color: #d6ad70;
    margin-left: 6px;
}

.voting-list {
    margin-top: 24px;
}

.voting-list h3,
.voting-actions h3 {
    margin-bottom: 14px;
    color: #d6ad70;
    font-family: Georgia, serif;
}

.voting-player {
    display: grid;
    grid-template-columns: 1fr 1fr auto;
    align-items: center;
    gap: 12px;
    padding: 12px;
    margin-bottom: 8px;
    background: rgba(255, 255, 255, 0.035);
    border: 1px solid rgba(255, 255, 255, 0.08);
    border-radius: 6px;
    color: #f2e9df;
}

.voting-choice {
    color: #d6ad70;
    text-align: center;
}

.voting-confirmed {
    color: #22c55e;
    font-size: 12px;
    font-weight: 700;
    white-space: nowrap;
}

.voting-pending {
    color: #a69b8e;
    font-size: 12px;
    white-space: nowrap;
}

.voting-actions {
    margin-top: 28px;
}

.voting-actions > .target-button {
    width: 100%;
    margin-top: 10px;
}

.voting-actions .mafia-actions {
    display: flex;
    gap: 12px;
    margin-top: 18px;
}

.voting-actions .mafia-actions button {
    flex: 1;
}

@media (max-width: 600px) {
    .voting-player {
        grid-template-columns: 1fr auto;
        gap: 8px;
    }

    .voting-choice {
        grid-column: 1 / -1;
        text-align: left;
    }

    .voting-actions .mafia-actions {
        flex-direction: column;
    }
}
</style>