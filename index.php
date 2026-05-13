<?php
session_start();
require_once 'db.php';

// Get client IP
$ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';

// Get or create player
$playerId = getOrCreatePlayer($ip);

// Get nickname from session or cookie
$nickname = $_SESSION['nickname'] ?? $_COOKIE['nickname'] ?? '';

// If no nickname, show form to enter nickname
if (!$nickname && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['nickname'])) {
    $nickname = trim($_POST['nickname']);
    if ($nickname !== '') {
        // Update player nickname
        $stmt = $pdo->prepare("UPDATE players SET nickname = ? WHERE id = ?");
        $stmt->execute([$nickname, $playerId]);
        $_SESSION['nickname'] = $nickname;
        setcookie('nickname', $nickname, time() + (86400 * 30), "/"); // 30 days
        header("Location: {$_SERVER['PHP_SELF']}");
        exit;
    }
}

// Resolve player's current game and keep it pinned in session.
$sessionGameId = isset($_SESSION['game_id']) ? (int)$_SESSION['game_id'] : null;
$gameId = getPreferredGameIdForPlayer($playerId, $sessionGameId);
if ($gameId === null) {
    $gameId = getActiveGameId();
}
addPlayerToGame($gameId, $playerId);
$_SESSION['game_id'] = $gameId;

// Get game state
$gameState = getGameState($gameId, $playerId);

// Handle card submission via AJAX
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'submit_card') {
    $cardId = isset($_POST['card_id']) ? (int)$_POST['card_id'] : 0;
    if ($cardId <= 0) {
        echo json_encode(['success' => false, 'error' => 'Invalid card']);
        exit;
    }

    $preError = getSubmitCardError($gameId, $playerId, $cardId);
    if ($preError !== null) {
        echo json_encode(['success' => false, 'error' => $preError]);
        exit;
    }

    $ok = submitCard($gameId, $playerId, $cardId);
    $postError = $ok ? null : (getSubmitCardError($gameId, $playerId, $cardId) ?? 'Unable to submit this card right now');
    echo json_encode([
        'success' => $ok,
        'error' => $postError
    ]);
    exit;
}

// Handle game start via AJAX
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'start_game') {
    if (isGameHost($gameId, $playerId)) {
        $ok = startGame($gameId);
        echo json_encode([
            'success' => $ok,
            'error' => $ok ? null : 'Need at least 2 players and a valid deck to start'
        ]);
        exit;
    } else {
        echo json_encode(['success' => false, 'error' => 'Only host can start game']);
        exit;
    }
}

// Handle picking winner via AJAX
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'pick_winner') {
    $winnerId = isset($_POST['winner_id']) ? (int)$_POST['winner_id'] : 0;
    if ($winnerId > 0) {
        $ok = pickWinner($gameId, $playerId, $winnerId);
        echo json_encode([
            'success' => $ok,
            'error' => $ok ? null : 'Only the round judge can pick a winner after all submissions'
        ]);
        exit;
    } else {
        echo json_encode(['success' => false, 'error' => 'Invalid action']);
        exit;
    }
}

// Get available answer cards for player
$answerCards = getPlayerAnswerCards($playerId, $gameId);

// Get current black card
$blackCard = getCurrentBlackCard($gameId);

// Get submitted cards for current round
$submittedCards = getSubmittedCardsForRound($gameId);

