<?php
header('Content-Type: application/json');
require_once 'db.php';

$gameId = isset($_GET['game_id']) ? (int)$_GET['game_id'] : 0;
$playerId = isset($_GET['player_id']) ? (int)$_GET['player_id'] : 0;

if ($gameId <= 0 || $playerId <= 0) {
    echo json_encode(['error' => 'Invalid parameters']);
    exit;
}

$state = getGameState($gameId, $playerId);
echo json_encode($state);
?>