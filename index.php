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

// Get current active game or create one
$gameId = getActiveGameId();

// Add player to game if not already in it
addPlayerToGame($gameId, $playerId);

// Get game state
$gameState = getGameState($gameId, $playerId);

// Handle card submission via AJAX
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'submit_card') {
    $cardId = isset($_POST['card_id']) ? (int)$_POST['card_id'] : 0;
    if ($cardId > 0) {
        submitCard($gameId, $playerId, $cardId);
        echo json_encode(['success' => true]);
        exit;
    } else {
        echo json_encode(['success' => false, 'error' => 'Invalid card']);
        exit;
    }
}

// Handle game start via AJAX
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'start_game') {
    if (isGameHost($gameId, $playerId)) {
        startGame($gameId);
        echo json_encode(['success' => true]);
        exit;
    } else {
        echo json_encode(['success' => false, 'error' => 'Only host can start game']);
        exit;
    }
}

// Handle picking winner via AJAX
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'pick_winner') {
    $winnerId = isset($_POST['winner_id']) ? (int)$_POST['winner_id'] : 0;
    if ($winnerId > 0 && isGameHost($gameId, $playerId)) {
        pickWinner($gameId, $winnerId);
        echo json_encode(['success' => true]);
        exit;
    } else {
        echo json_encode(['success' => false, 'error' => 'Invalid action']);
        exit;
    }
}

// Get available answer cards for player
$answerCards = getPlayerAnswerCards($playerId);

// Get current black card
$blackCard = getCurrentBlackCard($gameId);

