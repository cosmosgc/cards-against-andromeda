// PixiJS game visualization for Cards Against Humanity
class CAGameVisualization {
    constructor() {
        // Initialize PixiJS application
        const gameContainer = document.getElementById('game-container');
        if (!gameContainer) {
            console.error('Missing #game-container for Pixi rendering');
            this.app = null;
            this.state = {
                currentBlackCard: null,
                playerHands: {},
                submittedCards: {},
                roundWinner: null,
                scores: {}
            };
            this.blackCardText = null;
            this.playerContainers = {};
            this.submitButton = null;
            this.winnerText = null;
            return;
        }

        const pixiCanvas = document.createElement('canvas');
        this.app = new PIXI.Application({
            view: pixiCanvas,
            width: 800,
            height: 600,
            backgroundColor: 0x000000,
            antialias: true
        });
        
        // Add the canvas to the DOM
        gameContainer.appendChild(pixiCanvas);
        
        // Game state
        this.state = {
            currentBlackCard: null,
            playerHands: {},
            submittedCards: {},
            roundWinner: null,
            scores: {}
        };
        
        // UI elements
        this.blackCardText = null;
        this.playerContainers = {};
        this.submitButton = null;
        this.winnerText = null;
        
        // Initialize
        this.init();
    }
    
    init() {
        if (!this.app) {
            return;
        }

        // Create background
        const bg = new PIXI.Graphics();
        bg.beginFill(0x000033);
        bg.drawRect(0, 0, this.app.screen.width, this.app.screen.height);
        bg.endFill();
        this.app.stage.addChild(bg);
        
        // Create title
        const title = new PIXI.Text('Cards Against Humanity - Andromeda Station', {
            fontFamily: 'Arial',
            fontSize: 24,
            fill: 0xffff00,
            align: 'center'
        });
        title.x = this.app.screen.width / 2 - title.width / 2;
        title.y = 20;
        this.app.stage.addChild(title);
        
        // Create black card area
        this.createBlackCardArea();
        
        // Create player areas
        this.createPlayerAreas();
        
        // Create submit button
        this.createSubmitButton();
        
        // Create winner display
        this.createWinnerDisplay();
    }
    
    createBlackCardArea() {
        if (!this.app) {
            return;
        }

        const blackCardBg = new PIXI.Graphics();
        blackCardBg.beginFill(0x000066);
        blackCardBg.drawRoundedRect(50, 80, this.app.screen.width - 100, 150, 10);
        blackCardBg.endFill();
        this.app.stage.addChild(blackCardBg);
        
        this.blackCardText = new PIXI.Text('', {
            fontFamily: 'Arial',
            fontSize: 18,
            fill: 0xffffff,
            align: 'center',
            wordWrap: true,
            wordWrapWidth: this.app ? this.app.screen.width - 140 : 0
        });
        this.blackCardText.x = this.app.screen.width / 2 - this.blackCardText.width / 2;
        this.blackCardText.y = 100;
        this.app.stage.addChild(this.blackCardText);
    }
    
    createPlayerAreas() {
        if (!this.app) {
            return;
        }

        // For simplicity, we'll create areas for up to 4 players
        const playerCount = 4;
        const areaWidth = (this.app.screen.width - 100) / playerCount;
        
        for (let i = 0; i < playerCount; i++) {
            const playerContainer = new PIXI.Container();
            playerContainer.x = 50 + i * areaWidth;
            playerContainer.y = 250;
            this.app.stage.addChild(playerContainer);
            this.playerContainers[i] = playerContainer;
            
            // Player label
            const label = new PIXI.Text(`Player ${i + 1}`, {
                fontFamily: 'Arial',
                fontSize: 16,
                fill: 0xff00ff
            });
            label.x = areaWidth / 2 - label.width / 2;
            label.y = -30;
            playerContainer.addChild(label);
            
            // Hand area
            const handBg = new PIXI.Graphics();
            handBg.beginFill(0x000066, 0.5);
            handBg.drawRoundedRect(0, 0, areaWidth - 20, 120, 5);
            handBg.endFill();
            playerContainer.addChild(handBg);
            
            // Hand cards container
            const handCards = new PIXI.Container();
            handCards.x = 10;
            handCards.y = 10;
            playerContainer.addChild(handCards);
            playerContainer.handCards = handCards;
            
            // Score display
            const scoreText = new PIXI.Text('Score: 0', {
                fontFamily: 'Arial',
                fontSize: 14,
                fill: 0xffff00
            });
            scoreText.x = areaWidth / 2 - scoreText.width / 2;
            scoreText.y = 140;
            playerContainer.addChild(scoreText);
            playerContainer.scoreText = scoreText;
        }
    }
    
    createSubmitButton() {
        if (!this.app) {
            return;
        }

        const buttonBg = new PIXI.Graphics();
        buttonBg.beginFill(0xffff00);
        buttonBg.drawRoundedRect(this.app.screen.width / 2 - 75, this.app.screen.height - 80, 150, 40, 10);
        buttonBg.endFill();
        buttonBg.interactive = true;
        buttonBg.buttonMode = true;
        this.app.stage.addChild(buttonBg);
        
        const buttonText = new PIXI.Text('Submit Card', {
            fontFamily: 'Arial',
            fontSize: 16,
            fill: 0x000000,
            align: 'center'
        });
        buttonText.x = this.app.screen.width / 2 - buttonText.width / 2;
        buttonText.y = this.app.screen.height - 70;
        this.app.stage.addChild(buttonText);
        
        this.submitButton = { bg: buttonBg, text: buttonText };
        
        // Add click handler
        buttonBg.on('pointerdown', () => {
            this.onSubmitClick();
        });
    }
    
