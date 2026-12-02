<?php

/**
 * Module Twitch pour Omsy (floagg Studio)
 * Statut live, infos de chaîne et dernières vidéos via l'API Helix.
 * Authentification : app access token (client credentials), mis en cache dans Redis.
 */
class Twitch {

	private $id;
	private $secret;
	private $ttl;			// Cache des streams (secondes)
	private $ttl_channel;	// Cache du profil/chaîne (secondes)
	private $ttl_videos;	// Cache des vidéos (secondes)

	public function __construct() {
		$cfg = __OmsyMain->__Applications->twitch;
		$this->id     = (string) $cfg->id;
		$this->secret = (string) $cfg->secret;
		$this->ttl         = isset($cfg->ttl) ? max(1, (int) $cfg->ttl) : 30;
		$this->ttl_channel = isset($cfg->ttl_channel) ? max(1, (int) $cfg->ttl_channel) : 600;
		$this->ttl_videos  = isset($cfg->ttl_videos) ? max(1, (int) $cfg->ttl_videos) : 600;
	}

	/* ------------------------------------------------------------------ */
	/* Utilitaires                                                        */
	/* ------------------------------------------------------------------ */

	/** Valide un login Twitch (minuscules, chiffres, underscore, 25 max). */
	public function valid_login($login) {
		return is_string($login) && preg_match('/^[a-z0-9_]{1,25}$/', $login) === 1;
	}

	/** Construit une query string avec clés répétées (user_login=a&user_login=b). */
	private function query($params) {
		$out = [];
		foreach ($params as $k => $v) {
			foreach ((array) $v as $item) {
				$out[] = rawurlencode($k) . '=' . rawurlencode((string) $item);
			}
		}
		return implode('&', $out);
	}

	/** Requête cURL. Retourne [code HTTP, JSON décodé]. */
	private function curl($url, $headers, $post = null) {
		$ch = curl_init($url);
		$opts = [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT        => 8,
			CURLOPT_CONNECTTIMEOUT => 4,
			CURLOPT_HTTPHEADER     => $headers,
		];
		if ($post !== null) {
			$opts[CURLOPT_POST]       = true;
			$opts[CURLOPT_POSTFIELDS] = http_build_query($post);
		}
		curl_setopt_array($ch, $opts);
		$body = curl_exec($ch);
		$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		if ($body === false) {
			return [0, null];
		}
		return [$code, json_decode($body, true)];
	}

	/* ------------------------------------------------------------------ */
	/* Authentification (app access token)                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Retourne le token applicatif. Un verrou Redis évite que plusieurs
	 * processus le renouvellent en même temps.
	 */
	private function get_token($force = false) {
		$redis = __OmsyRedis;
		$old   = $redis->get('twitch_token');

		if (!$force && $old) {
			return $old;
		}

		// Verrou de renouvellement (10 s)
		if (!$redis->set('twitch_token:lock', 1, ['nx', 'ex' => 10])) {
			// Un autre processus renouvelle : on attend le nouveau token (5 s max)
			for ($i = 0; $i < 20; $i++) {
				usleep(250000);
				$new = $redis->get('twitch_token');
				if ($new && $new !== $old) {
					return $new;
				}
			}
			return $old ?: false;
		}

		// Credentials envoyés dans le corps, jamais dans l'URL
		list($code, $json) = $this->curl(
			'https://id.twitch.tv/oauth2/token',
			['Content-Type: application/x-www-form-urlencoded'],
			[
				'client_id'     => $this->id,
				'client_secret' => $this->secret,
				'grant_type'    => 'client_credentials',
			]
		);

		$token = false;
		if ($code === 200 && !empty($json['access_token'])) {
			$token = $json['access_token'];
			$ttl   = max(60, (int) ($json['expires_in'] ?? 3600) - 60);
			$redis->setex('twitch_token', $ttl, $token);
		}

		$redis->del('twitch_token:lock');
		return $token;
	}

	/**
	 * Appel Helix. Retourne le JSON décodé, ou false en cas d'échec.
	 * Retry automatique (1 fois) avec un nouveau token si Twitch répond 401.
	 */
	private function helix($path, $params = [], $retry = true) {
		$token = $this->get_token();
		if (!$token) {
			return false;
		}

		$url = 'https://api.twitch.tv/helix/' . $path;
		if ($params) {
			$url .= '?' . $this->query($params);
		}

		list($code, $json) = $this->curl($url, [
			'Authorization: Bearer ' . $token,
			'Client-Id: ' . $this->id,
		]);

		if ($code === 401 && $retry) {
			$this->get_token(true);
			return $this->helix($path, $params, false);
		}
		if ($code !== 200 || !is_array($json)) {
			return false;
		}
		return $json;
	}

	/* ------------------------------------------------------------------ */
	/* Streams (statut live)                                              */
	/* ------------------------------------------------------------------ */

	private function format_stream($s) {
		return [
			'live'      => true,
			'login'     => $s['user_login'],
			'name'      => $s['user_name'],
			'title'     => $s['title'],
			'game'      => $s['game_name'],
			'viewers'   => (int) $s['viewer_count'],
			'startedAt' => $s['started_at'],
			'language'  => $s['language'],
			'mature'    => (bool) $s['is_mature'],
			'thumbnail' => str_replace(['{width}', '{height}'], ['440', '248'], $s['thumbnail_url']),
		];
	}

