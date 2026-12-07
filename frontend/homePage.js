
const searchForm = document.getElementById("card-search-form");
const searchInput = document.getElementById("pokemon-search");
const searchResults = document.getElementById("card-results");
const searchMessage = document.getElementById("search-message");

const collectionContainer = document.getElementById("my-collection");
const collectionValue = document.getElementById("collection-value");

// glb9 Watchlist container
const watchlistContainer = document.getElementById("my-watchlist");

let collection = [];


// ---------------------------------------------
// COLLECTION FUNCTIONS
// ---------------------------------------------

async function collectionRequest(action, cardId) {
    const response = await fetch("collection.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        credentials: "same-origin",
        body: JSON.stringify({ action, cardId })
    });

    return response.json();
}


// Load collection from database
async function loadCollection() {
    const data = await collectionRequest("get_collection");

    if (data.success) {
        collection = data.collection;
    }

    displayCollection();
}


// Display collection on homepage
function displayCollection() {
    collectionContainer.innerHTML = "";

    if (collection.length === 0) {
        collectionContainer.textContent =
            "No Pokémon cards added yet.";
    }

    collection.forEach(card => {
        const cardElement = document.createElement("div");
        // Bootstrap responsive Portfolio grid
        cardElement.classList.add(
            "col-12",
            "col-sm-6",
            "col-md-4",
            "col-lg-3"
        );

        const name = document.createElement("h3");
        name.textContent = card.name + " x" + card.quantity;

        const image = document.createElement("img");

        image.src = card.image
            ? (card.image.includes("assets.tcgdex.net")
                ? card.image + "/low.webp"
                : card.image)
            : "https://placehold.co/180x250?text=No+Image";

        image.alt = card.name;
        image.width = 120;

        image.onerror = function () {
            this.onerror = null;
            this.src = "https://placehold.co/180x250?text=No+Image";
        };

        const removeButton = document.createElement("button");
        removeButton.textContent = "Remove";

        removeButton.addEventListener("click", async () => {
            await collectionRequest(
                "remove_from_collection",
                card.id
            );

            loadCollection();
        });

        cardElement.append(name, image, removeButton);
        collectionContainer.appendChild(cardElement);
    });

    collectionValue.textContent = "$0.00";
}


// ---------------------------------------------
// WATCHLIST FUNCTIONS
// ---------------------------------------------

// glb9 Watchlist requests go through watchlist.php
async function watchlistRequest(action, cardId, targetPrice) {
    const response = await fetch("watchlist.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        credentials: "same-origin",
        body: JSON.stringify({
            action,
            cardId,
            targetPrice
        })
    });

    return response.json();
}


// Load saved Watchlist cards from the database
async function loadWatchlist() {
    try {
        const data = await watchlistRequest("get_watchlist");

        displayWatchlist(
            data.success ? data.watchlist : []
        );

    } catch (error) {
        console.error("Watchlist loading error:", error);

        watchlistContainer.textContent =
            "Unable to load your watchlist.";
    }
}


// Display cards currently being watched
function displayWatchlist(watchlist) {
    watchlistContainer.innerHTML = "";

    if (!Array.isArray(watchlist) || watchlist.length === 0) {
        watchlistContainer.textContent =
            "No cards on your watchlist yet.";
        return;
    }

    watchlist.forEach(card => {
        const cardElement = document.createElement("div");
        // Bootstrap responsive Watchlist grid
        cardElement.classList.add(
            "col-12",
            "col-sm-6",
            "col-md-4",
            "col-lg-3"
        );

        // Pokemon card name
        const name = document.createElement("h3");
        name.textContent = card.name;

        // Pokemon card image
        const image = document.createElement("img");

        image.src = card.image_url ||
            "https://placehold.co/180x250?text=No+Image";

        image.alt = card.name;
        image.width = 120;

        image.onerror = function () {
            this.onerror = null;
            this.src = "https://placehold.co/180x250?text=No+Image";
        };

        // Current market price and target price
        const prices = document.createElement("p");

        prices.textContent =
            "Current: $" + (card.market_price ?? "N/A") +
            " | Target: $" + card.target_price +
            (card.alerted_at ? " | Alert sent" : "");

        // Stop Watching button
        const removeButton = document.createElement("button");
        removeButton.textContent = "Stop Watching";

        removeButton.addEventListener("click", async () => {
            try {
                const data = await watchlistRequest(
                    "remove_watch",
                    card.card_id
                );

                if (!data.success) {
                    alert(
                        data.message ||
                        "Could not remove card from watchlist."
                    );
                    return;
                }

                loadWatchlist();

            } catch (error) {
                console.error("Watchlist removal error:", error);
                alert("Could not remove card from watchlist.");
            }
        });

        cardElement.append(
            name,
            image,
            prices,
            removeButton
        );

        watchlistContainer.appendChild(cardElement);
    });
}


// ---------------------------------------------
// SEARCH POKEMON CARDS
// ---------------------------------------------

