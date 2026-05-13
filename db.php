<?php
// Load environment variables from .env file
$env = parse_ini_file('.env', true);
if (!$env) {
    $env = [];
    $lines = file('.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (strpos($line, '=') !== false && !str_starts_with(trim($line), '#')) {
            list($key, $value) = explode('=', $line, 2);
            $env[trim($key)] = trim($value);
        }
    }
}

$dbHost = $env['DB_HOST'] ?? 'localhost';
$dbName = $env['DB_NAME'] ?? 'cah_game';
$dbUser = $env['DB_USER'] ?? 'root';
$dbPass = $env['DB_PASS'] ?? '';

try {
    $pdo = new PDO("mysql:host=$dbHost;dbname=$dbName;charset=utf8mb4", $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    die("Database connection failed: " . $e->getMessage());
}

// Helper functions
function getOrCreatePlayer($ip) {
    global $pdo;
    
    // Try to get existing player
    $stmt = $pdo->prepare("SELECT id FROM players WHERE ip = ?");
    $stmt->execute([$ip]);
    $player = $stmt->fetch();
    
    if ($player) {
        return $player['id'];
    }
    
    // Create new player
    $stmt = $pdo->prepare("INSERT INTO players (ip) VALUES (?)");
    $stmt->execute([$ip]);
    return (int)$pdo->lastInsertId();
}

function getActiveGameId() {
    global $pdo;
    
    // Get the most recent waiting game or create a new one
    $stmt = $pdo->prepare("SELECT id FROM games WHERE status = 'waiting' ORDER BY created_at DESC LIMIT 1");
    $stmt->execute();
    $game = $stmt->fetch();
    
    if ($game) {
        return $game['id'];
    }
    
    // Create new game
    $stmt = $pdo->prepare("INSERT INTO games (status) VALUES ('waiting')");
    $stmt->execute();
    return (int)$pdo->lastInsertId();
}

function addPlayerToGame($gameId, $playerId) {
    global $pdo;
    
    // Check if player is already in game
    $stmt = $pdo->prepare("SELECT id FROM game_players WHERE game_id = ? AND player_id = ?");
    $stmt->execute([$gameId, $playerId]);
    $exists = $stmt->fetch();
    
    if (!$exists) {
        // Add player to game
        $stmt = $pdo->prepare("INSERT INTO game_players (game_id, player_id) VALUES (?, ?)");
        $stmt->execute([$gameId, $playerId]);
    }
}

function getGameState($gameId, $playerId) {
    global $pdo;
    
    // Get game info
    $stmt = $pdo->prepare("SELECT status, current_round FROM games WHERE id = ?");
    $stmt->execute([$gameId]);
    $game = $stmt->fetch();
    
    if (!$game) {
        return ['status' => 'error', 'current_round' => 0, 'players' => []];
    }
    
    // Get players in game
    $stmt = $pdo->prepare("
        SELECT p.id, p.ip, p.nickname, 
               CASE WHEN gp.player_id = ? THEN 1 ELSE 0 END as is_turn,
               CASE WHEN MIN(gp2.id) = gp.id THEN 1 ELSE 0 END as is_host
        FROM players p
        JOIN game_players gp ON p.id = gp.player_id
        LEFT JOIN game_players gp2 ON gp.game_id = gp2.game_id
        WHERE gp.game_id = ?
        GROUP BY p.id, p.ip, p.nickname, gp.player_id
        ORDER BY is_host DESC, p.id
    ");
    $stmt->execute([$playerId, $gameId]);
    $players = $stmt->fetchAll();
    
    // Determine whose turn it is (simple rotation based on player order)
    $isPlayerTurn = false;
    foreach ($players as $index => $player) {
        if ($player['id'] == $playerId) {
            $isPlayerTurn = ($index % 2 == 0); // Simple alternating turns
            break;
        }
    }
    
    // Update is_turn in players array
    foreach ($players as &$player) {
        $player['is_turn'] = ($player['id'] == $playerId && $isPlayerTurn);
    }
    
    // Get current black card for this round
    $stmt = $pdo->prepare("
        SELECT c.text 
        FROM rounds r
        JOIN cards c ON r.black_card_text = c.text
        WHERE r.game_id = ? AND r.round_number = ?
        ORDER BY r.created_at DESC LIMIT 1
    ");
    $stmt->execute([$gameId, $game['current_round']]);
    $blackCard = $stmt->fetch();
    
    // Get submitted cards for current round
    $stmt = $pdo->prepare("
        SELECT c.text, p.id as player_id, p.nickname as player_nickname, 
               CASE WHEN r.winner_player_id = p.id THEN 1 ELSE 0 END as is_winner
        FROM round_submissions rs
        JOIN cards c ON rs.card_id = c.id
        JOIN players p ON rs.player_id = p.id
        LEFT JOIN rounds r ON rs.game_id = r.game_id AND rs.round_number = r.round_number
        WHERE rs.game_id = ? AND rs.round_number = ?
    ");
    $stmt->execute([$gameId, $game['current_round']]);
    $submittedCards = $stmt->fetchAll();
    
    // Get round winner
    $stmt = $pdo->prepare("
        SELECT p.nickname 
        FROM rounds r
        JOIN players p ON r.winner_player_id = p.id
        WHERE r.game_id = ? AND r.round_number = ? AND r.winner_player_id IS NOT NULL
        ORDER BY r.created_at DESC LIMIT 1
    ");
    $stmt->execute([$gameId, $game['current_round']]);
    $winner = $stmt->fetch();
    
    return [
        'status' => $game['status'],
        'current_round' => $game['current_round'],
        'players' => $players,
        'is_player_turn' => $isPlayerTurn,
        'black_card' => $blackCard ? ['text' => $blackCard['text']] : null,
        'submitted_cards' => $submittedCards,
        'round_winner' => $winner ? $winner['nickname'] : null
    ];
}

function getPlayerAnswerCards($playerId) {
    global $pdo;
    
    // Get 7 random white cards for player's hand
    $stmt = $pdo->prepare("
        SELECT c.id, c.text 
        FROM cards c
        WHERE c.type = 'white'
        ORDER BY RAND()
        LIMIT 7
    ");
    $stmt->execute();
    return $stmt->fetchAll();
}

function getCurrentBlackCard($gameId) {
    global $pdo;
    
    // Get current black card for this round
    $stmt = $pdo->prepare("
        SELECT c.text 
        FROM rounds r
        JOIN cards c ON r.black_card_text = c.text
        WHERE r.game_id = ? AND r.round_number = ?
        ORDER BY r.created_at DESC LIMIT 1
    ");
    $stmt->execute([$gameId, getCurrentRound($gameId)]);
    $blackCard = $stmt->fetch();
    
    return $blackCard ? ['text' => $blackCard['text']] : null;
}

function getCurrentRound($gameId) {
    global $pdo;
    
    $stmt = $pdo->prepare("SELECT current_round FROM games WHERE id = ?");
    $stmt->execute([$gameId]);
    $game = $stmt->fetch();
    
    return $game ? $game['current_round'] : 0;
}

function isPlayerTurnToAnswer($gameId, $playerId) {
    global $pdo;
    
    // Simple implementation: player's turn if they haven't submitted a card this round
    $stmt = $pdo->prepare("
        SELECT COUNT(*) as count 
        FROM round_submissions 
        WHERE game_id = ? AND round_number = (SELECT current_round FROM games WHERE id = ?) AND player_id = ?
    ");
    $stmt->execute([$gameId, $gameId, $playerId]);
    $result = $stmt->fetch();
    
    return $result['count'] == 0;
}

function getSubmittedCardsForRound($gameId) {
    global $pdo;
    
    $stmt = $pdo->prepare("
        SELECT c.text, p.id as player_id, p.nickname as player_nickname
        FROM round_submissions rs
        JOIN cards c ON rs.card_id = c.id
        JOIN players p ON rs.player_id = p.id
        WHERE rs.game_id = ? AND rs.round_number = (SELECT current_round FROM games WHERE id = ?)
    ");
    $stmt->execute([$gameId, $gameId]);
    return $stmt->fetchAll();
}

function getRoundWinner($gameId) {
    global $pdo;
    
    $stmt = $pdo->prepare("
        SELECT p.nickname 
        FROM rounds r
        JOIN players p ON r.winner_player_id = p.id
        WHERE r.game_id = ? AND r.round_number = (SELECT current_round FROM games WHERE id = ?) AND r.winner_player_id IS NOT NULL
        ORDER BY r.created_at DESC LIMIT 1
    ");
    $stmt->execute([$gameId, $gameId]);
    $winner = $stmt->fetch();
    
    return $winner ? ['nickname' => $winner['nickname']] : null;
}

function submitCard($gameId, $playerId, $cardId) {
    global $pdo;
    
    $currentRound = getCurrentRound($gameId);
    
    // Check if player already submitted a card this round
    $stmt = $pdo->prepare("
        SELECT COUNT(*) as count 
        FROM round_submissions 
        WHERE game_id = ? AND round_number = ? AND player_id = ?
    ");
    $stmt->execute([$gameId, $currentRound, $playerId]);
    $result = $stmt->fetch();
    
    if ($result['count'] > 0) {
        return false; // Already submitted
    }
    
    // Insert submission
    $stmt = $pdo->prepare("
        INSERT INTO round_submissions (game_id, round_number, player_id, card_id) 
        VALUES (?, ?, ?, ?)
    ");
    return $stmt->execute([$gameId, $currentRound, $playerId, $cardId]);
}

function startGame($gameId) {
    global $pdo;
    
    // Update game status to playing
    $stmt = $pdo->prepare("UPDATE games SET status = 'playing' WHERE id = ?");
    $result = $stmt->execute([$gameId]);
    
    if ($result) {
        // Create first round if it doesn't exist
        $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM rounds WHERE game_id = ? AND round_number = 1");
        $stmt->execute([$gameId]);
        $roundExists = $stmt->fetch();
        
        if (!$roundExists || $roundExists['count'] == 0) {
            // Get a random black card
            $stmt = $pdo->prepare("
                SELECT c.text 
                FROM cards c
                WHERE c.type = 'black'
                ORDER BY RAND()
                LIMIT 1
            ");
            $stmt->execute();
            $blackCard = $stmt->fetch();
            
            if ($blackCard) {
                $stmt = $pdo->prepare("
                    INSERT INTO rounds (game_id, round_number, black_card_text) 
                    VALUES (?, 1, ?)
                ");
                $stmt->execute([$gameId, $blackCard['text']]);
            }
        }
    }
    
    return $result;
}

function pickWinner($gameId, $winnerPlayerId) {
    global $pdo;
    
    $currentRound = getCurrentRound($gameId);
    
    // Update round with winner
    $stmt = $pdo->prepare("
        UPDATE rounds 
        SET winner_player_id = ? 
        WHERE game_id = ? AND round_number = ?
    ");
    $result = $stmt->execute([$winnerPlayerId, $gameId, $currentRound]);
    
    if ($result) {
        // Update winner's score
        $stmt = $pdo->prepare("
            UPDATE game_players 
            SET score = score + 1 
            WHERE game_id = ? AND player_id = ?
        ");
        $stmt->execute([$gameId, $winnerPlayerId]);
        
        // Check if we should advance to next round
        $stmt = $pdo->prepare("
            SELECT COUNT(*) as count 
            FROM round_submissions 
            WHERE game_id = ? AND round_number = ?
        ");
        $stmt->execute([$gameId, $currentRound]);
        $submissions = $stmt->fetch();
        
        // Get total players in game
        $stmt = $pdo->prepare("
            SELECT COUNT(*) as count 
            FROM game_players 
            WHERE game_id = ?
        ");
        $stmt->execute([$gameId]);
        $totalPlayers = $stmt->fetch();
        
        // If all players have submitted, advance to next round
        if ($submissions['count'] >= $totalPlayers['count']) {
            $stmt = $pdo->prepare("UPDATE games SET current_round = current_round + 1 WHERE id = ?");
            $stmt->execute([$gameId]);
            
            // Create new round
            $stmt = $pdo->prepare("
                SELECT c.text 
                FROM cards c
                WHERE c.type = 'black'
                ORDER BY RAND()
                LIMIT 1
            ");
            $stmt->execute();
            $blackCard = $stmt->fetch();
            
            if ($blackCard) {
                $nextRound = $currentRound + 1;
                $stmt = $pdo->prepare("
                    INSERT INTO rounds (game_id, round_number, black_card_text) 
                    VALUES (?, ?, ?)
                ");
                $stmt->execute([$gameId, $nextRound, $blackCard['text']]);
            }
        }
    }
    
    return $result;
}

function isGameHost($gameId, $playerId) {
    global $pdo;
    
    $stmt = $pdo->prepare("
        SELECT CASE WHEN MIN(gp.id) = gp2.id THEN 1 ELSE 0 END as is_host
        FROM game_players gp
        JOIN game_players gp2 ON gp.game_id = gp2.game_id AND gp2.player_id = ?
        WHERE gp.game_id = ?
    ");
    $stmt->execute([$playerId, $gameId]);
    $result = $stmt->fetch();
    
    return $result['is_host'] == 1;
}
?>