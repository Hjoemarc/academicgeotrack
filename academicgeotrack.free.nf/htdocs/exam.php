<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>AI Secure Exam System (Persistent Warning)</title>
    <script src="https://cdn.jsdelivr.net/npm/@tensorflow/tfjs"></script>
    <script src="https://cdn.jsdelivr.net/npm/@tensorflow-models/coco-ssd"></script>
    <style>
        body { font-family: Arial, sans-serif; text-align: center; margin-top: 50px; }
        #videoElement { width: 320px; height: 240px; background-color: #222; border: 3px solid #333; border-radius: 8px; transform: scaleX(-1); }
        #timer { font-size: 24px; font-weight: bold; color: red; margin: 15px 0; }
        .warning { color: white; background-color: red; padding: 10px; display: none; font-weight: bold; width: 50%; margin: 10px auto; border-radius: 5px; }
        .info { color: #333; background-color: #e2e3e5; padding: 10px; width: 50%; margin: 10px auto; border-radius: 5px; font-size: 14px; }
        .exam-box { border: 1px solid #ccc; padding: 20px; width: 60%; margin: 0 auto; border-radius: 8px; text-align: left; }
    </style>
</head>
<body>

    <h2>Online Exam</h2>
    <div id="aiStatus" class="info">Loading AI Model... Please wait.</div>
    <div id="warningBox" class="warning">Warning! Action logged.</div>
    
    <div>
        <video autoplay="true" id="videoElement" playsinline></video>
    </div>

    <div id="timer">Time Remaining: 05:00</div>

    <div class="exam-box">
        <h3>Question 1:</h3>
        <p>What is the capital of France?</p>
        <input type="radio" name="q1" value="Paris"> Paris<br>
        <input type="radio" name="q1" value="London"> London<br>
        <br>
        <button onclick="submitExam()">Submit Exam</button>
    </div>

    <script>
        const video = document.getElementById("videoElement");
        const warningBox = document.getElementById("warningBox");
        const aiStatus = document.getElementById("aiStatus");

        // Variables for server protection and warning display
        let lastLogTime = 0;
        const LOG_COOLDOWN_MS = 5000; 
        
        let hideWarningTimeout; // Controls when the warning disappears
        let isPhoneVisible = false; // Tracks if the phone is currently on screen

        // 1. START WEBCAM
        if (navigator.mediaDevices.getUserMedia) {
            navigator.mediaDevices.getUserMedia({ video: true })
                .then(function (stream) {
                    video.srcObject = stream;
                    video.onloadeddata = () => {
                        startAI();
                    };
                })
                .catch(function (error) {
                    alert("You must allow camera access to take this exam.");
                });
        }

        // 2. LOAD AI AND DETECT PHONES
        async function startAI() {
            try {
                const model = await cocoSsd.load();
                aiStatus.innerText = "AI Active: Monitoring in Real-Time...";
                aiStatus.style.backgroundColor = "#d4edda"; 
                detectFrame(model);
            } catch (error) {
                console.error("Error loading AI:", error);
                aiStatus.innerText = "Error loading AI. Refresh page.";
            }
        }

        // The real-time loop
        async function detectFrame(model) {
            if (video.readyState === 4) { 
                const predictions = await model.detect(video);
                
                let phoneDetected = false;
                predictions.forEach(prediction => {
                    if (prediction.class === 'cell phone') {
                        phoneDetected = true;
                    }
                });

                if (phoneDetected) {
                    isPhoneVisible = true;
                    warningBox.innerText = "Warning: Cell phone detected on camera! Please put it away.";
                    warningBox.style.display = 'block';
                    
                    // CLEAR the hide timeout every frame the phone is seen, so it stays on screen forever
                    clearTimeout(hideWarningTimeout); 
                    
                    // Cooldown logic for server logs
                    const currentTime = Date.now();
                    if (currentTime - lastLogTime > LOG_COOLDOWN_MS) {
                        logCheatingAttempt("Phone detected via AI");
                        lastLogTime = currentTime; 
                    }
                } else {
                    // If the phone is no longer detected
                    if (isPhoneVisible) {
                        isPhoneVisible = false;
                        
                        // Wait 1 second before hiding it. This stops the red box from "flickering" 
                        // if the AI loses track of the phone for a split second.
                        hideWarningTimeout = setTimeout(() => {
                            warningBox.style.display = 'none';
                        }, 1000);
                    }
                }
            }
            
            requestAnimationFrame(() => detectFrame(model));
        }

        // 3. DETECT TAB SWITCHING OR MINIMIZING
        document.addEventListener("visibilitychange", function() {
            if (document.hidden) {
                // They just left the tab
                logCheatingAttempt("Tab switch/minimize detected");
            } else {
                // They just came back to the tab. Show them a warning if the phone warning isn't already active.
                if (!isPhoneVisible) {
                    warningBox.innerText = "Warning: Browser minimized or tab switched! This was logged.";
                    warningBox.style.display = 'block';
                    
                    clearTimeout(hideWarningTimeout);
                    hideWarningTimeout = setTimeout(() => {
                        warningBox.style.display = 'none';
                    }, 4000); // Tab warnings disappear after 4 seconds
                }
            }
        });

        // 4. SEND CHEAT LOG TO PHP SERVER
        function logCheatingAttempt(reason) {
            fetch('log_cheat.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    student_id: "Student_001", 
                    reason: reason,
                    time: new Date().toLocaleTimeString()
                })
            })
            .then(response => response.json())
            .then(data => console.log("Server logged:", data.message))
            .catch(err => console.error("Logging failed", err));
        }

        // 5. EXAM TIMER
        let timeLeft = 300; 
        const timerElement = document.getElementById('timer');
        const countdown = setInterval(() => {
            if (timeLeft <= 0) {
                clearInterval(countdown);
                alert("Time is up! Auto-submitting exam.");
                submitExam();
            } else {
                let minutes = Math.floor(timeLeft / 60);
                let seconds = timeLeft % 60;
                seconds = seconds < 10 ? "0" + seconds : seconds;
                timerElement.innerText = `Time Remaining: ${minutes}:${seconds}`;
                timeLeft--;
            }
        }, 1000);

        function submitExam() {
            alert("Exam submitted successfully.");
        }
    </script>

</body>
</html>