// Display Pokemon cards without making another API request
function displaySearchResults(cards) {
    searchResults.innerHTML = "";

    // Display first 30 search results
    cards.slice(0, 30).forEach(card => {
        const cardElement = document.createElement("div");

        // Bootstrap responsive grid
        cardElement.classList.add(
            "col-12",
            "col-sm-6",
            "col-md-4",
            "col-lg-3"
        );

        // ---------------------------------------------
        // CARD NAME
        // ---------------------------------------------

        const name = document.createElement("h3");
        name.textContent = card.name;

        // ---------------------------------------------
        // CARD IMAGE
        // ---------------------------------------------

        const image = document.createElement("img");

        image.src = card.image_url ||
            "https://placehold.co/180x250?text=No+Image";

        image.alt = card.name;
        image.width = 120;

        image.onerror = function () {
            this.onerror = null;
            this.src = "https://placehold.co/180x250?text=No+Image";
        };

        // ---------------------------------------------
        // ADD TO COLLECTION BUTTON
        // ---------------------------------------------

        const addButton = document.createElement("button");
        addButton.textContent = "Add to Collection";

        addButton.addEventListener("click", async () => {
            const data = await collectionRequest(
                "add_to_collection",
                card.id
            );

            if (!data.success) {
                alert(
                    data.message || "Could not add the card."
                );
                return;
            }

            loadCollection();
        });

        // ---------------------------------------------
        // WATCH PRICE BUTTON
        // ---------------------------------------------

        const watchButton = document.createElement("button");
        watchButton.textContent = "Watch Price";

        watchButton.addEventListener("click", async () => {
            const targetPrice = prompt(
                "Alert me when " +
                card.name +
                " is at or below ($):"
            );

            // User canceled or entered nothing
            if (
                targetPrice === null ||
                targetPrice.trim() === ""
            ) {
                return;
            }

            try {
                const data = await watchlistRequest(
                    "add_watch",
                    card.id,
                    targetPrice.trim()
                );

                if (!data.success) {
                    alert(
                        data.message ||
                        "Could not add to watchlist."
                    );
                    return;
                }

                // Refresh watchlist after adding card
                loadWatchlist();

            } catch (error) {
                console.error("Watchlist add error:", error);
                alert("Could not add card to watchlist.");
            }
        });

        // ---------------------------------------------
        // OPEN CARD DETAILS
        // ---------------------------------------------

        cardElement.style.cursor = "pointer";

        cardElement.addEventListener("click", event => {

            // Don't navigate when a button is clicked
            if (event.target.closest("button")) {
                return;
            }

            // Save the selected Pokemon card
            sessionStorage.setItem(
                "selectedPokemonCard",
                JSON.stringify(card)
            );

            // Remember that the card was opened from search results
            sessionStorage.setItem("cardDetailsSource", "search");

            // Open Card Details page
            window.location.href = "cardDetails.html";
        });

        // ---------------------------------------------
        // DISPLAY CARD
        // ---------------------------------------------

        cardElement.append(
            name,
            image,
            addButton,
            watchButton
        );

        searchResults.appendChild(cardElement);
    });
}


// ---------------------------------------------
// SEARCH POKEMON CARDS FROM API
// ---------------------------------------------

async function searchCards(query) {
    searchMessage.textContent = "Searching...";
    searchResults.innerHTML = "";

    try {
        const response = await fetch("cardSearch.php", {
            method: "POST",
            headers: {
                "Content-Type": "application/json"
            },
            credentials: "same-origin",
            body: JSON.stringify({
                cardName: query
            })
        });

        const result = await response.json();

        if (!response.ok || !result.success) {
            throw new Error(
                result.message || "Could not retrieve cards."
            );
        }

        if (!Array.isArray(result.data)) {
            throw new Error("Invalid card search response.");
        }

        const cards = result.data;

        // ---------------------------------------------
        // SAVE SEARCH RESULTS
        // ---------------------------------------------

        // Store results so they can be restored later
        sessionStorage.setItem(
            "pokemonSearchResults",
            JSON.stringify(cards)
        );

        // Store the original search term
        sessionStorage.setItem(
            "pokemonSearchQuery",
            query
        );

        // ---------------------------------------------
        // DISPLAY SEARCH MESSAGE
        // ---------------------------------------------

        searchMessage.textContent = cards.length
            ? `Found ${cards.length} cards.`
            : "No Pokémon cards found.";

        // ---------------------------------------------
        // DISPLAY SEARCH RESULTS
        // ---------------------------------------------

        displaySearchResults(cards);

    } catch (error) {
        searchMessage.textContent =
            `Search failed: ${error.message}`;

        console.error("Card search error:", error);
    }
}

// ---------------------------------------------
// BROWSE POKEMON CARDS
// ---------------------------------------------

const browseResults = document.getElementById("browse-results");
const browseMessage = document.getElementById("browse-message");
const browseSort = document.getElementById("browse-sort");