// Get winner if round is complete
$winner = getRoundWinner($gameId);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cards Against Humanity - Andromeda Station</title>
    <script src="https://pixijs.download/release/pixi.min.js"></script>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        body {
            font-family: Arial, sans-serif;
            background-color: #000;
            color: #fff;
            height: 100vh;
            overflow: hidden;
        }
        .container {
            display: flex;
            height: 100%;
        }
        #nickname-form {
            position: fixed;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
            background: rgba(0, 0, 0, 0.8);
            padding: 20px;
            border-radius: 10px;
            text-align: center;
            z-index: 1000;
        }
        #nickname-form input {
            padding: 10px;
            margin: 10px 0;
            width: 200px;
        }
        #nickname-form button {
            padding: 10px 20px;
            background: #ff0;
            border: none;
            border-radius: 5px;
            cursor: pointer;
        }
        #game-container {
            flex: 1;
            position: relative;
        }
        #info-panel {
            width: 300px;
            background: rgba(0, 0, 0, 0.7);
            padding: 20px;
            overflow-y: auto;
        }
        .card {
            background: #fff;
            color: #000;
            border-radius: 10px;
            padding: 20px;
            margin: 10px 0;
            min-height: 100px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
            text-align: center;
            cursor: pointer;
            transition: transform 0.2s;
        }
        .card:hover {
            transform: scale(1.05);
        }
        .card.selected {
            background: #ff0;
        }
        .black-card {
            font-size: 24px;
            margin: 20px 0;
            min-height: 150px;
        }
        .player-list {
            margin: 20px 0;
        }
        .player-item {
            background: rgba(255, 255, 255, 0.1);
            padding: 10px;
            margin: 5px 0;
            border-radius: 5px;
        }
        .host-badge {
            background: #ff0;
            color: #000;
            padding: 2px 6px;
            border-radius: 3px;
            font-size: 12px;
            margin-left: 10px;
        }
        .status {
            margin: 10px 0;
            padding: 10px;
            background: rgba(0, 255, 0, 0.2);
            border-radius: 5px;
        }
        .status.waiting {
            background: rgba(255, 255, 0, 0.2);
        }
        .status.playing {
            background: rgba(0, 255, 0, 0.2);
        }
        .button {
            display: inline-block;
            padding: 10px 20px;
            background: #ff0;
            color: #000;
            text-decoration: none;
            border-radius: 5px;
            margin: 10px 5px;
            cursor: pointer;
            text-align: center;
        }
        .button:disabled {
            background: #777;
            cursor: not-allowed;
        }
        .hand {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin: 20px 0;
        }
        .hand-card {
            width: 100px;
            height: 150px;
            background: #fff;
            color: #000;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 14px;
            cursor: pointer;
            transition: transform 0.2s;
        }
        .hand-card:hover {
            transform: scale(1.05);
        }
        .hand-card.selected {
            background: #ff0;
        }
        .submitted-cards {
            display: flex;
            gap: 20px;
            margin: 20px 0;
            justify-content: center;
        }
        .submitted-card {
            background: #fff;
            color: #000;
            border-radius: 10px;
            padding: 15px;
            min-width: 200px;
            text-align: center;
            cursor: pointer;
        }
        .submitted-card:hover {
            background: #ff0;
        }
        .winner {
            background: #0f0 !important;
        }
        .round-info {
            background: rgba(0, 0, 255, 0.2);
            padding: 10px;
            border-radius: 5px;
            margin: 10px 0;
        }
    </style>
