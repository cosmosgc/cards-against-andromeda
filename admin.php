<?php
session_start();
require_once 'db.php';

// Admin access uses token from .env
$adminToken = $env['ADMIN_TOKEN'] ?? '';
$isAuthed = !empty($_SESSION['is_admin']) && $_SESSION['is_admin'] === true;
$flash = null;
$error = null;

if (isset($_POST['logout'])) {
    $_SESSION['is_admin'] = false;
    header("Location: {$_SERVER['PHP_SELF']}");
    exit;
}

if (!$isAuthed && isset($_POST['admin_token'])) {
    $token = trim($_POST['admin_token']);
    if ($adminToken !== '' && hash_equals($adminToken, $token)) {
        $_SESSION['is_admin'] = true;
        header("Location: {$_SERVER['PHP_SELF']}");
        exit;
    }
    $error = 'Invalid admin token.';
}

$isAuthed = !empty($_SESSION['is_admin']) && $_SESSION['is_admin'] === true;

function runAdminAction(PDO $pdo, string $action, array $payload): string {
    switch ($action) {
        case 'delete_player':
            $playerId = (int)($payload['player_id'] ?? 0);
            if ($playerId <= 0) return 'Invalid player id.';

            $pdo->beginTransaction();
            try {
                $pdo->prepare("DELETE FROM player_hands WHERE player_id = ?")->execute([$playerId]);
                $pdo->prepare("DELETE FROM round_submissions WHERE player_id = ?")->execute([$playerId]);
                $pdo->prepare("UPDATE rounds SET winner_player_id = NULL WHERE winner_player_id = ?")->execute([$playerId]);
                $pdo->prepare("UPDATE rounds SET judge_player_id = NULL WHERE judge_player_id = ?")->execute([$playerId]);
                $pdo->prepare("DELETE FROM game_players WHERE player_id = ?")->execute([$playerId]);
                $pdo->prepare("DELETE FROM players WHERE id = ?")->execute([$playerId]);
                $pdo->commit();
                return "Player #{$playerId} deleted.";
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                return 'Failed to delete player.';
            }

        case 'finish_game':
            $gameId = (int)($payload['game_id'] ?? 0);
            if ($gameId <= 0) return 'Invalid game id.';
            $pdo->prepare("UPDATE games SET status = 'finished' WHERE id = ?")->execute([$gameId]);
            return "Game #{$gameId} marked finished.";

        case 'delete_game':
            $gameId = (int)($payload['game_id'] ?? 0);
            if ($gameId <= 0) return 'Invalid game id.';

            $pdo->beginTransaction();
            try {
                $pdo->prepare("DELETE FROM player_hands WHERE game_id = ?")->execute([$gameId]);
                $pdo->prepare("DELETE FROM round_submissions WHERE game_id = ?")->execute([$gameId]);
                $pdo->prepare("DELETE FROM rounds WHERE game_id = ?")->execute([$gameId]);
                $pdo->prepare("DELETE FROM game_players WHERE game_id = ?")->execute([$gameId]);
                $pdo->prepare("DELETE FROM games WHERE id = ?")->execute([$gameId]);
                $pdo->commit();
                return "Game #{$gameId} deleted.";
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                return 'Failed to delete game.';
            }

        case 'clear_finished_games':
            $finishedIds = $pdo->query("SELECT id FROM games WHERE status='finished'")->fetchAll(PDO::FETCH_COLUMN);
            if (empty($finishedIds)) return 'No finished games to clear.';

            $pdo->beginTransaction();
            try {
                $in = implode(',', array_fill(0, count($finishedIds), '?'));
                $pdo->prepare("DELETE FROM player_hands WHERE game_id IN ($in)")->execute($finishedIds);
                $pdo->prepare("DELETE FROM round_submissions WHERE game_id IN ($in)")->execute($finishedIds);
                $pdo->prepare("DELETE FROM rounds WHERE game_id IN ($in)")->execute($finishedIds);
                $pdo->prepare("DELETE FROM game_players WHERE game_id IN ($in)")->execute($finishedIds);
                $pdo->prepare("DELETE FROM games WHERE id IN ($in)")->execute($finishedIds);
                $pdo->commit();
                return count($finishedIds) . ' finished game(s) deleted.';
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                return 'Failed to clear finished games.';
            }

        case 'reset_scores':
            $gameId = (int)($payload['game_id'] ?? 0);
            if ($gameId <= 0) return 'Invalid game id.';
            $pdo->prepare("UPDATE game_players SET score = 0 WHERE game_id = ?")->execute([$gameId]);
            return "Scores reset for game #{$gameId}.";

        default:
            return 'Unknown action.';
    }
}

if ($isAuthed && isset($_POST['action_name'])) {
    $flash = runAdminAction($pdo, $_POST['action_name'], $_POST);
}

