<?php
require_once 'db.php';

// Create round_submissions table
$sql = "CREATE TABLE IF NOT EXISTS round_submissions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    game_id INT NOT NULL,
    round_number INT NOT NULL,
    player_id INT NOT NULL,
    card_id INT NOT NULL,
    submitted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (game_id) REFERENCES games(id),
    FOREIGN KEY (player_id) REFERENCES players(id),
    FOREIGN KEY (card_id) REFERENCES cards(id),
    UNIQUE KEY unique_submission (game_id, round_number, player_id)
)";
try {
    $pdo->exec($sql);
    echo "Table round_submissions created successfully\n";
} catch (PDOException $e) {
    echo "Error creating round_submissions table: " . $e->getMessage() . "\n";
}
?>