// Determine if it's the player's turn to answer
$isPlayerTurn = isPlayerTurnToAnswer($gameId, $playerId);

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
                
                <?php if ($gameState['status'] === 'waiting'): ?>
                    <?php if (isGameHost($gameId, $playerId)): ?>
                        <button class="button" id="start-game-btn">Start Game</button>
                    <?php else: ?>
                        <p>Waiting for host to start the game...</p>
                    <?php endif; ?>
                <?php endif; ?>
                
                <div class="round-info">
                    Round: <?= $gameState['current_round'] ?>
                </div>
                
                <div class="player-list">
                    <h3>Players:</h3>
                    <?php foreach ($gameState['players'] as $p): ?>
                        <div class="player-item">
                            <?= htmlspecialchars($p['nickname'] ?? 'Anonymous') ?>
                            <?php if ($p['is_host']): ?><span class="host-badge">HOST</span><?php endif; ?>
                            <?php if ($p['is_turn']): ?><span style="color: #0f0;">(Your Turn)</span><?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
                
                <?php if ($gameState['status'] === 'playing' && $isPlayerTurn): ?>
                    <h3>Your Hand:</h3>
                    <div class="hand" id="hand-container">
                        <?php foreach ($answerCards as $card): ?>
                            <div class="hand-card" data-card-id="<?= $card['id'] ?>">
                                <?= htmlspecialchars($card['text']) ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <button class="button" id="submit-card-btn" <?= count($answerCards) < 1 ? 'disabled' : '' ?>>
                        Submit Card
                    </button>
                <?php endif; ?>
                
                <?php if ($gameState['status'] === 'playing' && !$isPlayerTurn && !empty($submittedCards)): ?>
                    <h3>Submitted Cards:</h3>
                    <div class="submitted-cards">
                        <?php foreach ($submittedCards as $card): ?>
                            <div class="submitted-card" data-player-id="<?= $card['player_id'] ?>">
                                <?= htmlspecialchars($card['text']) ?>
                                <?php if ($card['is_winner']): ?>
                                    <div style="margin-top: 10px; color: #0f0; font-weight: bold;">WINNER!</div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    
                    <?php if (isGameHost($gameId, $playerId) && !$winner): ?>
                        <h3>Pick a Winner:</h3>
                        <div id="winner-picker">
                            <?php foreach ($submittedCards as $card): ?>
                                <button class="button" data-player-id="<?= $card['player_id'] ?>">
                                    <?= htmlspecialchars($card['player_nickname'] ?? 'Anonymous') ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
                
                <?php if (!empty($blackCard)): ?>
                    <h3>Black Card:</h3>
                    <div class="black-card">
                        <?= nl2br(htmlspecialchars($blackCard['text'])) ?>
                    </div>
                <?php endif; ?>
                
                <?php if ($winner): ?>
                    <h3>Round Winner:</h3>
                    <div class="winner">
                        <?= htmlspecialchars($winner['nickname']) ?>
                        (<span style="color: #0f0;">+1 point</span>)
                    </div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
    <script>
        // Wait for DOM and PixiJS to load
        document.addEventListener('DOMContentLoaded', async function() {
            const gameContainer = document.getElementById('game-container');
            if (!gameContainer) {
                return;
            }

            // PixiJS setup
            const pixiCanvas = document.createElement('canvas');
            const app = new PIXI.Application();
            await app.init({
                canvas: pixiCanvas,
                width: window.innerWidth - 300,
                height: window.innerHeight,
                backgroundColor: 0x000000
            });
            gameContainer.appendChild(pixiCanvas);
            
            // Handle resize
            window.addEventListener('resize', () => {
                app.renderer.resize(window.innerWidth - 300, window.innerHeight);
            });
            
            // Simple background for now
            const graphics = new PIXI.Graphics();
            graphics.beginFill(0x000033);
            graphics.drawRect(0, 0, app.screen.width, app.screen.height);
            graphics.endFill();
            app.stage.addChild(graphics);
            
            // Game state polling
            let lastRound = 0;
            let lastWinner = null;
            
            async function updateGameState() {
                try {
                    const response = await fetch('game_state.php?game_id=<?= $gameId ?>&player_id=<?= $playerId ?>');
                    const state = await response.json();
                    
                    // Update UI based on state
                    const statusEl = document.querySelector('.status');
                    if (statusEl) {
                        statusEl.textContent = `Game Status: ${state.status.charAt(0).toUpperCase() + state.status.slice(1)}`;
                        statusEl.className = `status ${state.status}`;
                    }

                    const roundInfoEl = document.querySelector('.round-info');
                    if (roundInfoEl) {
                        roundInfoEl.textContent = `Round: ${state.current_round}`;
                    }
                    
                    // Update player list
                    const playerList = document.querySelector('.player-list');
                    if (playerList) {
                        playerList.innerHTML = '<h3>Players:</h3>';
                        state.players.forEach(p => {
                            const playerItem = document.createElement('div');
                            playerItem.className = 'player-item';
                            playerItem.innerHTML = `
                                ${p.nickname || 'Anonymous'}
                                ${p.is_host ? '<span class="host-badge">HOST</span>' : ''}
                                ${p.is_turn ? '<span style="color: #0f0;">(Your Turn)</span>' : ''}
                            `;
                            playerList.appendChild(playerItem);
                        });
                    }
                    
                    // Update black card
                    const blackCardEl = document.querySelector('.black-card');
                    if (blackCardEl) {
                        if (state.black_card) {
                            blackCardEl.innerHTML = state.black_card.text.replace(/\n/g, '<br>');
                        } else {
                            blackCardEl.innerHTML = '';
                        }
                    }
                    
                    // Handle round completion
                    if (state.round_winner && state.round_winner !== lastWinner) {
                        lastWinner = state.round_winner;
                        showWinnerNotification(state.round_winner);
                    }
                    
                    // Update hand if it's player's turn
                    if (state.is_player_turn && state.player_hand) {
                        updateHand(state.player_hand);
                    }
                    
                    // Update submitted cards
                    if (state.submitted_cards) {
                        updateSubmittedCards(state.submitted_cards);
                    }
                    
                } catch (error) {
                    console.error('Error updating game state:', error);
                }
            }
            
            function showWinnerNotification(winner) {
                const notification = document.createElement('div');
                notification.style.position = 'fixed';
                notification.style.top = '20px';
                notification.style.left = '50%';
                notification.style.transform = 'translateX(-50%)';
                notification.style.background = 'rgba(0, 100, 0, 0.8)';
                notification.style.color = '#fff';
                notification.style.padding = '15px 30px';
                notification.style.borderRadius = '10px';
                notification.style.fontSize = '24px';
                notification.style.zIndex = '1000';
                notification.innerHTML = `${winner} wins the round!`;
                document.body.appendChild(notification);
                
                setTimeout(() => {
                    notification.remove();
                }, 3000);
            }
            
            function updateHand(cards) {
                const handContainer = document.getElementById('hand-container');
                if (!handContainer) {
                    return;
                }
                handContainer.innerHTML = '';
                cards.forEach(card => {
                    const cardEl = document.createElement('div');
                    cardEl.className = 'hand-card';
                    cardEl.dataset.cardId = card.id;
                    cardEl.textContent = card.text;
                    cardEl.addEventListener('click', () => {
                        document.querySelectorAll('.hand-card').forEach(c => c.classList.remove('selected'));
                        cardEl.classList.add('selected');
                    });
                    handContainer.appendChild(cardEl);
                });
                
                // Enable submit button if a card is selected
                const submitBtn = document.getElementById('submit-card-btn');
                if (!submitBtn) {
                    return;
                }
                submitBtn.disabled = true;
                handContainer.addEventListener('click', () => {
                    const selected = handContainer.querySelector('.hand-card.selected');
                    submitBtn.disabled = !selected;
                });
            }
            
            function updateSubmittedCards(cards) {
                const submittedContainer = document.querySelector('.submitted-cards');
                if (!submittedContainer) {
                    return;
                }
                submittedContainer.innerHTML = '';
                cards.forEach(card => {
                    const cardEl = document.createElement('div');
                    cardEl.className = 'submitted-card';
                    cardEl.dataset.playerId = card.player_id;
                    cardEl.textContent = card.text;
                    if (card.is_winner) {
                        cardEl.classList.add('winner');
                        cardEl.innerHTML += '<div style="margin-top: 10px; color: #0f0; font-weight: bold;">WINNER!</div>';
                    }
                    submittedContainer.appendChild(cardEl);
                });
            }
            
            // Event listeners
            const startGameBtn = document.getElementById('start-game-btn');
            startGameBtn?.addEventListener('click', async () => {
                try {
                    const response = await fetch('<?= $_SERVER['PHP_SELF'] ?>', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: 'action=start_game'
                    });
                    const result = await response.json();
                    if (result.success) {
                        // Game started, UI will update via polling
                    } else {
                        alert(result.error || 'Failed to start game');
                    }
                } catch (error) {
                    console.error('Error starting game:', error);
                    alert('Failed to start game');
                }
            });
            
            const submitCardBtn = document.getElementById('submit-card-btn');
            submitCardBtn?.addEventListener('click', async () => {
                const selectedCard = document.querySelector('.hand-card.selected');
                if (!selectedCard) return;
                
                try {
                    const response = await fetch('<?= $_SERVER['PHP_SELF'] ?>', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: `action=submit_card&card_id=${selectedCard.dataset.cardId}`
                    });
                    const result = await response.json();
                    if (result.success) {
                        // Card submitted, UI will update via polling
                        selectedCard.classList.remove('selected');
                    } else {
                        alert(result.error || 'Failed to submit card');
                    }
                } catch (error) {
                    console.error('Error submitting card:', error);
                    alert('Failed to submit card');
                }
            });
            
            const winnerPicker = document.getElementById('winner-picker');
            winnerPicker?.addEventListener('click', async (e) => {
                if (e.target.tagName === 'BUTTON') {
                    const playerId = e.target.dataset.playerId;
                    try {
                        const response = await fetch('<?= $_SERVER['PHP_SELF'] ?>', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                            body: `action=pick_winner&winner_id=${playerId}`
                        });
                        const result = await response.json();
                        if (result.success) {
                            // Winner picked, UI will update via polling
                        } else {
                            alert(result.error || 'Failed to pick winner');
                        }
                    } catch (error) {
                        console.error('Error picking winner:', error);
                        alert('Failed to pick winner');
                    }
                }
            });
            
            // Initial load and polling
            updateGameState();
            setInterval(updateGameState, 1000); // Poll every second
        });
    </script>
</body>
</html>
