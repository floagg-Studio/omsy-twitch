<?php
header('Content-Type: application/json; charset=utf-8');

$login = strtolower($_GET['user'] ?? '');
if (!__Twitch->valid_login($login)) {
	http_response_code(400);
	echo json_encode(['error' => 'Paramètre user invalide']);
	exit;
}

$stream = __Twitch->get_stream($login);
if ($stream === null) {
	http_response_code(502);
	echo json_encode(['error' => 'Erreur API Twitch']);
	exit;
}

echo json_encode($stream);