<?php

header('Content-Type: application/json; charset=utf-8');

// Login Twitch : minuscules, chiffres, underscore (25 max)
$user = strtolower(trim($_POST['user'] ?? ''));
if (!__Twitch->valid_login($user)) {
	http_response_code(400);
	echo json_encode(['error' => 'Paramètre user invalide']);
	exit;
}

$channel = __Twitch->get_channel($user);

if ($channel === false) {
	http_response_code(502);
	echo json_encode(['error' => 'Erreur API Twitch']);
	exit;
}
if ($channel === null) {
	http_response_code(404);
	echo json_encode(['error' => 'Chaîne introuvable']);
	exit;
}

echo json_encode($channel, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);