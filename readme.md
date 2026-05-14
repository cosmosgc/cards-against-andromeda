# Cards Against Humanity - Andromeda Station

A browser-based multiplayer Cards Against Humanity style game built with PHP, MySQL, and PixiJS.

## Overview

This project combines a PHP/MySQL backend with a PixiJS front-end visualization. The game loads black and white cards from the local `questions/` and `answers/` directories, stores them in the database, and supports real-time player interactions via AJAX calls.

## Features

- Player auto-registration by IP address
- Game session management with host controls
- Round state tracking and score management
- Card deck synchronization from `answers/` and `questions/`
- PixiJS visualization in `game.html` with dynamic card/score rendering
- Admin dashboard for managing players and games

## Requirements

- PHP 7.4+ or compatible PHP environment
- MySQL / MariaDB
- Web server configured to serve this project folder
- `answers/` directory containing white card assets
- `questions/` directory containing black card assets

## Setup

1. Copy or create a `.env` file in the project root with your database credentials and admin token.

   Example:
   ```ini
   DB_HOST=localhost
   DB_NAME=cah_game
   DB_USER=root
   DB_PASS=root
   ROUND_TIME_LIMIT_SECONDS=90
   ADMIN_TOKEN=admin
   ```

2. Open a terminal in the project root and run:
   ```bash
   php setup.php
   ```

   This creates the required tables and imports cards from `answers/` and `questions/`.

3. Ensure your web server points to this folder, then open `index.php` in your browser.

## Usage

- `index.php` is the main game page where players join, submit cards, and play rounds.
- `game.html` provides a PixiJS-based visualization of the game state.
- `api.php` exposes AJAX endpoints used by the front-end.
- `game_state.php` returns the current game state for a player.
- `admin.php` is the admin dashboard protected by `ADMIN_TOKEN` from `.env`.

## File Structure

- `index.php` - primary game entry point with UI and form handling
- `game.html` - PixiJS visual game page
- `pixi_game.js` - PixiJS visualization logic
- `api.php` - API endpoint handler
- `game_state.php` - game state JSON endpoint
- `db.php` - database connection, schema bootstrap, and card sync
- `setup.php` - manual setup and card import helper
- `admin.php` - admin dashboard
- `answers/` - white card assets
- `questions/` - black card assets

## Admin

Visit `admin.php` and log in with the token configured in `.env` to:

- delete players
- finish games
- delete games
- clear finished games
- reset scores

## Notes

- Card text is generated from asset filenames in `answers/` and `questions/`.
- The game state is stored in MySQL and updated by `db.php` helper functions.
- `ROUND_TIME_LIMIT_SECONDS` is configurable in `.env` but may require matching front-end logic.

## License

This repository does not include a specific license file. Add one if you want to publish or share this project publicly.