if (!$isAuthed):
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Login</title>
    <style>
        body { font-family: Arial, sans-serif; background: #0b1020; color: #fff; display: grid; place-items: center; min-height: 100vh; margin: 0; }
        .card { background: #111a33; border: 1px solid #2b3c70; border-radius: 12px; padding: 20px; width: min(92vw, 420px); }
        input { width: 100%; padding: 10px; border-radius: 8px; border: 1px solid #40528b; background: #0e1630; color: #fff; }
        button { margin-top: 10px; width: 100%; padding: 10px; border: 0; border-radius: 8px; background: #57d3ff; color: #001423; font-weight: 700; cursor: pointer; }
        .error { color: #ff9ca8; margin-top: 8px; }
    </style>
</head>
<body>
    <form class="card" method="POST">
        <h2>Admin Access</h2>
        <p>Enter `ADMIN_TOKEN` from `.env`.</p>
        <input type="password" name="admin_token" placeholder="Admin token" required>
        <button type="submit">Login</button>
        <?php if ($error): ?><div class="error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
    </form>
</body>
</html>
<?php
exit;
endif;

$counts = [];
foreach (['players', 'games', 'game_players', 'rounds', 'round_submissions', 'player_hands', 'cards'] as $table) {
    $counts[$table] = (int)$pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
}

$games = $pdo->query("
    SELECT g.id, g.status, g.current_round, g.host_player_id, g.created_at,
           (SELECT COUNT(*) FROM game_players gp WHERE gp.game_id = g.id) AS players_count
    FROM games g
    ORDER BY g.id DESC
    LIMIT 50
")->fetchAll();

$players = $pdo->query("
    SELECT p.id, p.nickname, p.ip, p.created_at,
           (SELECT COUNT(*) FROM game_players gp WHERE gp.player_id = p.id) AS games_count
    FROM players p
    ORDER BY p.id DESC
    LIMIT 100
")->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Game Admin</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 0; background: #070d1e; color: #e9efff; }
        .wrap { padding: 16px; max-width: 1400px; margin: 0 auto; }
        h1 { margin-top: 0; }
        .top { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; }
        .logout { border: 0; border-radius: 8px; padding: 8px 12px; background: #ff7285; color: #22050b; font-weight: 700; cursor: pointer; }
        .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 10px; margin: 14px 0; }
        .kpi { background: #111a33; border: 1px solid #2d3d72; border-radius: 10px; padding: 10px; }
        .kpi .n { font-size: 24px; font-weight: 700; }
        .panel { background: #0f1831; border: 1px solid #293a6c; border-radius: 10px; padding: 12px; margin-top: 14px; overflow: auto; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border-bottom: 1px solid #213058; text-align: left; padding: 8px; font-size: 14px; vertical-align: top; }
        th { color: #9fb7f8; }
        .inline { display: inline-flex; gap: 6px; flex-wrap: wrap; }
        .btn { border: 0; border-radius: 8px; padding: 6px 10px; font-weight: 700; cursor: pointer; }
        .b-finish { background: #ffd166; color: #2c2100; }
        .b-delete { background: #ff7f90; color: #33070d; }
        .b-reset { background: #88e5ff; color: #001f28; }
        .flash { margin: 10px 0; padding: 10px; border-radius: 8px; background: #1b2a50; border: 1px solid #355193; }
    </style>
</head>
<body>
<div class="wrap">
    <div class="top">
        <h1>Admin Dashboard</h1>
        <form method="POST"><button class="logout" name="logout" value="1">Logout</button></form>
    </div>

    <?php if ($flash): ?><div class="flash"><?= htmlspecialchars($flash) ?></div><?php endif; ?>

    <div class="grid">
        <?php foreach ($counts as $label => $value): ?>
            <div class="kpi">
                <div><?= htmlspecialchars($label) ?></div>
                <div class="n"><?= $value ?></div>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="panel">
        <h2>Global Actions</h2>
        <form method="POST">
            <input type="hidden" name="action_name" value="clear_finished_games">
            <button class="btn b-delete" type="submit" onclick="return confirm('Delete ALL finished games and related data?')">Clear Finished Games</button>
        </form>
    </div>

    <div class="panel">
        <h2>Games</h2>
        <table>
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Status</th>
                    <th>Round</th>
                    <th>Host</th>
                    <th>Players</th>
                    <th>Created</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($games as $g): ?>
                <tr>
                    <td><?= (int)$g['id'] ?></td>
                    <td><?= htmlspecialchars($g['status']) ?></td>
                    <td><?= (int)$g['current_round'] ?></td>
                    <td><?= $g['host_player_id'] !== null ? (int)$g['host_player_id'] : '-' ?></td>
                    <td><?= (int)$g['players_count'] ?></td>
                    <td><?= htmlspecialchars($g['created_at']) ?></td>
                    <td>
                        <div class="inline">
                            <form method="POST">
                                <input type="hidden" name="action_name" value="finish_game">
                                <input type="hidden" name="game_id" value="<?= (int)$g['id'] ?>">
                                <button class="btn b-finish" type="submit">Finish</button>
                            </form>
                            <form method="POST">
                                <input type="hidden" name="action_name" value="reset_scores">
                                <input type="hidden" name="game_id" value="<?= (int)$g['id'] ?>">
                                <button class="btn b-reset" type="submit">Reset Scores</button>
                            </form>
                            <form method="POST">
                                <input type="hidden" name="action_name" value="delete_game">
                                <input type="hidden" name="game_id" value="<?= (int)$g['id'] ?>">
                                <button class="btn b-delete" type="submit" onclick="return confirm('Delete game #<?= (int)$g['id'] ?> and all related data?')">Delete</button>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div class="panel">
        <h2>Players</h2>
        <table>
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Nickname</th>
                    <th>IP</th>
                    <th>Games</th>
                    <th>Created</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($players as $p): ?>
                <tr>
                    <td><?= (int)$p['id'] ?></td>
                    <td><?= htmlspecialchars($p['nickname'] ?? 'Anonymous') ?></td>
                    <td><?= htmlspecialchars($p['ip']) ?></td>
                    <td><?= (int)$p['games_count'] ?></td>
                    <td><?= htmlspecialchars($p['created_at']) ?></td>
                    <td>
                        <form method="POST">
                            <input type="hidden" name="action_name" value="delete_player">
                            <input type="hidden" name="player_id" value="<?= (int)$p['id'] ?>">
                            <button class="btn b-delete" type="submit" onclick="return confirm('Delete player #<?= (int)$p['id'] ?> and related game data?')">Delete</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
</body>
</html>
