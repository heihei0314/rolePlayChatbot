<?php
// tts.php
// Directory where audio files will be saved (must be writable by the web server)
$outputDir = __DIR__ . '/audio/';
$outputFile = $outputDir . 'output_' . time() . '.mp3';
$outputUrl = 'audio/' . basename($outputFile); // Relative URL for the audio file

// Ensure the audio directory exists
if (!is_dir($outputDir)) {
    mkdir($outputDir, 0755, true);
}

// Text to convert to speech (sanitize user input)
$text = isset($_POST['text']) ? $_POST['text'] : "Hello, this is not a test.";
$text = escapeshellarg($text); // Escape for security to prevent command injection

// Path to Python executable and script
$pythonPath = 'python3'; // Adjust to your Python path
$scriptPath = __DIR__ . '/tts.py';

// Command to execute the Python script
$command = "$pythonPath $scriptPath $text " . escapeshellarg($outputFile);
$output = shell_exec($command . " 2>&1");

// Check if the audio file was created
if (file_exists($outputFile)) {
    // Output HTML with autoplay audio
    header('Content-Type: text/html; charset=UTF-8');
?>
<!DOCTYPE html>
<html>
<head>
    <title>Text to Speech</title>
</head>
<body>
    <h2>Text to Speech</h2>
    <p>Playing: "<?php echo htmlspecialchars($_POST['text'] ); ?>"</p>
    <audio controls autoplay>
        <source src="<?php echo htmlspecialchars($outputUrl); ?>" type="audio/mpeg">
        Your browser does not support the audio element.
    </audio>
    <br>
    <a href="index.html">Go back</a>
</body>
</html>
<?php
} else {
    // Handle errors
    header('Content-Type: text/html; charset=UTF-8');
?>
<!DOCTYPE html>
<html>
<head>
    <title>Text to Speech Error</title>
</head>
<body>
    <h2>Error</h2>
    <p>Error generating audio: <?php echo htmlspecialchars($output); ?></p>
    <a href="index.html">Go back</a>
</body>
</html>
<?php
}
?>