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

// Create database connection
$mysqli = new mysqli($dbHost, $dbUser, $dbPass);
if ($mysqli->connect_error) {
    die("Connection failed: " . $mysqli->connect_error);
}

// Create database if not exists
$sql = "CREATE DATABASE IF NOT EXISTS $dbName";
if ($mysqli->query($sql) === TRUE) {
    echo "Database $dbName created successfully\n";
} else {
    echo "Error creating database: " . $mysqli->error . "\n";
}

// Select database
$mysqli->select_db($dbName);

// Create players table
$sql = "CREATE TABLE IF NOT EXISTS players (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ip VARCHAR(45) NOT NULL,
    nickname VARCHAR(50),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY unique_ip (ip)
)";
if ($mysqli->query($sql) === TRUE) {
    echo "Table players created successfully\n";
} else {
    echo "Error creating players table: " . $mysqli->error . "\n";
}

// Create games table
$sql = "CREATE TABLE IF NOT EXISTS games (
    id INT AUTO_INCREMENT PRIMARY KEY,
    status ENUM('waiting', 'playing', 'finished') DEFAULT 'waiting',
    current_round INT DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)";
if ($mysqli->query($sql) === TRUE) {
    echo "Table games created successfully\n";
} else {
    echo "Error creating games table: " . $mysqli->error . "\n";
}

// Create game_players table
$sql = "CREATE TABLE IF NOT EXISTS game_players (
    id INT AUTO_INCREMENT PRIMARY KEY,
    game_id INT NOT NULL,
    player_id INT NOT NULL,
    score INT DEFAULT 0,
    JOINED_AT TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (game_id) REFERENCES games(id),
    FOREIGN KEY (player_id) REFERENCES players(id),
    UNIQUE KEY unique_game_player (game_id, player_id)
)";
if ($mysqli->query($sql) === TRUE) {
    echo "Table game_players created successfully\n";
} else {
    echo "Error creating game_players table: " . $mysqli->error . "\n";
}

// Create rounds table
$sql = "CREATE TABLE IF NOT EXISTS rounds (
    id INT AUTO_INCREMENT PRIMARY KEY,
    game_id INT NOT NULL,
    round_number INT NOT NULL,
    black_card_text TEXT,
    winner_player_id INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (game_id) REFERENCES games(id),
    FOREIGN KEY (winner_player_id) REFERENCES players(id)
)";
if ($mysqli->query($sql) === TRUE) {
    echo "Table rounds created successfully\n";
} else {
    echo "Error creating rounds table: " . $mysqli->error . "\n";
}

// Create cards table
$sql = "CREATE TABLE IF NOT EXISTS cards (
    id INT AUTO_INCREMENT PRIMARY KEY,
    type ENUM('black', 'white') NOT NULL,
    text TEXT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)";
if ($mysqli->query($sql) === TRUE) {
    echo "Table cards created successfully\n";
} else {
    echo "Error creating cards table: " . $mysqli->error . "\n";
}

// Insert some sample cards if the table is empty
$result = $mysqli->query("SELECT COUNT(*) as count FROM cards");
$row = $result->fetch_assoc();
if ($row['count'] == 0) {
    $sampleCards = [
        ['black', 'Why do I hurt all over?'],
        ['black', 'What\'s that smell?'],
        ['black', 'I got 99 problems but ______ ain\'t one.'],
        ['white', 'Patriarchy.'],
        ['white', 'White people.'],
        ['white', 'A stab wound.'],
        ['white', 'A mime having a stroke.'],
        ['white', 'A sane discussion of the Middle East.'],
        ['white', 'Unexpected spinach.'],
    ];
    
    $stmt = $mysqli->prepare("INSERT INTO cards (type, text) VALUES (?, ?)");
    foreach ($sampleCards as $card) {
        $stmt->bind_param("ss", $card[0], $card[1]);
        $stmt->execute();
    }
    echo "Sample cards inserted\n";
}

$mysqli->close();
echo "Setup complete!\n";
?>