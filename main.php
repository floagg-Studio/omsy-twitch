<?php
class Twitch {
	const API   = 'https://api.twitch.tv/helix';
	const OAUTH = 'https://id.twitch.tv/oauth2/token';

	private ?Redis $redis = null;

	function __construct() {
		define('__Twitch', $this);
	}

	private function cfg() {
		return __OmsyMain->__Applications->twitch; // ->id ->secret ->ttl (TTL cache streams, ex: 30)
	}

	/** Connexion Redis paresseuse (une seule fois par requête) */
	private function redis(): Redis {
		return __OmsyRedis;
	}

	function http(string $method, string $url, array $headers = [], ?string $body = null): array {
		$respHeaders = [];
		$ch = curl_init($url);
		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CUSTOMREQUEST  => $method,
			CURLOPT_HTTPHEADER     => $headers,
			CURLOPT_TIMEOUT        => 8,
			CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$respHeaders) {
				$p = explode(':', $h, 2);
				if (count($p) === 2) $respHeaders[strtolower(trim($p[0]))] = trim($p[1]);
				return strlen($h);
			},
		]);
		if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
		$res  = curl_exec($ch);
		$code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		return [$code, $res ? json_decode($res, true) : null, $respHeaders];
	}

	/** Appel à /oauth2/token (client_credentials) */
	function twitch_token_request(): array {
		return $this->http('POST', self::OAUTH, [
			'Content-Type: application/x-www-form-urlencoded',
		], http_build_query([
			'client_id'     => (String) $this->cfg()->id,
			'client_secret' => (String) $this->cfg()->secret,
			'grant_type'    => 'client_credentials',
		]));
	}

	/** Retourne un app access token valide (cache Redis + verrou anti-rafale) */
	function get_valid_token(bool $force = false): ?string {
		$r = __OmsyRedis;

		if (!$force && ($t = $r->get('twitch_token'))) return $t;

		// Un seul process renouvelle, les autres patientent
		if (!$r->set('twitch_token:lock', 1, ['nx', 'ex' => 10])) {
			usleep(300000);
			return $r->get('twitch_token') ?: null;
		}

		[$code, $data] = $this->twitch_token_request();
		if ($code !== 200 || empty($data['access_token'])) {
			$r->del('twitch_token:lock');
			return null;
		}

		// TTL = durée de vie - 60 s de marge
		$r->setex('twitch_token', max(60, (int) $data['expires_in'] - 60), $data['access_token']);
		$r->del('twitch_token:lock');
		return $data['access_token'];
	}

	/** Appel authentifié à Helix, avec retry automatique sur 401 */
	function api(string $endpoint, array $query = []): array {
		$url = self::API . $endpoint . ($query ? '?' . $this->build_query($query) : '');

		for ($try = 0; $try < 2; $try++) {
			$token = $this->get_valid_token($try === 1);
			if (!$token) return [500, 'token error', []];

			$res = $this->http('GET', $url, [
				'Client-Id: ' . $this->cfg()->id,
				'Authorization: Bearer ' . $token,
			]);

			if ($res[0] !== 401) return $res;
			$this->redis()->del('twitch_token'); // token révoqué : on force le renouvellement
		}
		return $res;
	}

	/** http_build_query qui répète les clés (user_login=a&user_login=b) au lieu de user_login[0]=a */
	private function build_query(array $query): string {
		$parts = [];
		foreach ($query as $k => $v) {
			foreach ((array) $v as $item) {
				$parts[] = urlencode($k) . '=' . urlencode((string) $item);
			}
		}
		return implode('&', $parts);
	}

	/** Valide un login Twitch (lettres, chiffres, underscore, 25 max) */
	function valid_login(string $login): bool {
		return (bool) preg_match('/^[a-z0-9_]{1,25}$/', $login);
	}

	/**
	 * Infos d'un stream. Retourne :
	 *   ['live' => false]  si hors ligne
	 *   ['live' => true, title, game, viewers, startedAt, thumbnail, ...]
	 *   null               en cas d'erreur API
	 */
	function get_stream(string $login): ?array {
		$login = strtolower($login);
		if (!$this->valid_login($login)) return null;

		$r   = $this->redis();
		$key = "stream:$login";

		if (($cached = $r->get($key)) !== false) {
			return json_decode($cached, true);
		}

		[$code, $data] = $this->api('/streams', ['user_login' => $login]);
		if ($code !== 200 || !isset($data['data'])) return null;

		$out = $this->format_stream($data['data'][0] ?? null);

		$ttl = (int) ($this->cfg()->ttl ?? 30);
		$r->setex($key, $ttl, json_encode($out)); // on cache aussi le "hors ligne"
		return $out;
	}

	/**
	 * Plusieurs streamers en un seul appel (max 100).
	 * Retourne [login => infos] ; seuls les streamers en live ont 'live' => true.
	 */
	function get_streams(array $logins): array {
		$logins = array_values(array_unique(array_filter(
			array_map('strtolower', $logins),
			fn($l) => $this->valid_login($l)
		)));
		if (!$logins) return [];

		$r   = $this->redis();
		$out = [];

		// 1. Ce qui est déjà en cache (un seul aller-retour Redis)
		$cached = $r->mGet(array_map(fn($l) => "stream:$l", $logins));
		$missing = [];
		foreach ($logins as $i => $l) {
			if ($cached[$i] !== false) $out[$l] = json_decode($cached[$i], true);
			else $missing[] = $l;
		}

		// 2. Le reste en un seul appel Twitch (par paquets de 100)
		$ttl = (int) ($this->cfg()->ttl ?? 30);
		foreach (array_chunk($missing, 100) as $chunk) {
			[$code, $data] = $this->api('/streams', ['user_login' => $chunk, 'first' => 100]);
			if ($code !== 200 || !isset($data['data'])) continue;

			$live = [];
			foreach ($data['data'] as $s) $live[strtolower($s['user_login'])] = $s;

			foreach ($chunk as $l) {
				$out[$l] = $this->format_stream($live[$l] ?? null);
				$r->setex("stream:$l", $ttl, json_encode($out[$l]));
			}
		}
		return $out;
	}

	private function format_stream(?array $s): array {
		if (!$s) return ['live' => false];
		return [
			'live'      => true,
			'login'     => $s['user_login'],
			'name'      => $s['user_name'],
			'title'     => $s['title'],
			'game'      => $s['game_name'],
			'viewers'   => $s['viewer_count'],
			'startedAt' => $s['started_at'],
			'language'  => $s['language'],
			'mature'    => $s['is_mature'],
			'thumbnail' => str_replace(['{width}', '{height}'], [440, 248], $s['thumbnail_url']),
		];
	}
}