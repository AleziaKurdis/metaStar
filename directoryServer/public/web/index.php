<?php
declare(strict_types=1);

$config = require dirname(__DIR__, 2) . '/config/config.php';
$serverName = trim((string)($config['metaverse_nick_name'] ?? ''));
if ($serverName === '') {
    $serverName = trim((string)($config['metaverse_name'] ?? ''));
}
if ($serverName === '') {
    $serverName = 'Overte Metaverse';
}
$description = trim((string)($config['metaverse_description'] ?? ''));
if ($description === '') {
    $description = 'A place to connect, explore, create, and meet others in this independent metaverse.';
}
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="<?= $escape($description) ?>">
    <title><?= $escape($serverName) ?> · Overte Directory Server</title>
    <link rel="stylesheet" href="welcome.css">
    <link rel="stylesheet" href="../brand.css">
</head>
<body>
    <main class="welcome-shell">
        <header class="welcome-header">
            <a class="brand" href="/web/" aria-label="Directory Server home">
                <img class="brand-logo" src="../logo.php" alt="Directory Server">
                <span class="brand-subtitle">DIRECTORY SERVER</span>
            </a>
            <span class="server-label">INDEPENDENT METAVERSE</span>
        </header>

        <section class="welcome-content" aria-labelledby="page-title">
            <div class="eyebrow">WELCOME TO</div>
            <h1 id="page-title"><?= $escape($serverName) ?></h1>
            <p class="welcome-description"><?= nl2br($escape($description)) ?></p>
            <nav class="welcome-actions" aria-label="Account">
                <a class="action action-primary" href="/login/">Sign in</a>
                <a class="action action-secondary" href="/register/">Create an account</a>
            </nav>
        </section>

        <footer>
            <span>Powered by MetaStar</span>
            <span>Open infrastructure for the Overte metaverse</span>
        </footer>
    </main>
</body>
</html>
