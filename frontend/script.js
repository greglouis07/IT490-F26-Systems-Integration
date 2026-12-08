
/*
Git Happens - Frontend Authentication
Handles login/register switching, form validation,
and communication with the PHP authentication endpoint.
*/

// Get the login and registration sections
const loginSection = document.getElementById("login-section");
const registerSection = document.getElementById("register-section");

// Get the navigation links
const showRegister = document.getElementById("show-register");
const showLogin = document.getElementById("show-login");

// Get both forms
const loginForm = document.getElementById("login-form");
const registerForm = document.getElementById("register-form");

// Get the message element
const authMessage = document.getElementById("auth-message");

//2FA code section and form
const twoFactorSection = document.getElementById("twofactor-section");
const twoFactorForm = document.getElementById("twofactor-form");
let pendingUsername = "";

// Display a message to the user
function displayMessage(message, isError = false) {
    authMessage.textContent = message;
    authMessage.style.color = isError ? "#dc2626" : "#16a34a";
}

// Switch to the registration form
showRegister.addEventListener("click", function(event) {
    event.preventDefault();

    loginSection.hidden = true;
    registerSection.hidden = false;

    displayMessage("");
});

// Switch back to the login form
showLogin.addEventListener("click", function(event) {
    event.preventDefault();

    registerSection.hidden = true;
    loginSection.hidden = false;

    displayMessage("");
});

// Handle login form submission
loginForm.addEventListener("submit", async function(event) {
    event.preventDefault();

    const username = document.getElementById("login-username").value.trim();
    const password = document.getElementById("login-password").value;

    // Check for empty fields
    if (!username || !password) {
        displayMessage("Please enter your username and password.", true);
        return;
    }

    // Send login credentials to the PHP endpoint
    displayMessage("Logging in...");

    try {
        const response = await fetch("auth.php", {
            method: "POST",
            headers: {
                "Content-Type": "application/json"
            },
            body: JSON.stringify({
                type: "login",
                username: username,
                password: password
            })
        });

        const data = await response.json();

        if (data.success) {
            //2FA code correct box
            if (data.twoFactorRequired) {
                pendingUsername = username;
                loginSection.hidden = true;
                twoFactorSection.hidden = false;
                displayMessage(data.message || "Login code sent to your email.");
                return;
            }
            displayMessage(data.message || "Login successful!");
            //glb9 home page redirect from login
            window.location.href = "homePage.html";

            // Homepage navigation will be enabled after
            // authentication and session handling are ready.

        } else {
            displayMessage(data.message || "Login failed.", true);
        }

    } catch (error) {
        console.error("Login request failed:", error);

        displayMessage(
            "Unable to connect to the authentication service.",
            true
        );
    }
});

// Handle registration form submission
registerForm.addEventListener("submit", async function(event) {
    event.preventDefault();

    const username = document.getElementById("register-username").value.trim();
    const email = document.getElementById("register-email").value.trim();
    const password = document.getElementById("register-password").value;
    const confirmPassword = document.getElementById("confirm-password").value;

    // Check for empty fields
    if (!username || !email || !password || !confirmPassword) {
        displayMessage("Please complete all registration fields.", true);
        return;
    }

    // Verify that both passwords match
    if (password !== confirmPassword) {
        displayMessage("Passwords do not match. Please try again.", true);
        return;
    }

//glb9 backend handler send reg to auth.php
    displayMessage("Registering... ");

    try
    {
        const response = await fetch("auth.php",
        {
            method: "POST",
            headers: {"Content-Type": "application/json"},
            body: JSON.stringify({
                type: "register",
                username: username,
                email: email,
                password: password
            })
        });

        const data = await response.json();

        if (data.success) 
        {
            displayMessage(data.message || "Registration succesful! Log in now.");
            registerForm.reset();
        }
        else
        {
            displayMessage(data.message || "Registration failed.", true);
        }
    } catch (error) {
        console.error("Registration request failed:", error);
        displayMessage("Unable to connect to authentication service.", true
        );
    }
});

//2FA send the emailed code to auth.php
twoFactorForm.addEventListener("submit", async function(event) {
    event.preventDefault();
    const code = document.getElementById("twofactor-code").value.trim();
    if (!/^[0-9]{6}$/.test(code)) {
        displayMessage("Please enter the 6 digit code from your email.", true);
        return;
    }
    displayMessage("Checking code...");
    try {
        const response = await fetch("auth.php", {
            method: "POST",
            headers: {
                "Content-Type": "application/json"
            },
            body: JSON.stringify({
                type: "verify_2fa",
                username: pendingUsername,
                twoFactorCode: code
            })
        });
        const data = await response.json();
        if (data.success) {
            //2FA code was right, auth.php set the session cookie
            window.location.href = "homePage.html";
        } else {
            displayMessage(data.message || "Invalid code.", true);
        }
    } catch (error) {
        console.error("2FA request failed:", error);
        displayMessage("Unable to connect to the authentication service.", true);
    }
});
