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

// Handle nickname change via AJAX
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'change_nickname') {
    $newNickname = trim($_POST['nickname'] ?? '');
    if ($newNickname === '') {
        echo json_encode(['success' => false, 'error' => 'Nickname cannot be empty']);
        exit;
    }
    if (mb_strlen($newNickname) > 50) {
        echo json_encode(['success' => false, 'error' => 'Nickname must be at most 50 characters']);
        exit;
    }

    $stmt = $pdo->prepare("UPDATE players SET nickname = ? WHERE id = ?");
    $ok = $stmt->execute([$newNickname, $playerId]);
    if ($ok) {
        $_SESSION['nickname'] = $newNickname;
        setcookie('nickname', $newNickname, time() + (86400 * 30), "/");
    }

    echo json_encode([
        'success' => $ok,
        'error' => $ok ? null : 'Failed to change nickname'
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

// Handle game stop via AJAX
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'stop_game') {
    if (isGameHost($gameId, $playerId)) {
        $ok = stopGame($gameId);
        if ($ok) {
            unset($_SESSION['game_id']);
        }
        echo json_encode([
            'success' => $ok,
            'error' => $ok ? null : 'Failed to stop game'
        ]);
        exit;
    } else {
        echo json_encode(['success' => false, 'error' => 'Only host can stop game']);
        exit;
    }
}

// Allow claiming host when current host is offline.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'claim_host') {
    $ok = claimHostIfOffline((int)$gameId, (int)$playerId);
    echo json_encode([
        'success' => $ok,
        'error' => $ok ? null : 'Host is not offline long enough or you are not in this game.'
    ]);
    exit;
}

// Handle player removal (round host/judge only)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'remove_player') {
    $targetPlayerId = isset($_POST['target_player_id']) ? (int)$_POST['target_player_id'] : 0;
    if ($targetPlayerId <= 0) {
        echo json_encode(['success' => false, 'error' => 'Invalid player']);
        exit;
    }

    $ok = removePlayerFromGame((int)$gameId, (int)$playerId, (int)$targetPlayerId);
    echo json_encode([
        'success' => $ok,
        'error' => $ok ? null : 'Only the round host can remove players (and not themselves).'
    ]);
    exit;
}

