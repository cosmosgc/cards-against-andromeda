<?php
require_once 'db.php';

// Force deck sync when setup is manually executed.
syncCardsFromDirectories(true);

$counts = $pdo->query("SELECT type, COUNT(*) AS c FROM cards GROUP BY type ORDER BY type")->fetchAll();
echo "Setup complete.\n";
foreach ($counts as $row) {
    echo "{$row['type']} cards: {$row['c']}\n";
}

echo "Tables ensured: players, games, game_players, rounds, cards, round_submissions, player_hands.\n";
?>