</head>
<body>
    <?php if (!$nickname): ?>
        <div id="nickname-form">
            <h2>Enter Your Nickname</h2>
            <form method="POST">
                <input type="text" name="nickname" placeholder="Your nickname" required>
                <br>
                <button type="submit">Join Game</button>
            </form>
        </div>
    <?php else: ?>
        <div class="container">
            <div id="game-container"></div>
            <div id="info-panel">
                <div class="status <?= $gameState['status'] ?>">
                    Game Status: <?= ucfirst($gameState['status']) ?>
                </div>

                <div id="start-game-container"></div>

                <div class="round-info" id="round-info">
                    Round: <?= $gameState['current_round'] ?>
                </div>

                <div class="player-list" id="player-list">
                    <h3>Players:</h3>
                    <?php foreach ($gameState['players'] as $p): ?>
                        <div class="player-item">
                            <?= htmlspecialchars($p['nickname'] ?? 'Anonymous') ?>
                            <?php if ($p['is_host']): ?><span class="host-badge">HOST</span><?php endif; ?>
                            <?php if (!empty($p['is_judge'])): ?><span style="color: #ff0;">(Judge)</span><?php endif; ?>
                            <?php if ($p['is_turn']): ?><span style="color: #0f0;">(Can Submit)</span><?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>

                <p id="turn-hint" style="margin: 10px 0; color: #aaa;"></p>

                <div id="hand-section">
                    <h3>Your Hand:</h3>
                    <div class="hand" id="hand-container">
                        <?php foreach ($answerCards as $card): ?>
                            <div class="hand-card" data-card-id="<?= $card['id'] ?>">
                                <?= htmlspecialchars($card['text']) ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <button class="button" id="submit-card-btn" <?= count($answerCards) < 1 ? 'disabled' : '' ?>>Submit Card</button>
                </div>

                <div id="submitted-section">
                    <h3>Submitted Cards:</h3>
                    <div class="submitted-cards" id="submitted-cards">
                        <?php foreach ($submittedCards as $card): ?>
                            <div class="submitted-card" data-player-id="<?= $card['player_id'] ?>">
                                <?= htmlspecialchars($card['text']) ?>
                                <?php if ($card['is_winner']): ?>
                                    <div style="margin-top: 10px; color: #0f0; font-weight: bold;">WINNER!</div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div id="winner-picker-section">
                        <h3>Pick a Winner:</h3>
                        <div id="winner-picker"></div>
                    </div>
                </div>

                <div id="black-card-section">
                    <h3>Black Card:</h3>
                    <div class="black-card" id="black-card">
                        <?= !empty($blackCard) ? nl2br(htmlspecialchars($blackCard['text'])) : '' ?>
                    </div>
                </div>

                <div id="winner-section">
                    <h3>Round Winner:</h3>
                    <div class="winner" id="winner-text">
                        <?= $winner ? htmlspecialchars($winner['nickname']) . ' (<span style="color: #0f0;">+1 point</span>)' : '' ?>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>
    <script>
        document.addEventListener('DOMContentLoaded', async function() {
            const gameContainer = document.getElementById('game-container');
            const infoPanel = document.getElementById('info-panel');
            if (!gameContainer || !infoPanel) {
                return;
            }

            const pixiCanvas = document.createElement('canvas');
            const app = new PIXI.Application();
            await app.init({
                canvas: pixiCanvas,
                width: window.innerWidth - 300,
                height: window.innerHeight,
                backgroundColor: 0x000000
            });
            gameContainer.appendChild(pixiCanvas);

            const background = new PIXI.Graphics();
            app.stage.addChild(background);

            function drawBackground() {
                background.clear();
                background.beginFill(0x000033);
                background.drawRect(0, 0, app.screen.width, app.screen.height);
                background.endFill();
            }

            drawBackground();

            window.addEventListener('resize', () => {
                app.renderer.resize(window.innerWidth - 300, window.innerHeight);
                drawBackground();
            });

            let selectedCardId = null;
            let lastWinner = null;

            function showWinnerNotification(winner) {
                const notification = document.createElement('div');
                notification.style.position = 'fixed';
                notification.style.top = '20px';
                notification.style.left = '50%';
                notification.style.transform = 'translateX(-50%)';
                notification.style.background = 'rgba(0, 100, 0, 0.85)';
                notification.style.color = '#fff';
                notification.style.padding = '15px 30px';
                notification.style.borderRadius = '10px';
                notification.style.fontSize = '24px';
                notification.style.zIndex = '1000';
                notification.textContent = `${winner} wins the round!`;
                document.body.appendChild(notification);
                setTimeout(() => notification.remove(), 3000);
            }

            function postAction(body) {
                return fetch('<?= $_SERVER['PHP_SELF'] ?>', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body
                }).then(response => response.json());
            }

            function renderPlayers(players) {
                const playerList = document.getElementById('player-list');
                if (!playerList) {
                    return;
                }

                playerList.innerHTML = '<h3>Players:</h3>';
                players.forEach((player) => {
                    const item = document.createElement('div');
                    item.className = 'player-item';

                    const name = document.createElement('span');
                    const nickname = player.nickname || 'Anonymous';
                    name.textContent = `${nickname} (${player.score ?? 0})`;
                    item.appendChild(name);

                    if (player.is_host) {
                        const host = document.createElement('span');
                        host.className = 'host-badge';
                        host.textContent = 'HOST';
                        item.appendChild(host);
                    }

                    if (player.is_judge) {
                        const judge = document.createElement('span');
                        judge.style.color = '#ff0';
                        judge.style.marginLeft = '10px';
                        judge.textContent = 'JUDGE';
                        item.appendChild(judge);
                    } else if (player.is_turn) {
                        const turn = document.createElement('span');
                        turn.style.color = '#0f0';
                        turn.style.marginLeft = '10px';
                        turn.textContent = 'CAN SUBMIT';
                        item.appendChild(turn);
                    }

                    playerList.appendChild(item);
                });
            }

            function renderHand(state) {
                const handSection = document.getElementById('hand-section');
                const handContainer = document.getElementById('hand-container');
                const submitBtn = document.getElementById('submit-card-btn');
                if (!handSection || !handContainer || !submitBtn) {
                    return;
                }

                const canSubmit = state.status === 'playing' && state.is_player_turn && !state.round_winner;
                handSection.style.display = canSubmit ? 'block' : 'none';
                if (!canSubmit) {
                    selectedCardId = null;
                    return;
                }

                handContainer.innerHTML = '';
                const handCards = state.player_hand || [];
                const cardIds = handCards.map(card => Number(card.id));
                if (!cardIds.includes(Number(selectedCardId))) {
                    selectedCardId = null;
                }

                handCards.forEach((card) => {
                    const cardEl = document.createElement('div');
                    cardEl.className = 'hand-card';
                    cardEl.dataset.cardId = card.id;
                    cardEl.textContent = card.text;
                    if (Number(selectedCardId) === Number(card.id)) {
                        cardEl.classList.add('selected');
                    }
                    handContainer.appendChild(cardEl);
                });

                submitBtn.disabled = !selectedCardId;
            }

            function renderSubmittedCards(state) {
                const submittedSection = document.getElementById('submitted-section');
                const submittedCardsEl = document.getElementById('submitted-cards');
                const pickerSection = document.getElementById('winner-picker-section');
                const winnerPicker = document.getElementById('winner-picker');
                if (!submittedSection || !submittedCardsEl || !pickerSection || !winnerPicker) {
                    return;
                }

                const submittedCards = state.submitted_cards || [];
                const showSubmitted = state.status === 'playing' && submittedCards.length > 0;
                submittedSection.style.display = showSubmitted ? 'block' : 'none';
                if (!showSubmitted) {
                    winnerPicker.innerHTML = '';
                    pickerSection.style.display = 'none';
                    return;
                }

                submittedCardsEl.innerHTML = '';
                submittedCards.forEach((card) => {
                    const cardEl = document.createElement('div');
                    cardEl.className = 'submitted-card';
                    cardEl.dataset.playerId = card.player_id;
                    cardEl.textContent = card.text;
                    if (card.is_winner) {
                        cardEl.classList.add('winner');
                        const winnerLabel = document.createElement('div');
                        winnerLabel.style.marginTop = '10px';
                        winnerLabel.style.color = '#0f0';
                        winnerLabel.style.fontWeight = 'bold';
                        winnerLabel.textContent = 'WINNER!';
                        cardEl.appendChild(winnerLabel);
                    }
                    submittedCardsEl.appendChild(cardEl);
                });

                if (state.can_pick_winner) {
                    pickerSection.style.display = 'block';
                    winnerPicker.innerHTML = '';
                    submittedCards.forEach((card) => {
                        const button = document.createElement('button');
                        button.className = 'button';
                        button.dataset.playerId = card.player_id;
                        button.textContent = card.player_nickname || 'Anonymous';
                        winnerPicker.appendChild(button);
                    });
                } else {
                    pickerSection.style.display = 'none';
                    winnerPicker.innerHTML = '';
                }
            }

            function renderState(state) {
                const statusEl = document.querySelector('.status');
                const roundInfoEl = document.getElementById('round-info');
                const blackCardEl = document.getElementById('black-card');
                const winnerTextEl = document.getElementById('winner-text');
                const winnerSection = document.getElementById('winner-section');
                const startContainer = document.getElementById('start-game-container');
                const turnHint = document.getElementById('turn-hint');

                if (statusEl) {
                    statusEl.textContent = `Game Status: ${state.status.charAt(0).toUpperCase() + state.status.slice(1)}`;
                    statusEl.className = `status ${state.status}`;
                }

                if (roundInfoEl) {
                    roundInfoEl.textContent = `Round: ${state.current_round}`;
                }

                if (startContainer) {
                    if (state.status === 'waiting' && state.is_host) {
                        startContainer.innerHTML = '<button class="button" id="start-game-btn">Start Game</button>';
                    } else if (state.status === 'waiting') {
                        startContainer.textContent = 'Waiting for host to start the game...';
                    } else {
                        startContainer.innerHTML = '';
                    }
                }

                if (turnHint) {
                    if (state.status !== 'playing') {
                        turnHint.textContent = '';
                    } else if (state.is_judge) {
                        const needed = state.expected_submissions || 0;
                        const got = state.received_submissions || 0;
                        turnHint.textContent = `You are the judge. ${got}/${needed} cards submitted.`;
                    } else if (state.is_player_turn) {
                        turnHint.textContent = 'Select one white card and submit it.';
                    } else {
                        turnHint.textContent = 'Waiting for the judge or other players.';
                    }
                }

                renderPlayers(state.players || []);
                renderHand(state);
                renderSubmittedCards(state);

                if (blackCardEl) {
                    blackCardEl.innerHTML = state.black_card ? state.black_card.text.replace(/\n/g, '<br>') : '';
                }

                if (winnerSection && winnerTextEl) {
                    if (state.round_winner) {
                        winnerSection.style.display = 'block';
                        winnerTextEl.innerHTML = `${state.round_winner} (<span style="color: #0f0;">+1 point</span>)`;
                    } else {
                        winnerSection.style.display = 'none';
                        winnerTextEl.innerHTML = '';
                    }
                }

                if (state.round_winner && state.round_winner !== lastWinner) {
                    lastWinner = state.round_winner;
                    showWinnerNotification(state.round_winner);
                } else if (!state.round_winner) {
                    lastWinner = null;
                }
            }

            async function updateGameState() {
                try {
                    const response = await fetch('game_state.php?game_id=<?= $gameId ?>&player_id=<?= $playerId ?>&t=' + Date.now());
                    const state = await response.json();
                    if (state.error) {
                        return;
                    }
                    renderState(state);
                } catch (error) {
                    console.error('Error updating game state:', error);
                }
            }

            infoPanel.addEventListener('click', async (event) => {
                const handCard = event.target.closest('.hand-card');
                if (handCard) {
                    selectedCardId = Number(handCard.dataset.cardId);
                    document.querySelectorAll('.hand-card').forEach((el) => el.classList.remove('selected'));
                    handCard.classList.add('selected');
                    const submitBtn = document.getElementById('submit-card-btn');
                    if (submitBtn) {
                        submitBtn.disabled = false;
                    }
                    return;
                }

                if (event.target.id === 'start-game-btn') {
                    try {
                        const result = await postAction('action=start_game');
                        if (!result.success) {
                            alert(result.error || 'Failed to start game');
                        }
                    } catch (error) {
                        alert('Failed to start game');
                    }
                    return;
                }

                if (event.target.id === 'submit-card-btn') {
                    if (!selectedCardId) {
                        return;
                    }
                    try {
                        const result = await postAction(`action=submit_card&card_id=${selectedCardId}`);
                        if (!result.success) {
                            alert(result.error || 'Failed to submit card');
                        } else {
                            selectedCardId = null;
                        }
                    } catch (error) {
                        alert('Failed to submit card');
                    }
                    return;
                }

                const winnerButton = event.target.closest('#winner-picker button');
                if (winnerButton) {
                    const winnerId = Number(winnerButton.dataset.playerId);
                    if (!winnerId) {
                        return;
                    }
                    try {
                        const result = await postAction(`action=pick_winner&winner_id=${winnerId}`);
                        if (!result.success) {
                            alert(result.error || 'Failed to pick winner');
                        }
                    } catch (error) {
                        alert('Failed to pick winner');
                    }
                }
            });

            updateGameState();
            setInterval(updateGameState, 1000);
        });
    </script>
</body>
</html>