// Retrieve saved cards from MySQL through RabbitMQ
async function loadBrowseCards() {
    browseMessage.textContent = "Loading Pokémon cards...";
    browseResults.innerHTML = "";

    try {
        const response = await fetch("browseCards.php", {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            credentials: "same-origin",
            body: JSON.stringify({
                sort: browseSort.value
            })
        });

        const data = await response.json();

        if (!response.ok || !data.success) {
            throw new Error(data.message || "Unable to browse cards.");
        }

        const cards = data.cards;

        if (!Array.isArray(cards)) {
            throw new Error("Invalid browse response.");
        }

        if (cards.length === 0) {
            browseMessage.textContent = "No cards available yet.";
            return;
        }

        browseMessage.textContent =
            `Showing ${cards.length} Pokémon cards.`;

        cards.forEach(card => {
            const cardElement = document.createElement("div");

            // Bootstrap responsive grid
            cardElement.classList.add(
                "col-12",
                "col-sm-6",
                "col-md-4",
                "col-lg-3"
            );

            const name = document.createElement("h3");
            name.textContent = card.name;

            const image = document.createElement("img");

            image.src = card.image_url
                ? (card.image_url.includes("assets.tcgdex.net")
                    ? card.image_url + "/low.webp"
                    : card.image_url)
                : "https://placehold.co/180x250?text=No+Image";

            image.alt = card.name;
            image.width = 120;

            image.onerror = function () {
                this.onerror = null;
                this.src = "https://placehold.co/180x250?text=No+Image";
            };

            const price = document.createElement("p");

            price.textContent = card.market_price != null
                ? `Market Price: $${Number(card.market_price).toFixed(2)}`
                : "Price unavailable";

            // Open card details when clicked
            cardElement.style.cursor = "pointer";

            cardElement.addEventListener("click", () => {
                sessionStorage.setItem(
                    "selectedPokemonCard",
                    JSON.stringify(card)
                );

                window.location.href = "cardDetails.html";
            });

            cardElement.append(name, image, price);
            browseResults.appendChild(cardElement);
        });

    } catch (error) {
        browseMessage.textContent =
            `Unable to load cards: ${error.message}`;

        console.error("Browse cards error:", error);
    }
}

// Reload cards when sorting option changes
browseSort.addEventListener("change", loadBrowseCards);

// Load saved cards when homepage opens
loadBrowseCards();


// ---------------------------------------------
// HANDLE SEARCH FORM
// ---------------------------------------------

searchForm.addEventListener("submit", event => {
    event.preventDefault();

    const query = searchInput.value.trim();

    if (query) {
        searchCards(query);
    }
});

// ---------------------------------------------
// RESTORE PREVIOUS POKEMON SEARCH RESULTS
// ---------------------------------------------

function restoreSearchResults() {
    // Only restore results when returning from Card Details
    const source = sessionStorage.getItem("cardDetailsSource");

    if (source !== "search") {
        return;
    }

    const savedQuery = sessionStorage.getItem("pokemonSearchQuery");
    const savedResults = sessionStorage.getItem("pokemonSearchResults");

    if (!savedQuery || !savedResults) {
        return;
    }

    try {
        const cards = JSON.parse(savedResults);

        if (!Array.isArray(cards)) {
            return;
        }

        // Restore the original search term
        searchInput.value = savedQuery;

        // Restore the results without calling the API
        displaySearchResults(cards);

        // Restore the results message
        searchMessage.textContent = cards.length
            ? `Found ${cards.length} cards.`
            : "No Pokémon cards found.";
        sessionStorage.removeItem("cardDetailsSource");

        searchResults.scrollIntoView({
            behavior: "instant",
            block: "start"
        });

    } catch (error) {
        console.error("Unable to restore search results:", error);
    }
}

// Restore saved results when the homepage loads
restoreSearchResults();



// ---------------------------------------------
// LOAD COLLECTION AND WATCHLIST
// ---------------------------------------------

loadCollection();
loadWatchlist();


// ---------------------------------------------
// SESSION VALIDATION
// ---------------------------------------------
// Check whether the user has a valid session
async function validateSession() {
    try {
        const response = await fetch("auth.php", {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            credentials: "same-origin",
            body: JSON.stringify({
                type: "validate_session"
            })
        });

        if (response.status === 401) {
            console.log("Session expired or invalid. Redirecting to login.");
            window.location.replace("index.html");
            return;
        }

        if (!response.ok) {
            console.error("Session validation server error:", response.status);
            return;
        }

        const data = await response.json();

        if (!data.success) {
            console.error("Unexpected session validation response:", data.message);
            return;
        }

        console.log("Session validated successfully.");

    } catch (error) {
        console.error("Unable to validate session:", error);
    }
}

// ---------------------------------------------
// LOG OUT
// ---------------------------------------------

async function logout() {
    try {
        const response = await fetch("auth.php", {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            credentials: "same-origin",
            body: JSON.stringify({
                type: "logout"
            })
        });

        const data = await response.json();

        if (!response.ok || !data.success) {
            console.error("Logout failed:", data.message);
            return;
        }

        window.location.replace("index.html");

    } catch (error) {
        console.error("Logout error:", error);
    }
}


// Validate the user's session
validateSession();


// Handle logout link
document.getElementById("logout-link").addEventListener(
    "click",
    function (event) {
        event.preventDefault();
        logout();
    }
);
