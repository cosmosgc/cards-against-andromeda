<?php
// Load environment variables from .env file
$env = parse_ini_file('.env', true);
if (!$env) {
    $env = [];
    $lines = file('.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#') || strpos($line, '=') === false) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $env[trim($key)] = trim($value);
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

bootstrapSchema($pdo);
syncCardsFromDirectories();

function bootstrapSchema(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS players (
            id INT AUTO_INCREMENT PRIMARY KEY,
            ip VARCHAR(45) NOT NULL,
            nickname VARCHAR(50),
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY unique_ip (ip)
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS games (
            id INT AUTO_INCREMENT PRIMARY KEY,
            status ENUM('waiting', 'playing', 'finished') DEFAULT 'waiting',
            current_round INT DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS game_players (
            id INT AUTO_INCREMENT PRIMARY KEY,
            game_id INT NOT NULL,
            player_id INT NOT NULL,
            score INT DEFAULT 0,
            joined_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (game_id) REFERENCES games(id),
            FOREIGN KEY (player_id) REFERENCES players(id),
            UNIQUE KEY unique_game_player (game_id, player_id)
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS rounds (
            id INT AUTO_INCREMENT PRIMARY KEY,
            game_id INT NOT NULL,
            round_number INT NOT NULL,
            black_card_text TEXT,
            judge_player_id INT NULL,
            winner_player_id INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (game_id) REFERENCES games(id),
            FOREIGN KEY (judge_player_id) REFERENCES players(id),
            FOREIGN KEY (winner_player_id) REFERENCES players(id),
            UNIQUE KEY unique_round (game_id, round_number)
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS cards (
            id INT AUTO_INCREMENT PRIMARY KEY,
            type ENUM('black', 'white') NOT NULL,
            text TEXT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS round_submissions (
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
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS player_hands (
            id INT AUTO_INCREMENT PRIMARY KEY,
            game_id INT NOT NULL,
            player_id INT NOT NULL,
            card_id INT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (game_id) REFERENCES games(id),
            FOREIGN KEY (player_id) REFERENCES players(id),
            FOREIGN KEY (card_id) REFERENCES cards(id),
            UNIQUE KEY unique_card_in_hand (game_id, player_id, card_id),
            KEY idx_hand_lookup (game_id, player_id)
        )
    ");

    ensureColumnExists($pdo, 'rounds', 'judge_player_id', 'INT NULL AFTER black_card_text');
}

function ensureColumnExists(PDO $pdo, string $table, string $column, string $ddl): void {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS c
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND COLUMN_NAME = ?
    ");
    $stmt->execute([$table, $column]);
    $exists = (int)$stmt->fetch()['c'];

    if ($exists === 0) {
        $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$ddl}");
    }
}

function normalizeCardTextFromFilename(string $path): string {
    $name = pathinfo($path, PATHINFO_FILENAME);
    $name = preg_replace('/^\d+\s*-\s*/u', '', $name);
    $name = preg_replace('/\s*\(Front\)\s*$/ui', '', $name);
    $name = preg_replace('/_+/u', '_____', $name);
    $name = preg_replace('/\s{2,}/u', ' ', $name);
    return trim($name);
}

function syncCardsFromDirectories(bool $force = false): void {
    global $pdo;

    $counts = $pdo->query("SELECT type, COUNT(*) AS c FROM cards GROUP BY type")->fetchAll();
    $typeCounts = ['black' => 0, 'white' => 0];
    foreach ($counts as $row) {
        $typeCounts[$row['type']] = (int)$row['c'];
    }

    if (!$force && $typeCounts['black'] >= 50 && $typeCounts['white'] >= 100) {
        return;
    }

    $baseDir = __DIR__;
    $directories = [
        'white' => $baseDir . DIRECTORY_SEPARATOR . 'answers',
        'black' => $baseDir . DIRECTORY_SEPARATOR . 'questions',
    ];

    $checkStmt = $pdo->prepare("SELECT id FROM cards WHERE type = ? AND text = ? LIMIT 1");
    $insertStmt = $pdo->prepare("INSERT INTO cards (type, text) VALUES (?, ?)");

    foreach ($directories as $type => $directory) {
        if (!is_dir($directory)) {
            continue;
        }

        $files = glob($directory . DIRECTORY_SEPARATOR . '*.{jpg,jpeg,png,webp}', GLOB_BRACE);
        if (!$files) {
            continue;
        }

        foreach ($files as $file) {
            $text = normalizeCardTextFromFilename($file);
            if ($text === '') {
                continue;
            }

            $checkStmt->execute([$type, $text]);
            if ($checkStmt->fetch()) {
                continue;
            }

            $insertStmt->execute([$type, $text]);
        }
    }
}

function getOrCreatePlayer($ip): int {
    global $pdo;

    $stmt = $pdo->prepare("SELECT id FROM players WHERE ip = ?");
    $stmt->execute([$ip]);
    $player = $stmt->fetch();
    if ($player) {
        return (int)$player['id'];
    }

    $stmt = $pdo->prepare("INSERT INTO players (ip) VALUES (?)");
    $stmt->execute([$ip]);
    return (int)$pdo->lastInsertId();
}

function getActiveGameId(): int {
    global $pdo;

    $stmt = $pdo->prepare("SELECT id FROM games WHERE status = 'waiting' ORDER BY created_at DESC LIMIT 1");
    $stmt->execute();
    $game = $stmt->fetch();
    if ($game) {
        return (int)$game['id'];
    }

    $stmt = $pdo->prepare("INSERT INTO games (status) VALUES ('waiting')");
    $stmt->execute();
    return (int)$pdo->lastInsertId();
}

function addPlayerToGame($gameId, $playerId): void {
    global $pdo;

    $stmt = $pdo->prepare("SELECT id FROM game_players WHERE game_id = ? AND player_id = ?");
    $stmt->execute([$gameId, $playerId]);
    if ($stmt->fetch()) {
        return;
    }

    $stmt = $pdo->prepare("INSERT INTO game_players (game_id, player_id) VALUES (?, ?)");
    $stmt->execute([$gameId, $playerId]);
}

function getGameStatus(int $gameId): ?string {
    global $pdo;
    $stmt = $pdo->prepare("SELECT status FROM games WHERE id = ? LIMIT 1");
    $stmt->execute([$gameId]);
    $row = $stmt->fetch();
    return $row ? $row['status'] : null;
}

function isPlayerInGame(int $gameId, int $playerId): bool {
    global $pdo;
    $stmt = $pdo->prepare("SELECT 1 FROM game_players WHERE game_id = ? AND player_id = ? LIMIT 1");
    $stmt->execute([$gameId, $playerId]);
    return (bool)$stmt->fetch();
}

function getPreferredGameIdForPlayer(int $playerId, ?int $preferredGameId = null): ?int {
    global $pdo;

    $playingStmt = $pdo->prepare("
        SELECT g.id
        FROM game_players gp
        JOIN games g ON g.id = gp.game_id
        WHERE gp.player_id = ?
          AND g.status = 'playing'
        ORDER BY gp.id DESC
        LIMIT 1
    ");
    $playingStmt->execute([$playerId]);
    $playing = $playingStmt->fetch();
    if ($playing) {
        return (int)$playing['id'];
    }

    if ($preferredGameId !== null && $preferredGameId > 0) {
        $status = getGameStatus($preferredGameId);
        if ($status !== null && $status !== 'finished' && isPlayerInGame($preferredGameId, $playerId)) {
            return $preferredGameId;
        }
    }

    $stmt = $pdo->prepare("
        SELECT g.id
        FROM game_players gp
        JOIN games g ON g.id = gp.game_id
        WHERE gp.player_id = ?
          AND g.status IN ('playing', 'waiting')
        ORDER BY CASE WHEN g.status = 'playing' THEN 0 ELSE 1 END, gp.id DESC
        LIMIT 1
    ");
    $stmt->execute([$playerId]);
    $row = $stmt->fetch();

    return $row ? (int)$row['id'] : null;
}

function getPlayerIdsForGame(int $gameId): array {
    global $pdo;
    $stmt = $pdo->prepare("SELECT player_id FROM game_players WHERE game_id = ? ORDER BY id ASC");
    $stmt->execute([$gameId]);
    return array_map(static fn ($row) => (int)$row['player_id'], $stmt->fetchAll());
}

function getExpectedSubmissionsCount(int $gameId): int {
    $players = getPlayerIdsForGame($gameId);
    return max(0, count($players) - 1);
}

function getRoundJudgePlayerId(int $gameId, int $roundNumber): ?int {
    global $pdo;

    if ($roundNumber < 1) {
        return null;
    }

    $stmt = $pdo->prepare("
        SELECT judge_player_id
        FROM rounds
        WHERE game_id = ? AND round_number = ?
        LIMIT 1
    ");
    $stmt->execute([$gameId, $roundNumber]);
    $round = $stmt->fetch();
    if ($round && !empty($round['judge_player_id'])) {
        return (int)$round['judge_player_id'];
    }

    $players = getPlayerIdsForGame($gameId);
    if (count($players) === 0) {
        return null;
    }

    $judgeIndex = ($roundNumber - 1) % count($players);
    return $players[$judgeIndex];
}

function drawRandomBlackCardText(): ?string {
    global $pdo;

    $stmt = $pdo->query("SELECT text FROM cards WHERE type = 'black' ORDER BY RAND() LIMIT 1");
    $card = $stmt->fetch();
    return $card ? $card['text'] : null;
}

function createRoundIfMissing(int $gameId, int $roundNumber): bool {
    global $pdo;

    if ($roundNumber < 1) {
        return false;
    }

    $stmt = $pdo->prepare("
        SELECT id, judge_player_id
        FROM rounds
        WHERE game_id = ? AND round_number = ?
        LIMIT 1
    ");
    $stmt->execute([$gameId, $roundNumber]);
    $existing = $stmt->fetch();

    $judgeId = getRoundJudgePlayerId($gameId, $roundNumber);

    if ($existing) {
        if (empty($existing['judge_player_id']) && $judgeId !== null) {
            $update = $pdo->prepare("UPDATE rounds SET judge_player_id = ? WHERE id = ?");
            $update->execute([$judgeId, $existing['id']]);
        }
        return true;
    }

    $blackCardText = drawRandomBlackCardText();
    if ($blackCardText === null) {
        return false;
    }

    $insert = $pdo->prepare("
        INSERT INTO rounds (game_id, round_number, black_card_text, judge_player_id)
        VALUES (?, ?, ?, ?)
    ");
    $insert->execute([$gameId, $roundNumber, $blackCardText, $judgeId]);
    return true;
}

function getCurrentRound(int $gameId): int {
    global $pdo;
    $stmt = $pdo->prepare("SELECT current_round FROM games WHERE id = ?");
    $stmt->execute([$gameId]);
    $game = $stmt->fetch();
    return $game ? (int)$game['current_round'] : 0;
}

function getCurrentBlackCard($gameId): ?array {
    global $pdo;

    $currentRound = getCurrentRound((int)$gameId);
    if ($currentRound < 1) {
        return null;
    }

    $stmt = $pdo->prepare("
        SELECT black_card_text
        FROM rounds
        WHERE game_id = ? AND round_number = ?
        LIMIT 1
    ");
    $stmt->execute([(int)$gameId, $currentRound]);
    $row = $stmt->fetch();
    return $row ? ['text' => $row['black_card_text']] : null;
}

function getRoundWinner($gameId): ?array {
    global $pdo;

    $stmt = $pdo->prepare("
        SELECT p.id, p.nickname
        FROM rounds r
        JOIN players p ON r.winner_player_id = p.id
        WHERE r.game_id = ? AND r.round_number = (SELECT current_round FROM games WHERE id = ?) AND r.winner_player_id IS NOT NULL
        LIMIT 1
    ");
    $stmt->execute([(int)$gameId, (int)$gameId]);
    $winner = $stmt->fetch();
    if (!$winner) {
        return null;
    }

    return ['id' => (int)$winner['id'], 'nickname' => $winner['nickname']];
}

function getRoundWinnerPlayerId(int $gameId): ?int {
    $winner = getRoundWinner($gameId);
    return $winner ? (int)$winner['id'] : null;
}

function getSubmittedCardsForRound($gameId): array {
    global $pdo;

    $stmt = $pdo->prepare("
        SELECT rs.player_id, c.text, p.nickname AS player_nickname,
               CASE WHEN r.winner_player_id = rs.player_id THEN 1 ELSE 0 END AS is_winner
        FROM round_submissions rs
        JOIN cards c ON c.id = rs.card_id
        JOIN players p ON p.id = rs.player_id
        LEFT JOIN rounds r ON r.game_id = rs.game_id AND r.round_number = rs.round_number
        WHERE rs.game_id = ? AND rs.round_number = (SELECT current_round FROM games WHERE id = ?)
        ORDER BY rs.submitted_at ASC
    ");
    $stmt->execute([(int)$gameId, (int)$gameId]);
    return $stmt->fetchAll();
}

function drawRandomWhiteCardId(array $excludeCardIds = []): ?int {
    global $pdo;

    if (count($excludeCardIds) > 0) {
        $placeholders = implode(',', array_fill(0, count($excludeCardIds), '?'));
        $sql = "SELECT id FROM cards WHERE type = 'white' AND id NOT IN ($placeholders) ORDER BY RAND() LIMIT 1";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($excludeCardIds);
    } else {
        $stmt = $pdo->query("SELECT id FROM cards WHERE type = 'white' ORDER BY RAND() LIMIT 1");
    }

    $row = $stmt->fetch();
    if ($row) {
        return (int)$row['id'];
    }

    $fallback = $pdo->query("SELECT id FROM cards WHERE type = 'white' ORDER BY RAND() LIMIT 1")->fetch();
    return $fallback ? (int)$fallback['id'] : null;
}

function ensurePlayerHand(int $gameId, int $playerId, int $targetSize = 7): void {
    global $pdo;

    $targetSize = max(0, $targetSize);

    $existingStmt = $pdo->prepare("SELECT card_id FROM player_hands WHERE game_id = ? AND player_id = ?");
    $insertStmt = $pdo->prepare("INSERT IGNORE INTO player_hands (game_id, player_id, card_id) VALUES (?, ?, ?)");

    $safety = 0;
    while ($safety < 50) {
        $existingStmt->execute([$gameId, $playerId]);
        $existingIds = array_map(static fn ($row) => (int)$row['card_id'], $existingStmt->fetchAll());
        if (count($existingIds) >= $targetSize) {
            break;
        }

        $newCardId = drawRandomWhiteCardId($existingIds);
        if ($newCardId === null) {
            break;
        }

        $insertStmt->execute([$gameId, $playerId, $newCardId]);
        $safety++;
    }
}

function getPlayerHandForGame(int $gameId, int $playerId): array {
    global $pdo;

    ensurePlayerHand($gameId, $playerId, 7);

    $stmt = $pdo->prepare("
        SELECT ph.card_id AS id, c.text
        FROM player_hands ph
        JOIN cards c ON c.id = ph.card_id
        WHERE ph.game_id = ? AND ph.player_id = ?
        ORDER BY ph.id ASC
    ");
    $stmt->execute([$gameId, $playerId]);
    return $stmt->fetchAll();
}

function getPlayerAnswerCards($playerId, $gameId = null): array {
    if ($gameId !== null) {
        return getPlayerHandForGame((int)$gameId, (int)$playerId);
    }

    global $pdo;
    $stmt = $pdo->query("SELECT id, text FROM cards WHERE type = 'white' ORDER BY RAND() LIMIT 7");
    return $stmt->fetchAll();
}

function isPlayerJudgeForCurrentRound(int $gameId, int $playerId): bool {
    $currentRound = getCurrentRound($gameId);
    if ($currentRound < 1) {
        return false;
    }
    $judgeId = getRoundJudgePlayerId($gameId, $currentRound);
    return $judgeId !== null && (int)$judgeId === (int)$playerId;
}

function isPlayerTurnToAnswer($gameId, $playerId): bool {
    global $pdo;

    $stmt = $pdo->prepare("SELECT status, current_round FROM games WHERE id = ?");
    $stmt->execute([(int)$gameId]);
    $game = $stmt->fetch();
    if (!$game || $game['status'] !== 'playing' || (int)$game['current_round'] < 1) {
        return false;
    }

    $currentRound = (int)$game['current_round'];
    $judgeId = getRoundJudgePlayerId((int)$gameId, $currentRound);
    if ($judgeId !== null && (int)$judgeId === (int)$playerId) {
        return false;
    }

    $winnerPlayerId = getRoundWinnerPlayerId((int)$gameId);
    if ($winnerPlayerId !== null) {
        return false;
    }

    $submittedStmt = $pdo->prepare("
        SELECT COUNT(*) AS c
        FROM round_submissions
        WHERE game_id = ? AND round_number = ? AND player_id = ?
    ");
    $submittedStmt->execute([(int)$gameId, $currentRound, (int)$playerId]);
    return ((int)$submittedStmt->fetch()['c']) === 0;
}

function getSubmitCardError(int $gameId, int $playerId, int $cardId): ?string {
    global $pdo;

    if ($cardId <= 0) {
        return 'Invalid card.';
    }

    $stmt = $pdo->prepare("SELECT status, current_round FROM games WHERE id = ?");
    $stmt->execute([$gameId]);
    $game = $stmt->fetch();
    if (!$game) {
        return 'Game not found.';
    }

    if ($game['status'] !== 'playing') {
        return 'Game is not in playing state.';
    }

    $currentRound = (int)$game['current_round'];
    if ($currentRound < 1) {
        return 'Round has not started yet.';
    }

    $judgeId = getRoundJudgePlayerId($gameId, $currentRound);
    if ($judgeId !== null && $judgeId === $playerId) {
        return 'You are the judge this round and cannot submit.';
    }

    $winnerPlayerId = getRoundWinnerPlayerId($gameId);
    if ($winnerPlayerId !== null) {
        return 'This round already has a winner.';
    }

    $submittedStmt = $pdo->prepare("
        SELECT COUNT(*) AS c
        FROM round_submissions
        WHERE game_id = ? AND round_number = ? AND player_id = ?
    ");
    $submittedStmt->execute([$gameId, $currentRound, $playerId]);
    if ((int)$submittedStmt->fetch()['c'] > 0) {
        return 'You already submitted a card this round.';
    }

    $handCheck = $pdo->prepare("
        SELECT 1
        FROM player_hands
        WHERE game_id = ? AND player_id = ? AND card_id = ?
        LIMIT 1
    ");
    $handCheck->execute([$gameId, $playerId, $cardId]);
    if (!$handCheck->fetch()) {
        return 'Selected card is not in your current hand.';
    }

    return null;
}

function canPlayerPickWinner(int $gameId, int $playerId): bool {
    global $pdo;

    $stmt = $pdo->prepare("SELECT status, current_round FROM games WHERE id = ?");
    $stmt->execute([$gameId]);
    $game = $stmt->fetch();
    if (!$game || $game['status'] !== 'playing' || (int)$game['current_round'] < 1) {
        return false;
    }

    if (!isPlayerJudgeForCurrentRound($gameId, $playerId)) {
        return false;
    }

    $currentRound = (int)$game['current_round'];
    $winnerStmt = $pdo->prepare("
        SELECT winner_player_id
        FROM rounds
        WHERE game_id = ? AND round_number = ?
        LIMIT 1
    ");
    $winnerStmt->execute([$gameId, $currentRound]);
    $round = $winnerStmt->fetch();
    if ($round && !empty($round['winner_player_id'])) {
        return false;
    }

    $submissionsStmt = $pdo->prepare("
        SELECT COUNT(*) AS c
        FROM round_submissions
        WHERE game_id = ? AND round_number = ?
    ");
    $submissionsStmt->execute([$gameId, $currentRound]);
    $submitted = (int)$submissionsStmt->fetch()['c'];

    return $submitted >= getExpectedSubmissionsCount($gameId);
}

function startGame($gameId): bool {
    global $pdo;

    $players = getPlayerIdsForGame((int)$gameId);
    if (count($players) < 2) {
        return false;
    }

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            UPDATE games
            SET status = 'playing', current_round = 1
            WHERE id = ? AND status IN ('waiting', 'playing')
        ");
        $stmt->execute([(int)$gameId]);

        $ok = createRoundIfMissing((int)$gameId, 1);
        if (!$ok) {
            $pdo->rollBack();
            return false;
        }

        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return false;
    }
}

function submitCard($gameId, $playerId, $cardId): bool {
    global $pdo;

    $gameId = (int)$gameId;
    $playerId = (int)$playerId;
    $cardId = (int)$cardId;

    $validationError = getSubmitCardError($gameId, $playerId, $cardId);
    if ($validationError !== null) {
        return false;
    }

    $currentRound = getCurrentRound($gameId);
    if ($currentRound < 1) {
        return false;
    }

    $handCheck = $pdo->prepare("
        SELECT id
        FROM player_hands
        WHERE game_id = ? AND player_id = ? AND card_id = ?
        LIMIT 1
    ");
    $handCheck->execute([$gameId, $playerId, $cardId]);
    if (!$handCheck->fetch()) {
        return false;
    }

    try {
        $pdo->beginTransaction();

        $insert = $pdo->prepare("
            INSERT INTO round_submissions (game_id, round_number, player_id, card_id)
            VALUES (?, ?, ?, ?)
        ");
        $insert->execute([$gameId, $currentRound, $playerId, $cardId]);

        $delete = $pdo->prepare("
            DELETE FROM player_hands
            WHERE game_id = ? AND player_id = ? AND card_id = ?
            LIMIT 1
        ");
        $delete->execute([$gameId, $playerId, $cardId]);

        ensurePlayerHand($gameId, $playerId, 7);

        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return false;
    }
}

function pickWinner($gameId, $pickerPlayerId, $winnerPlayerId): bool {
    global $pdo;

    $gameId = (int)$gameId;
    $pickerPlayerId = (int)$pickerPlayerId;
    $winnerPlayerId = (int)$winnerPlayerId;
    $currentRound = getCurrentRound($gameId);

    if ($currentRound < 1 || !canPlayerPickWinner($gameId, $pickerPlayerId)) {
        return false;
    }

    $submissionCheck = $pdo->prepare("
        SELECT COUNT(*) AS c
        FROM round_submissions
        WHERE game_id = ? AND round_number = ? AND player_id = ?
    ");
    $submissionCheck->execute([$gameId, $currentRound, $winnerPlayerId]);
    if ((int)$submissionCheck->fetch()['c'] === 0) {
        return false;
    }

    try {
        $pdo->beginTransaction();

        $roundUpdate = $pdo->prepare("
            UPDATE rounds
            SET winner_player_id = ?
            WHERE game_id = ? AND round_number = ? AND winner_player_id IS NULL
        ");
        $roundUpdate->execute([$winnerPlayerId, $gameId, $currentRound]);
        if ($roundUpdate->rowCount() === 0) {
            $pdo->rollBack();
            return false;
        }

        $scoreUpdate = $pdo->prepare("
            UPDATE game_players
            SET score = score + 1
            WHERE game_id = ? AND player_id = ?
        ");
        $scoreUpdate->execute([$gameId, $winnerPlayerId]);

        $nextRound = $currentRound + 1;
        $gameRoundUpdate = $pdo->prepare("UPDATE games SET current_round = ? WHERE id = ?");
        $gameRoundUpdate->execute([$nextRound, $gameId]);

        $ok = createRoundIfMissing($gameId, $nextRound);
        if (!$ok) {
            $pdo->rollBack();
            return false;
        }

        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return false;
    }
}

function isGameHost($gameId, $playerId): bool {
    global $pdo;
    $stmt = $pdo->prepare("
        SELECT player_id
        FROM game_players
        WHERE game_id = ?
        ORDER BY id ASC
        LIMIT 1
    ");
    $stmt->execute([(int)$gameId]);
    $host = $stmt->fetch();
    return $host && (int)$host['player_id'] === (int)$playerId;
}

function getGameState($gameId, $playerId): array {
    global $pdo;

    $gameId = (int)$gameId;
    $playerId = (int)$playerId;

    $stmt = $pdo->prepare("SELECT status, current_round FROM games WHERE id = ?");
    $stmt->execute([$gameId]);
    $game = $stmt->fetch();
    if (!$game) {
        return ['status' => 'error', 'current_round' => 0, 'players' => []];
    }

    $status = $game['status'];
    $currentRound = (int)$game['current_round'];

    if ($status === 'playing' && $currentRound < 1) {
        $currentRound = 1;
        $fixStmt = $pdo->prepare("UPDATE games SET current_round = 1 WHERE id = ?");
        $fixStmt->execute([$gameId]);
    }

    if ($status === 'playing' && $currentRound >= 1) {
        createRoundIfMissing($gameId, $currentRound);
    }

    $playersStmt = $pdo->prepare("
        SELECT p.id, p.ip, p.nickname, gp.score
        FROM game_players gp
        JOIN players p ON p.id = gp.player_id
        WHERE gp.game_id = ?
        ORDER BY gp.id ASC
    ");
    $playersStmt->execute([$gameId]);
    $players = $playersStmt->fetchAll();

    $hostPlayerId = count($players) > 0 ? (int)$players[0]['id'] : null;
    $judgeId = $currentRound >= 1 ? getRoundJudgePlayerId($gameId, $currentRound) : null;

    $submittedStmt = $pdo->prepare("
        SELECT player_id
        FROM round_submissions
        WHERE game_id = ? AND round_number = ?
    ");
    $submittedPlayerIds = [];
    if ($currentRound >= 1) {
        $submittedStmt->execute([$gameId, $currentRound]);
        $submittedPlayerIds = array_map(static fn ($row) => (int)$row['player_id'], $submittedStmt->fetchAll());
    }

    $winner = getRoundWinner($gameId);
    $winnerPlayerId = $winner ? (int)$winner['id'] : null;
    $isHost = $hostPlayerId !== null && $playerId === $hostPlayerId;
    $isJudge = $judgeId !== null && $judgeId === $playerId;

    foreach ($players as &$p) {
        $pid = (int)$p['id'];
        $p['score'] = (int)$p['score'];
        $p['is_host'] = $hostPlayerId !== null && $pid === $hostPlayerId;
        $p['is_judge'] = $judgeId !== null && $pid === $judgeId;
        $p['is_turn'] = (
            $status === 'playing'
            && $currentRound >= 1
            && !$p['is_judge']
            && $winnerPlayerId === null
            && !in_array($pid, $submittedPlayerIds, true)
        );
    }
    unset($p);

    $playerTurn = (
        $status === 'playing'
        && $currentRound >= 1
        && !$isJudge
        && $winnerPlayerId === null
        && !in_array($playerId, $submittedPlayerIds, true)
    );

    $state = [
        'status' => $status,
        'current_round' => $currentRound,
        'players' => $players,
        'is_host' => $isHost,
        'is_judge' => $isJudge,
        'judge_player_id' => $judgeId,
        'is_player_turn' => $playerTurn,
        'can_pick_winner' => canPlayerPickWinner($gameId, $playerId),
        'black_card' => getCurrentBlackCard($gameId),
        'submitted_cards' => getSubmittedCardsForRound($gameId),
        'round_winner' => $winner ? $winner['nickname'] : null,
        'round_winner_player_id' => $winnerPlayerId,
        'player_hand' => getPlayerHandForGame($gameId, $playerId),
        'expected_submissions' => getExpectedSubmissionsCount($gameId),
        'received_submissions' => count($submittedPlayerIds),
    ];

    return $state;
}
?>