    createWinnerDisplay() {
        if (!this.app) {
            return;
        }

        this.winnerText = new PIXI.Text('', {
            fontFamily: 'Arial',
            fontSize: 24,
            fill: 0x00ff00,
            align: 'center'
        });
        this.winnerText.x = this.app.screen.width / 2 - this.winnerText.width / 2;
        this.winnerText.y = this.app.screen.height / 2 - 50;
        this.app.stage.addChild(this.winnerText);
    }
    
    updateGameState(state) {
        this.state = state;
        if (!this.app) {
            return;
        }
        
        // Update black card
        if (state.currentBlackCard) {
            this.blackCardText.text = state.currentBlackCard.text;
            this.blackCardText.x = this.app.screen.width / 2 - this.blackCardText.width / 2;
        } else {
            this.blackCardText.text = '';
        }
        
        // Update player hands and scores
        Object.keys(this.playerContainers).forEach(playerIndex => {
            const playerId = parseInt(playerIndex);
            const container = this.playerContainers[playerId];
            
            // Update hand
            if (state.playerHands && state.playerHands[playerId]) {
                this.updatePlayerHand(container, state.playerHands[playerId]);
            }
            
            // Update score
            if (state.scores && state.scores[playerId] !== undefined) {
                container.scoreText.text = `Score: ${state.scores[playerId]}`;
            }
            
            // Highlight current player's turn
            container.alpha = state.currentPlayerTurn === playerId ? 1.0 : 0.5;
        });
        
        // Update submitted cards
        if (state.submittedCards) {
            this.updateSubmittedCards(state.submittedCards);
        }
        
        // Update winner
        if (state.roundWinner) {
            this.winnerText.text = `${state.roundWinner.nickname} wins the round!`;
            this.winnerText.x = this.app.screen.width / 2 - this.winnerText.width / 2;
            
            // Fade out after 3 seconds
            setTimeout(() => {
                this.winnerText.text = '';
            }, 3000);
        } else {
            this.winnerText.text = '';
        }
    }
    
    updatePlayerHand(container, cards) {
        // Clear existing cards
        container.handCards.removeChildren();
        
        // Add card sprites
        cards.forEach((card, index) => {
            const cardBg = new PIXI.Graphics();
            cardBg.beginFill(0xffffff);
            cardBg.drawRoundedRect(0, 0, 80, 100, 5);
            cardBg.endFill();
            cardBg.x = index * 90;
            cardBg.interactive = true;
            cardBg.buttonMode = true;
            
            const cardText = new PIXI.Text(card.text.substring(0, 20) + '...', {
                fontFamily: 'Arial',
                fontSize: 10,
                fill: 0x000000,
                align: 'center',
                wordWrap: true,
                wordWrapWidth: 70
            });
            cardText.x = index * 90 + 40 - cardText.width / 2;
            cardText.y = 50 - cardText.height / 2;
            
            // Select card on click
            cardBg.on('pointerdown', () => {
                // Deselect all cards
                container.handCards.children.forEach(child => {
                    if (child instanceof PIXI.Graphics) {
                        child.clear();
                        child.beginFill(0xffffff);
                        child.drawRoundedRect(0, 0, 80, 100, 5);
                        child.endFill();
                    }
                });
                
                // Select this card
                cardBg.clear();
                cardBg.beginFill(0xffff00);
                cardBg.drawRoundedRect(0, 0, 80, 100, 5);
                cardBg.endFill();
                
                // Notify main game
                this.onCardSelected(card.id);
            });
            
            container.handCards.addChild(cardBg);
            container.handCards.addChild(cardText);
        });
    }
    
    updateSubmittedCards(submittedCards) {
        if (!this.app) {
            return;
        }

        // Remove existing submitted cards display
        // For simplicity, we'll just update the player areas to show submitted cards
        // In a full implementation, we'd have a separate area for submitted cards
        
        Object.keys(this.playerContainers).forEach(playerIndex => {
            const playerId = parseInt(playerIndex);
            const container = this.playerContainers[playerId];
            
            // Check if this player submitted a card
            const submission = submittedCards.find(s => s.player_id == playerId);
            if (submission) {
                // Add a visual indicator that the player has submitted
                const submittedMark = new PIXI.Text('✓ Submitted', {
                    fontFamily: 'Arial',
                    fontSize: 14,
                    fill: 0x00ff00
                });
                submittedMark.x = container.x + (container.width ? container.width / 2 - submittedMark.width / 2 : 40);
                submittedMark.y = container.y - 20;
                
                // Remove existing mark if any
                const existingMark = this.app.stage.getChildByName(`submitted-mark-${playerId}`);
                if (existingMark) {
                    this.app.stage.removeChild(existingMark);
                }
                
                submittedMark.name = `submitted-mark-${playerId}`;
                this.app.stage.addChild(submittedMark);
            }
        });
    }
    
    onSubmitClick() {
        // This would be connected to the main game logic
        console.log('Submit button clicked');
        // In a real implementation, this would trigger a card submission
    }
    
    onCardSelected(cardId) {
        // This would be connected to the main game logic
        console.log('Card selected:', cardId);
        // In a real implementation, this would prepare the card for submission
    }
    
    resize(width, height) {
        if (!this.app) {
            return;
        }
        this.app.renderer.resize(width, height);
        // Reposition elements based on new size
        // This would be expanded in a full implementation
    }
}

// Export for use in main HTML
window.CAGameVisualization = CAGameVisualization;