	/**
	 * Statuts de plusieurs streamers (max 100 par appel Helix).
	 * Retourne [login => données | false en cas d'erreur API].
	 */
	public function get_streams($logins) {
		$redis   = __OmsyRedis;
		$result  = [];
		$missing = [];

		foreach (array_unique(array_map('strtolower', $logins)) as $login) {
			if (!$this->valid_login($login)) {
				continue;
			}
			$cached = $redis->get('stream:' . $login);
			if ($cached !== false) {
				$result[$login] = json_decode($cached, true);
			} else {
				$missing[] = $login;
			}
		}

		foreach (array_chunk($missing, 100) as $chunk) {
			$res = $this->helix('streams', ['user_login' => $chunk, 'first' => 100]);
			if ($res === false || !isset($res['data'])) {
				foreach ($chunk as $l) {
					$result[$l] = false;
				}
				continue;
			}
			$found = [];
			foreach ($res['data'] as $s) {
				if (($s['type'] ?? '') === 'live') {
					$found[strtolower($s['user_login'])] = $this->format_stream($s);
				}
			}
			foreach ($chunk as $l) {
				$data = $found[$l] ?? ['live' => false];
				// Les streams hors ligne sont mis en cache aussi
				$redis->setex('stream:' . $l, $this->ttl, json_encode($data));
				$result[$l] = $data;
			}
		}
		return $result;
	}

	public function get_stream($login) {
		$login = strtolower($login);
		$all = $this->get_streams([$login]);
		return $all[$login] ?? false;
	}

	/* ------------------------------------------------------------------ */
	/* Chaîne (profil + infos de chaîne)                                  */
	/* ------------------------------------------------------------------ */

	/**
	 * Infos publiques d'une chaîne (2 appels Helix : users + channels).
	 * Retourne un tableau, null si la chaîne n'existe pas, false si erreur API.
	 */
	public function get_channel($login) {
		$login = strtolower($login);
		if (!$this->valid_login($login)) {
			return null;
		}

		$redis  = __OmsyRedis;
		$key    = 'channel:' . $login;
		$cached = $redis->get($key);
		if ($cached !== false) {
			return json_decode($cached, true); // "null" => chaîne introuvable
		}

		// 1) Profil
		$users = $this->helix('users', ['login' => $login]);
		if ($users === false || !isset($users['data'])) {
			return false;
		}
		if (empty($users['data'])) {
			// Introuvable : mise en cache courte pour ne pas marteler l'API
			$redis->setex($key, 60, 'null');
			return null;
		}
		$u = $users['data'][0];

		// 2) Infos de chaîne (titre, jeu, tags, langue)
		$chan = $this->helix('channels', ['broadcaster_id' => $u['id']]);
		if ($chan === false || !isset($chan['data'])) {
			return false;
		}
		$c = $chan['data'][0] ?? [];

		$data = [
			'id'          => $u['id'],
			'login'       => $u['login'],
			'name'        => $u['display_name'],
			'description' => $u['description'],
			'avatar'      => $u['profile_image_url'],
			'banner'      => $u['offline_image_url'] ?: null,
			'type'        => $u['broadcaster_type'] ?: null, // partner | affiliate | null
			'createdAt'   => $u['created_at'],
			'title'       => $c['title'] ?? '',
			'game'        => $c['game_name'] ?? '',
			'gameId'      => $c['game_id'] ?? '',
			'tags'        => $c['tags'] ?? [],
			'language'    => $c['broadcaster_language'] ?? '',
			'url'         => 'https://www.twitch.tv/' . $u['login'],
		];

		$redis->setex($key, $this->ttl_channel, json_encode($data));
		return $data;
	}

	/* ------------------------------------------------------------------ */
	/* Vidéos (VOD)                                                       */
	/* ------------------------------------------------------------------ */

	/** Convertit une durée Twitch ("1h2m3s") en secondes. */
	private function duration_seconds($d) {
		if (!preg_match('/^(?:(\d+)h)?(?:(\d+)m)?(?:(\d+)s)?$/', (string) $d, $m)) {
			return 0;
		}
		return ((int) ($m[1] ?? 0)) * 3600 + ((int) ($m[2] ?? 0)) * 60 + (int) ($m[3] ?? 0);
	}

	/**
	 * Dernières vidéos d'une chaîne (1 à 10).
	 * Retourne un tableau (éventuellement vide), null si chaîne introuvable, false si erreur API.
	 */
	public function get_videos($login, $count = 4) {
		$login = strtolower($login);
		$count = max(1, min(10, (int) $count));

		$redis  = __OmsyRedis;
		$key    = 'videos:' . $login . ':' . $count;
		$cached = $redis->get($key);
		if ($cached !== false) {
			return json_decode($cached, true);
		}

		// L'ID utilisateur vient du cache de la chaîne (évite un appel)
		$channel = $this->get_channel($login);
		if (!is_array($channel)) {
			return $channel; // null ou false
		}

		$res = $this->helix('videos', ['user_id' => $channel['id'], 'first' => $count]);
		if ($res === false || !isset($res['data'])) {
			return false;
		}

		$videos = [];
		foreach ($res['data'] as $v) {
			$videos[] = [
				'id'              => $v['id'],
				'title'           => $v['title'],
				'url'             => $v['url'],
				// Vide tant que la VOD d'un live en cours n'est pas traitée
				'thumbnail'       => str_replace(['%{width}', '%{height}'], ['320', '180'], $v['thumbnail_url']) ?: null,
				'views'           => (int) $v['view_count'],
				'duration'        => $v['duration'],
				'durationSeconds' => $this->duration_seconds($v['duration']),
				'createdAt'       => $v['created_at'],
				'publishedAt'     => $v['published_at'],
				'type'            => $v['type'], // archive | highlight | upload
				'language'        => $v['language'],
			];
		}

		$redis->setex($key, $this->ttl_videos, json_encode($videos));
		return $videos;
	}
}

define('__Twitch', new Twitch());