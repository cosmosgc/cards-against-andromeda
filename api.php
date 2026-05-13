<?php
header('Content-Type: application/json');
require_once 'db.php';

// Get action from request
$action = $_GET['action'] ?? $_POST['action'] ?? '';

switch ($action) {
    case 'get_or_create_player':
        $ip = $_GET['ip'] ?? $_POST['ip'] ?? '';
        if ($ip) {
            $playerId = getOrCreatePlayer($ip);
            echo json_encode(['player_id' => $playerId]);
        } else {
            echo json_encode(['error' => 'IP address required']);
        }
        break;
        
    case 'get_active_game':
        $gameId = getActiveGameId();
        echo json_encode(['game_id' => $gameId]);
        break;
        
    case 'add_player_to_game':
        $gameId = $_POST['game_id'] ?? 0;
        $playerId = $_POST['player_id'] ?? 0;
        if ($gameId > 0 && $playerId > 0) {
            addPlayerToGame($gameId, $playerId);
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['error' => 'Invalid game or player ID']);
        }
        break;
        
    case 'get_player_hand':
        $playerId = $_GET['player_id'] ?? $_POST['player_id'] ?? 0;
        if ($playerId > 0) {
            $hand = getPlayerAnswerCards($playerId);
            echo json_encode(['hand' => $hand]);
        } else {
            echo json_encode(['error' => 'Player ID required']);
        }
        break;
        
    default:
        echo json_encode(['error' => 'Unknown action']);
        break;
}
?>