// Handle refunding the player's hand once per round
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'refund_hand') {
    $ok = refundPlayerHand($gameId, $playerId);
    echo json_encode([
        'success' => $ok,
        'error' => $ok ? null : 'Refund unavailable. You may only refund once per round before submitting.'
    ]);
    exit;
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
        .round-timer {
            background: rgba(255, 255, 255, 0.08);
            padding: 8px 10px;
            border-radius: 5px;
            margin: 8px 0 14px 0;
            color: #ffef9b;
            font-size: 14px;
        }
        .round-timer.expired {
            color: #ff8e8e;
        }

        :root {
            --bg-0: #060915;
            --bg-1: #0e152b;
            --bg-2: #111c38;
            --panel-w: 380px;
            --text: #eef3ff;
            --muted: #97a6cf;
            --accent: #51d0ff;
            --ok: #7dff91;
            --warn: #ffda6b;
            --danger: #ff6d7f;
            --card: rgba(13, 20, 40, 0.82);
            --line: rgba(145, 175, 255, 0.22);
            --radius: 14px;
        }

        body {
            background:
                radial-gradient(900px 500px at 0% 0%, #1a2452 0%, transparent 60%),
                radial-gradient(700px 400px at 85% 75%, #0f3b5c 0%, transparent 60%),
                var(--bg-0);
            color: var(--text);
            font-family: "Segoe UI", "Inter", "Trebuchet MS", sans-serif;
            overflow: hidden;
        }

        .container {
            display: grid;
            grid-template-columns: 1fr var(--panel-w);
            gap: 12px;
            height: 100vh;
            padding: 12px;
        }

        #game-container {
            border: 1px solid var(--line);
            border-radius: var(--radius);
            overflow: hidden;
            min-width: 0;
            background: rgba(5, 8, 20, 0.75);
            padding: 14px;
        }

        .game-board {
            height: 100%;
            display: grid;
            grid-template-rows: auto auto 1fr auto;
            gap: 12px;
        }

        .board-meta {
            display: flex;
            justify-content: space-between;
            gap: 10px;
            flex-wrap: wrap;
            color: var(--muted);
            font-size: 13px;
        }

        .board-black-card {
            border: 1px solid rgba(255, 255, 255, 0.22);
            border-radius: 16px;
            background: #101317;
            color: #f7f7f7;
            padding: 18px;
            min-height: 120px;
            font-size: 24px;
            line-height: 1.3;
            display: flex;
            align-items: center;
        }

        .board-submissions {
            overflow: auto;
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(180px, 1fr));
            gap: 10px;
            align-content: start;
        }

        .board-sub-card {
            background: rgba(255, 255, 255, 0.96);
            color: #141414;
            border-radius: 12px;
            border: 1px solid rgba(0, 0, 0, 0.2);
            padding: 12px;
            min-height: 120px;
            font-size: 14px;
            line-height: 1.25;
        }

        .board-sub-card.winner {
            background: #16381b;
            color: #e5ffe8;
            border-color: #35ca5d;
        }

        .board-footer {
            color: var(--muted);
            font-size: 13px;
        }

        #info-panel {
            width: auto;
            background: linear-gradient(180deg, rgba(10, 17, 34, 0.95), rgba(8, 12, 24, 0.95));
            border: 1px solid var(--line);
            border-radius: var(--radius);
            padding: 12px;
            overflow-y: auto;
            backdrop-filter: blur(8px);
        }

        .panel-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            margin-bottom: 8px;
        }

        .panel-title {
            font-size: 13px;
            letter-spacing: 0.08em;
            color: var(--muted);
            text-transform: uppercase;
        }

        #panel-collapse-btn {
            background: rgba(81, 208, 255, 0.15);
            color: var(--accent);
            border: 1px solid rgba(81, 208, 255, 0.35);
            border-radius: 999px;
            padding: 6px 10px;
            cursor: pointer;
            font-size: 12px;
        }

        .container.panel-collapsed {
            grid-template-columns: 1fr 58px;
        }

        .container.panel-collapsed #info-panel {
            overflow: hidden;
            padding: 10px 8px;
        }

        .container.panel-collapsed #info-panel > *:not(.panel-top) {
            display: none !important;
        }

        .status {
            border: 1px solid rgba(125, 255, 145, 0.35);
            background: rgba(55, 120, 75, 0.22);
            border-radius: 10px;
            margin: 6px 0;
        }

        .status.waiting {
            border-color: rgba(255, 218, 107, 0.45);
            background: rgba(122, 103, 38, 0.25);
        }

        .status.finished {
            border-color: rgba(255, 109, 127, 0.45);
            background: rgba(122, 44, 57, 0.24);
        }

        .round-info,
        .round-timer,
        #turn-hint {
            border: 1px solid var(--line);
            border-radius: 10px;
            background: var(--card);
            margin: 6px 0;
        }

        #turn-hint {
            padding: 10px;
            color: var(--muted);
        }

        .section {
            border: 1px solid var(--line);
            border-radius: 12px;
            background: var(--card);
            margin-top: 10px;
            overflow: hidden;
        }

        .section > summary {
            list-style: none;
            cursor: pointer;
            padding: 10px 12px;
            font-weight: 600;
            user-select: none;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .section > summary::-webkit-details-marker {
            display: none;
        }

        .section > summary::after {
            content: "▾";
            color: var(--muted);
            font-size: 13px;
        }

        .section:not([open]) > summary::after {
            content: "▸";
        }

        .section-body {
            padding: 8px 10px 12px 10px;
        }

        .collapsed-section {
            display: none !important;
        }

        .player-item {
            border: 1px solid rgba(168, 190, 255, 0.2);
            background: rgba(255, 255, 255, 0.04);
        }

        .hand {
            gap: 8px;
            margin: 8px 0;
            max-height: 40vh;
            overflow: auto;
        }

        .hand-card {
            width: calc(50% - 4px);
            min-height: 124px;
            height: auto;
            padding: 10px;
            border: 1px solid rgba(17, 20, 30, 0.35);
        }

        .hand-card.selected {
            background: #e8f7ff;
            border-color: #4dc9ff;
            box-shadow: 0 0 0 2px rgba(77, 201, 255, 0.28) inset;
        }

        .submitted-cards {
            gap: 10px;
            margin: 8px 0;
            flex-wrap: wrap;
        }

        .submitted-card {
            min-width: 0;
            width: 100%;
            border: 1px solid rgba(17, 20, 30, 0.35);
        }

        .button {
            border: 1px solid rgba(255, 255, 255, 0.14);
            background: linear-gradient(180deg, #66dcff, #3db6e0);
            color: #031322;
            font-weight: 700;
            margin: 6px 0;
        }

        .button:disabled {
            background: #445062;
            color: #b5bfd8;
            border-color: transparent;
        }

        .black-card {
            font-size: 18px;
            line-height: 1.35;
            margin: 6px 0 0 0;
            min-height: 90px;
        }

        .winner {
            border-radius: 10px;
            padding: 10px;
            color: #04200a;
            font-weight: 700;
        }

        @media (max-width: 1080px) {
            :root { --panel-w: 340px; }
        }

        @media (max-width: 860px) {
            .container {
                grid-template-columns: 1fr;
                grid-template-rows: 48vh 1fr;
                padding: 8px;
            }

            #info-panel {
                min-height: 0;
            }

            .container.panel-collapsed {
                grid-template-columns: 1fr;
                grid-template-rows: 1fr 58px;
            }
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
            <div id="game-container">
                <div class="game-board">
                    <div class="board-meta">
                        <div id="board-meta-left">Round --</div>
                        <div id="board-meta-right">Waiting</div>
                    </div>
                    <div class="board-black-card" id="board-black-card">Waiting for black card...</div>
                    <div class="board-submissions" id="board-submissions"></div>
                    <div class="board-footer" id="board-footer">Submissions will appear here.</div>
                </div>
            </div>
            <div id="info-panel">
                <div class="panel-top">
                    <div class="panel-title">Game Controls</div>
                    <button id="panel-collapse-btn" type="button">Hide</button>
                </div>
                <div id="quick-toggles" style="display:flex; gap:6px; flex-wrap:wrap; margin: 4px 0 8px 0;">
                    <button class="button" id="toggle-hand-btn" style="margin:0; padding:6px 10px;">Hand</button>
                    <button class="button" id="toggle-submitted-btn" style="margin:0; padding:6px 10px;">Submitted</button>
                    <button class="button" id="toggle-blackcard-btn" style="margin:0; padding:6px 10px;">Black Card</button>
                    <button class="button" id="toggle-players-btn" style="margin:0; padding:6px 10px;">Players</button>
                </div>
                <div class="status <?= $gameState['status'] ?>">
                    Game Status: <?= ucfirst($gameState['status']) ?>
                </div>
                <div style="margin: 8px 0 12px 0;">
                    <div style="font-size: 12px; color:#bbb; margin-bottom:4px;">Your nickname</div>
                    <div style="display:flex; gap:6px;">
                        <input
                            id="nickname-input"
                            type="text"
                            maxlength="50"
                            value="<?= htmlspecialchars($nickname) ?>"
                            style="flex:1; padding:6px 8px; border-radius:4px; border:1px solid #444; background:#111; color:#fff;"
                        />
                        <button class="button" id="change-nickname-btn" style="margin:0; padding:8px 10px;">Change</button>
                    </div>
                </div>

                <div id="start-game-container"></div>

                <div class="round-info" id="round-info">
                    Round: <?= $gameState['current_round'] ?>
                </div>
                <div class="round-timer" id="round-timer">Round timer: --</div>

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
                <button class="button" id="refund-hand-btn" style="display:none; margin-left:10px; background:#4d90fe;">Refund Hand</button>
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
            const layoutContainer = document.querySelector('.container');
            if (!gameContainer || !infoPanel) {
                return;
            }

            const panelToggleBtn = document.getElementById('panel-collapse-btn');
            panelToggleBtn?.addEventListener('click', () => {
                layoutContainer?.classList.toggle('panel-collapsed');
                const collapsed = layoutContainer?.classList.contains('panel-collapsed');
                panelToggleBtn.textContent = collapsed ? 'Show' : 'Hide';
                setTimeout(() => window.dispatchEvent(new Event('resize')), 80);
            });

            function setSectionToggle(buttonId, sectionId) {
                const button = document.getElementById(buttonId);
                const section = document.getElementById(sectionId);
                button?.addEventListener('click', () => {
                    if (!section) return;
                    section.classList.toggle('collapsed-section');
                    const hidden = section.classList.contains('collapsed-section');
                    button.style.opacity = hidden ? '0.6' : '1';
                    window.dispatchEvent(new Event('resize'));
                });
            }

            setSectionToggle('toggle-hand-btn', 'hand-section');
            setSectionToggle('toggle-submitted-btn', 'submitted-section');
            setSectionToggle('toggle-blackcard-btn', 'black-card-section');
            setSectionToggle('toggle-players-btn', 'player-list');

            function renderBoardState(state) {
                const metaLeft = document.getElementById('board-meta-left');
                const metaRight = document.getElementById('board-meta-right');
                const blackCard = document.getElementById('board-black-card');
                const submissions = document.getElementById('board-submissions');
                const footer = document.getElementById('board-footer');

                if (metaLeft) {
                    const got = state.received_submissions || 0;
                    const need = state.expected_submissions || 0;
                    const timer = Number.isFinite(Number(state.round_seconds_left)) ? `${state.round_seconds_left}s` : '--';
                    metaLeft.textContent = `Round ${state.current_round} • ${got}/${need} submitted • ${timer}`;
                }
                if (metaRight) {
                    metaRight.textContent = `Status: ${state.status}`;
                }
                if (blackCard) {
                    blackCard.innerHTML = state.black_card ? state.black_card.text.replace(/\n/g, '<br>') : 'Waiting for black card...';
                }
                if (submissions) {
                    submissions.innerHTML = '';
                    const cards = state.submitted_cards || [];
                    if (cards.length === 0) {
                        const empty = document.createElement('div');
                        empty.className = 'board-sub-card';
                        empty.textContent = 'No submissions yet.';
                        submissions.appendChild(empty);
                    } else {
                        cards.forEach((card) => {
                            const el = document.createElement('div');
                            el.className = `board-sub-card${card.is_winner ? ' winner' : ''}`;
                            el.textContent = card.text || '';
                            submissions.appendChild(el);
                        });
                    }
                }
                if (footer) {
                    if (state.round_winner) {
                        footer.textContent = `${state.round_winner} won this round.`;
                    } else if (state.is_judge) {
                        footer.textContent = state.can_pick_winner ? 'You can pick the winner now.' : 'Waiting for submissions.';
                    } else if (state.is_player_turn) {
                        footer.textContent = 'Pick a card on the right panel and submit.';
                    } else {
                        footer.textContent = 'Waiting for judge decision.';
                    }
                }
            }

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

                    if (window.__canManagePlayers && Number(window.__selfPlayerId) !== Number(player.id)) {
                        const removeBtn = document.createElement('button');
                        removeBtn.className = 'button remove-player-btn';
                        removeBtn.dataset.playerId = player.id;
                        removeBtn.style.marginLeft = '10px';
                        removeBtn.style.padding = '4px 8px';
                        removeBtn.style.background = '#ff6d7f';
                        removeBtn.textContent = 'Remove';
                        item.appendChild(removeBtn);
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

                const refundBtn = document.getElementById('refund-hand-btn');
                const canSubmit = state.status === 'playing' && state.is_player_turn && !state.round_winner;
                handSection.style.display = canSubmit ? 'block' : 'none';
                if (refundBtn) {
                    refundBtn.style.display = state.can_refund_hand && canSubmit ? 'inline-block' : 'none';
                }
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
                window.__selfPlayerId = <?= (int)$playerId ?>;
                window.__canManagePlayers = !!state.can_manage_players;
                const statusEl = document.querySelector('.status');
                const roundInfoEl = document.getElementById('round-info');
                const blackCardEl = document.getElementById('black-card');
                const winnerTextEl = document.getElementById('winner-text');
                const winnerSection = document.getElementById('winner-section');
                const startContainer = document.getElementById('start-game-container');
                const turnHint = document.getElementById('turn-hint');
                const roundTimerEl = document.getElementById('round-timer');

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
                    } else if (state.status === 'playing' && state.is_host) {
                        startContainer.innerHTML = '<button class="button" id="stop-game-btn" style="background:#ff6b6b;">Stop Game</button>';
                    } else if (state.host_offline && !state.is_host) {
                        const seconds = Number(state.host_offline_seconds || 0);
                        startContainer.innerHTML = `<button class="button" id="claim-host-btn" style="background:#ffd166;">Claim Host</button><div style="font-size:12px;color:#bbb;">Host offline for ${seconds}s</div>`;
                    } else if (state.status === 'waiting') {
                        startContainer.textContent = 'Waiting for host to start the game...';
                    } else if (state.status === 'finished') {
                        startContainer.textContent = 'Game finished.';
                    } else {
                        startContainer.innerHTML = '';
                    }
                }

                if (roundTimerEl) {
                    const hasTimer = Number.isFinite(Number(state.round_seconds_left));
                    if (!hasTimer || state.status !== 'playing') {
                        roundTimerEl.textContent = 'Round timer: --';
                        roundTimerEl.classList.remove('expired');
                    } else {
                        const left = Math.max(0, Number(state.round_seconds_left));
                        const limit = Number(state.round_time_limit_seconds) || 0;
                        roundTimerEl.textContent = `Round timer: ${left}s / ${limit}s`;
                        roundTimerEl.classList.toggle('expired', !!state.round_expired);
                    }
                }

                if (turnHint) {
                    if (state.status !== 'playing') {
                        turnHint.textContent = '';
                    } else if (state.round_expired) {
                        turnHint.textContent = 'Round timer expired. Waiting for auto-resolution.';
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
                renderBoardState(state);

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

                if (event.target.id === 'claim-host-btn') {
                    try {
                        const result = await postAction('action=claim_host');
                        if (!result.success) {
                            alert(result.error || 'Failed to claim host');
                        } else {
                            updateGameState();
                        }
                    } catch (error) {
                        alert('Failed to claim host');
                    }
                    return;
                }

                if (event.target.id === 'change-nickname-btn') {
                    const nicknameInput = document.getElementById('nickname-input');
                    const newNickname = nicknameInput ? nicknameInput.value.trim() : '';
                    if (!newNickname) {
                        alert('Nickname cannot be empty');
                        return;
                    }
                    try {
                        const body = `action=change_nickname&nickname=${encodeURIComponent(newNickname)}`;
                        const result = await postAction(body);
                        if (!result.success) {
                            alert(result.error || 'Failed to change nickname');
                        } else {
                            updateGameState();
                        }
                    } catch (error) {
                        alert('Failed to change nickname');
                    }
                    return;
                }

                if (event.target.id === 'stop-game-btn') {
                    if (!confirm('Stop this game now? This will end the current match.')) {
                        return;
                    }
                    try {
                        const result = await postAction('action=stop_game');
                        if (!result.success) {
                            alert(result.error || 'Failed to stop game');
                        } else {
                            window.location.reload();
                        }
                    } catch (error) {
                        alert('Failed to stop game');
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

                if (event.target.id === 'refund-hand-btn') {
                    try {
                        const result = await postAction('action=refund_hand');
                        if (!result.success) {
                            alert(result.error || 'Failed to refund your hand');
                        } else {
                            selectedCardId = null;
                            updateGameState();
                        }
                    } catch (error) {
                        alert('Failed to refund your hand');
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

                const removeButton = event.target.closest('.remove-player-btn');
                if (removeButton) {
                    const targetPlayerId = Number(removeButton.dataset.playerId);
                    if (!targetPlayerId) {
                        return;
                    }
                    if (!confirm('Remove this player from the current game?')) {
                        return;
                    }
                    try {
                        const result = await postAction(`action=remove_player&target_player_id=${targetPlayerId}`);
                        if (!result.success) {
                            alert(result.error || 'Failed to remove player');
                        } else {
                            updateGameState();
                        }
                    } catch (error) {
                        alert('Failed to remove player');
                    }
                }
            });

            updateGameState();
            setInterval(updateGameState, 1000);
        });
    </script>
</body>
</html>
