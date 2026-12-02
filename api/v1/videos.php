<?php

header('Content-Type: application/json; charset=utf-8');

$user = strtolower(trim($_GET['user'] ?? ''));
if (!__Twitch->valid_login($user)) {
	http_response_code(400);
	echo json_encode(['error' => 'Paramètre user invalide']);
	exit;
}

// Nombre de vidéos : 1 à 10 (défaut 4)
$count = isset($_GET['count']) ? (int) $_GET['count'] : 4;
if ($count < 1 || $count > 10) {
	http_response_code(400);
	echo json_encode(['error' => 'Paramètre count invalide (1 à 10)']);
	exit;
}

$videos = __Twitch->get_videos($user, $count);

if ($videos === false) {
	http_response_code(502);
	echo json_encode(['error' => 'Erreur API Twitch']);
	exit;
}
if ($videos === null) {
	http_response_code(404);
	echo json_encode(['error' => 'Chaîne introuvable']);
	exit;
}

echo json_encode(['videos' => $videos], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);