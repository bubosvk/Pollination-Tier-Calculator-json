<?php
/**
 * GitHub Tier Calculator - JSON API
 * Volanie: json.php?username=githubusername
 */

// Nastavenie hlavičiek pre JSON výstup
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *'); // Voliteľné, pre povolenie CORS

// Inicializácia premenných
$username = $_GET['username'] ?? '';
$username = trim($username);
$error = null;

// Ak nie je zadané meno, vráti chybu hneď na začiatku
if (empty($username)) {
    echo json_encode([
        'success' => false,
        'error' => 'No username provided. Use ?username=githubusername'
    ]);
    exit;
}

// Konfigurácia systému úrovní
$threshold = 8.0;
$maxPoints = 14.0;

$levelThresholds = [
    1 => ['min' => 0.0,  'name' => 'Beginner'],
    2 => ['min' => 2.0,  'name' => 'Amateur'],
    3 => ['min' => 4.0,  'name' => 'Intermediate'],
    4 => ['min' => 6.0,  'name' => 'Advanced'],
    5 => ['min' => 8.0,  'name' => 'Qualified']
];

// 1. Získanie základných údajov používateľa
$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, "https://api.github.com/users/" . urlencode($username));
curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
curl_setopt($ch, CURLOPT_USERAGENT, "GitHub-Tier-Calculator-API");
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

$response = curl_exec($ch);
$curlError = curl_error($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($response === false) {
    $error = "Connection error (cURL): " . $curlError;
} elseif ($httpCode === 403) {
    $error = "GitHub API rate limit exceeded. Please try again later.";
} elseif ($httpCode === 404) {
    $error = "User '@{$username}' was not found.";
} elseif ($httpCode !== 200) {
    $error = "GitHub API communication error. HTTP Code: " . $httpCode;
}

if ($error) {
    echo json_encode([
        'success' => false,
        'error' => $error
    ]);
    exit;
}

$userData = json_decode($response, true);

// 2. Získanie repozitárov (hviezdičky)
$chRepos = curl_init();
curl_setopt($chRepos, CURLOPT_URL, "https://api.github.com/users/" . urlencode($username) . "/repos?per_page=100");
curl_setopt($chRepos, CURLOPT_RETURNTRANSFER, 1);
curl_setopt($chRepos, CURLOPT_USERAGENT, "GitHub-Tier-Calculator-API");
curl_setopt($chRepos, CURLOPT_SSL_VERIFYPEER, false);
$reposResponse = curl_exec($chRepos);
curl_close($chRepos);

$totalStars = 0;
$validReposCount = 0;
if ($reposResponse) {
    $reposData = json_decode($reposResponse, true);
    if (is_array($reposData)) {
        foreach ($reposData as $repo) {
            if (empty($repo['fork']) && !empty($repo['size'])) {
                $totalStars += $repo['stargazers_count'] ?? 0;
                $validReposCount++;
            }
        }
    }
}

// 3. Získanie commitov za posledných 90 dní
$ninetyDaysAgo = (new DateTime())->modify('-90 days')->format('Y-m-d');
$chCommits = curl_init();
curl_setopt($chCommits, CURLOPT_URL, "https://api.github.com/search/commits?q=author:" . urlencode($username) . "+committer-date:>" . $ninetyDaysAgo);
curl_setopt($chCommits, CURLOPT_RETURNTRANSFER, 1);
curl_setopt($chCommits, CURLOPT_USERAGENT, "GitHub-Tier-Calculator-API");
curl_setopt($chCommits, CURLOPT_HTTPHEADER, ['Accept: application/vnd.github.cloak-preview+json']);
curl_setopt($chCommits, CURLOPT_SSL_VERIFYPEER, false);
$commitsResponse = curl_exec($chCommits);
curl_close($chCommits);

$totalCommits = 0;
if ($commitsResponse) {
    $commitsData = json_decode($commitsResponse, true);
    $totalCommits = $commitsData['total_count'] ?? 0;
}

// --- VÝPOČET BODOV ---

// Vek účtu (0.5 boda za mesiac, max 6)
$createdAt = new DateTime($userData['created_at']);
$now = new DateTime();
$diff = $now->diff($createdAt);
$months = ($diff->y * 12) + $diff->m;
$agePoints = min(6.0, round($months * 0.5, 1));

// Hviezdičky (0.1 boda za hviezdu, max 5)
$starsPoints = min(5.0, round($totalStars * 0.1, 1));

// Commity (0.1 boda za commit, max 2)
$commitsPoints = min(2.0, round($totalCommits * 0.1, 1));

// Repozitáre (0.5 boda za repozitár, max 1)
$repoPoints = min(1.0, round($validReposCount * 0.5, 1));

// Celkové body
$totalPoints = $agePoints + $starsPoints + $commitsPoints + $repoPoints;

// Úroveň
$level = 1;
$levelName = 'Beginner';
foreach (array_reverse($levelThresholds, true) as $lvl => $data) {
    if ($totalPoints >= $data['min']) {
        $level = $lvl;
        $levelName = $data['name'];
        break;
    }
}

// Výpočet chýbajúcich bodov
$nextLevelPoints = 0.0;
if ($level < 5) {
    $nextLevelPoints = max(0, $levelThresholds[$level + 1]['min'] - $totalPoints);
}
$pointsToQualify = max(0, $threshold - $totalPoints);
$levelEmoji = ($totalPoints >= $threshold) ? '🌱' : '🍄';

// --- ZOSTAVENIE JSON ODPOVEDE ---
$output = [
    'success' => true,
    'username' => $userData['login'],
    'profile' => [
        'name' => $userData['name'] ?? $userData['login'],
        'avatar_url' => $userData['avatar_url'],
        'html_url' => $userData['html_url'],
        'created_at' => $userData['created_at']
    ],
    'raw_stats' => [
        'account_age_months' => $months,
        'total_stars' => $totalStars,
        'commits_last_90_days' => $totalCommits,
        'valid_repositories' => $validReposCount
    ],
    'points' => [
        'age' => $agePoints,
        'stars' => $starsPoints,
        'commits' => $commitsPoints,
        'repositories' => $repoPoints,
        'total' => round($totalPoints, 1),
        'max_possible' => $maxPoints
    ],
    'level_info' => [
        'level' => $level,
        'level_name' => $levelName,
        'points_to_next_level' => round($nextLevelPoints, 1),
        'points_to_qualify' => round($pointsToQualify, 1),
        'is_qualified' => ($pointsToQualify == 0),
        'seed_tier_emoji' => $levelEmoji
    ]
];

// Vrátenie výsledku
echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
?>
