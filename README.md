# omsy-twitch

Module **Twitch** pour la plateforme Omsy (floagg Studio) : savoir si un streamer est **en direct** et récupérer les infos de son stream (titre, jeu, viewers, miniature…) via l'API Helix, avec cache Redis pour économiser les appels.

![PHP](https://img.shields.io/badge/PHP-curl-777BB4?logo=php&logoColor=white)
![Twitch](https://img.shields.io/badge/Twitch-Helix%20API-9146FF?logo=twitch&logoColor=white)
![Redis](https://img.shields.io/badge/cache-Redis-DC382D?logo=redis&logoColor=white)

## Fonctionnalités

- Statut live / hors ligne d'un streamer
- Infos du stream : titre, jeu, viewers, début, langue, contenu mature, miniature
- **Un seul appel Twitch pour jusqu'à 100 streamers** (`get_streams`)
- Token applicatif (*client credentials*) mis en cache dans Redis, avec **verrou anti-rafale** : un seul processus le renouvelle
- Retry automatique si Twitch répond `401` (token révoqué)
- Cache des streams (y compris « hors ligne ») avec TTL configurable
- Validation stricte des logins (`[a-z0-9_]{1,25}`)

## Structure

```
omsy-twitch/
├── main.php            # Classe Twitch (auth, appels Helix, cache)
└── api/
    ├── prm.json        # Méthodes HTTP autorisées par route
    └── v1/stream.php   # Endpoint JSON : statut d'un streamer
```

## Prérequis

- PHP avec l'extension `curl`
- **Redis** (extension `phpredis`), exposé via `__OmsyRedis`
- Le noyau Omsy (`__OmsyMain`)
- Une application créée sur la [Twitch Developer Console](https://dev.twitch.tv/console)

## Configuration

Renseignez `__OmsyMain->__Applications->twitch` :

```xml
<applications>
	<twitch>
		<id>clientpublic</id>
		<secret>clientsecret</secret>
		<ttl>30</ttl>
	</twitch>
</applications>
```

| Clé      | Description                                        |
|----------|----------------------------------------------------|
| `id`     | Client ID de l'application                         |
| `secret` | Client Secret (à ne jamais exposer côté client)    |
| `ttl`    | Durée du cache des streams en secondes (défaut : `30`) |

Aucun scope ni connexion utilisateur n'est nécessaire : le module utilise un *app access token*.

## Utilisation

### Via l'API

```
POST v1/stream?user=<login_twitch>
```

Exemple de réponse, streamer en direct :

```json
{
  "live": true,
  "login": "streamer",
  "name": "Streamer",
  "title": "Titre du live",
  "game": "Nom du jeu",
  "viewers": 1234,
  "startedAt": "2026-01-01T18:00:00Z",
  "language": "fr",
  "mature": false,
  "thumbnail": "https://static-cdn.jtvnw.net/previews-ttv/live_user_streamer-440x248.jpg"
}
```

Streamer hors ligne : `{ "live": false }`

| Code | Réponse                           | Signification                    |
|------|-----------------------------------|----------------------------------|
| 400  | `Paramètre user invalide`         | Login absent ou mal formé        |
| 502  | `Erreur API Twitch`               | Échec de l'appel à Helix         |

### Via PHP

```php
// Un streamer
$stream = __Twitch->get_stream('streamer');

// Plusieurs streamers en un seul appel (max 100 par paquet)
$streams = __Twitch->get_streams(['streamer1', 'streamer2']);
```

## Fonctionnement du cache

| Clé Redis            | Contenu                           | Durée                       |
|----------------------|-----------------------------------|-----------------------------|
| `twitch_token`       | App access token                  | `expires_in` − 60 s         |
| `twitch_token:lock`  | Verrou de renouvellement          | 10 s                        |
| `stream:<login>`     | Infos du stream (ou hors ligne)   | `ttl` (30 s par défaut)     |

## Licence

© floagg Studio. Tous droits réservés, sauf mention contraire.