# Installation (développement local)

Prérequis : PHP ≥ 8.3 (8.5 recommandé), Node 22+, Composer, Docker (pour PostgreSQL).

## Option a — `composer create-project` (dernière release publiée)

```bash
composer create-project hadrien-shifumi/taskr
cd taskr
php artisan taskr:install
```

L'assistant (lancé automatiquement par `create-project`) demande où tourne
la base de données (docker embarqué / dev local sur le port 5433 / PostgreSQL
managé externe), le fournisseur d'embeddings de la base de connaissance
(préréglages OpenAI, Ollama, Mistral, ou tout endpoint personnalisé
compatible OpenAI) et comment envoyer les mails sortants — reset de mot de
passe, invitations, digests (serveur SMTP, ou rester en mode « log » tant
qu'aucun n'est configuré), teste si vous le souhaitez la connexion à la base,
l'endpoint d'embeddings et l'envoi d'un mail de test, écrit le `.env` (sans
toucher aux clés qu'il ne gère pas), génère l'`APP_KEY`, puis propose les
migrations et le build frontend.
Il fixe `KNOWLEDGE_EMBEDDINGS_DIMENSIONS` **avant** la première migration,
comme l'exige la colonne pgvector. Relançable à tout moment
(`php artisan taskr:install`), il est idempotent ; sans terminal interactif,
il se replie sur les valeurs détectées dans le `.env`.

**Mettre à jour une installation `create-project`** : cette installation n'a
pas d'historique `.git` d'où faire un `git pull` (`create-project` télécharge
une archive de release, pas un clone). Lancez plutôt `php artisan
taskr:update` — il vérifie sur GitHub s'il existe une release plus récente,
la télécharge et l'applique sur place (chaque fichier suivi est écrasé ou
ajouté ; `.env`, les données de `storage/`, `vendor/` et `node_modules/` ne
font jamais partie de l'archive, donc ils restent intacts), puis propose de
lancer `composer install`, de reconstruire le frontend et de lancer les
migrations. Ajoutez `--check` pour seulement signaler si une mise à jour est
disponible, ou `--force` pour sauter toutes les confirmations (requis dans
un contexte non interactif, par exemple une tâche cron). Sauvegardez votre
base de données avant de le lancer — voir
[`self-hosting_FR.md`](self-hosting_FR.md) pour la procédure équivalente basée
sur `git pull` si vous avez cloné les sources à la place.

## Option b — depuis un clone des sources

```bash
cp .env.example .env         # puis décommentez DB_HOST=127.0.0.1 et DB_PORT=5433 (mode « host dev », voir .env.example)
docker compose up -d postgres  # PostgreSQL 18 + pgvector exposé sur le port 5433 (voir docker-compose.yml)
composer setup               # installe les dépendances, la clé d'app, les migrations, npm install, le build Vite
composer dev                 # démarre le serveur, la queue, les logs et Vite (php artisan dev)
```

L'application est alors servie sur http://localhost:8000. Pensez à définir
`APP_NAME=Taskr` dans votre `.env`. L'installation est **privée par défaut**
(`TASKR_INSTANCE_MODE=private`) : le premier compte créé depuis la page
d'inscription devient l'**administrateur de l'instance** ; les suivants
arrivent par invitation (voir
[`self-hosting_FR.md`](self-hosting_FR.md)).

Configuration notable (`.env`) :

- `DB_*` : PostgreSQL (port **5433** par défaut avec le fichier compose, pour que les commandes artisan locales tapent dans la même base que les conteneurs). L'extension **pgvector** est requise pour la recherche sémantique de la base de connaissance.
- `KNOWLEDGE_EMBEDDINGS_*` (optionnel) : n'importe quel endpoint
  d'embeddings compatible OpenAI (OpenAI, Ollama, vLLM, LM Studio,
  Mistral…) pour vectoriser les pages de connaissance. Quatre variables :
  `KNOWLEDGE_EMBEDDINGS_BASE_URL`, `KNOWLEDGE_EMBEDDINGS_API_KEY`,
  `KNOWLEDGE_EMBEDDINGS_MODEL` et `KNOWLEDGE_EMBEDDINGS_DIMENSIONS`
  (dimension renvoyée par le modèle, 1024 par défaut) — voir
  « [Choisir son propre fournisseur d'embeddings](#choisir-son-propre-fournisseur-dembeddings) » ci-dessous.
  Ces variables constituent le **défaut global de l'instance** : chaque
  propriétaire d'espace peut surcharger le fournisseur depuis les réglages
  de son espace (→ *Recherche sémantique*), à dimension identique.
- `KNOWLEDGE_VECTOR_DRIVER` (optionnel) : `auto` utilise pgvector sur
  PostgreSQL et, sur SQLite, sqlite-vec uniquement si l'extension, la table,
  ses colonnes et sa dimension sont compatibles. sqlite-vec nécessite
  **PHP ≥ 8.4** avec `Pdo\Sqlite::loadExtension()`. Sinon, `auto` journalise
  la cause et utilise le driver PHP sur les embeddings JSON ; en PHP 8.3,
  choisir explicitement `KNOWLEDGE_VECTOR_DRIVER=php`.
- `MAIL_*` (optionnel mais recommandé avant une exposition publique) :
  transport d'envoi (`MAIL_MAILER=smtp` plus `MAIL_HOST`/`MAIL_PORT`/
  `MAIL_USERNAME`/`MAIL_PASSWORD`) et identité d'expéditeur
  (`MAIL_FROM_ADDRESS`/`MAIL_FROM_NAME`). Par défaut `MAIL_MAILER=log` :
  les mails (reset de mot de passe, invitations, digests) sont écrits dans
  les logs plutôt que réellement délivrés. Géré par l'assistant
  `taskr:install` (option a, avec test d'envoi), à éditer manuellement sinon.
- `TASKR_INSTANCE_MODE` (optionnel) : mode d'instance — `private` (défaut)
  ou `public`. Privé : l'inscription publique ne sert qu'au tout premier
  compte, qui devient administrateur de l'instance, puis se ferme ; les
  comptes suivants arrivent par invitation et la création d'espaces de
  travail est réservée aux administrateurs d'instance. Public : tout le
  monde s'inscrit (avec un espace de travail). Une valeur inconnue ou vide
  ferme l'instance. À éditer manuellement dans le `.env`, puis
  `php artisan config:clear` si la config est en cache.

Un déploiement local « prod-like » est également possible (repasser en mode 1 :
recommenter `DB_HOST`/`DB_PORT` dans le `.env`) : `docker compose up -d`
démarre l'image publiée (application Octane/FrankenPHP sur
http://localhost:8080, worker de queue, PostgreSQL/pgvector) ; `docker
compose up -d --build` construit l'image localement pour tester vos propres
modifications.

## Choisir son propre fournisseur d'embeddings

La recherche sémantique de la base de connaissance fonctionne avec
n'importe quel endpoint d'embeddings compatible OpenAI. Renseignez quatre
variables dans le `.env` :

```bash
KNOWLEDGE_EMBEDDINGS_BASE_URL=    # ex. https://api.openai.com/v1
KNOWLEDGE_EMBEDDINGS_API_KEY=
KNOWLEDGE_EMBEDDINGS_MODEL=       # ex. text-embedding-3-small
KNOWLEDGE_EMBEDDINGS_DIMENSIONS=  # dimension renvoyée par le modèle (1024 par défaut)
```

Exemples de fournisseurs :

| Fournisseur        | Endpoint                  | Modèle                  | Dimensions       |
| ------------------ | ------------------------- | ---------------------- | ---------------- |
| OpenAI             | `https://api.openai.com/v1` | `text-embedding-3-small` | 1536           |
| Ollama             | `http://localhost:11434/v1` | `nomic-embed-text`     | 768              |
| vLLM / LM Studio   | `http://localhost:8000/v1`  | votre modèle local       | selon le modèle |
| Mistral            | `https://api.mistral.ai/v1` | `mistral-embed`        | 1024             |

> ⚠️ Fixez `KNOWLEDGE_EMBEDDINGS_DIMENSIONS` **avant** `php artisan migrate` :
> la colonne pgvector `vector(N)` et son index sont dimensionnés à partir de
> cette valeur au moment de la migration. Si la config est en cache, lancez
> `php artisan config:clear` avant de changer la valeur.

Un garde-fou intégré compare la dimension renvoyée par le fournisseur à
celle configurée : en cas d'écart, la vectorisation et la recherche échouent
avec un message explicite (ajuster `KNOWLEDGE_EMBEDDINGS_DIMENSIONS`) plutôt
qu'une erreur pgvector obscure. Sans configuration, la recherche sémantique
se désactive proprement — l'écriture et la navigation restent pleinement
utilisables.

**Fournisseurs par espace de travail.** Les variables `.env` ci-dessus
configurent le défaut global de l'instance. Chaque propriétaire d'espace
peut définir le fournisseur propre à son espace (endpoint, modèle, clé
d'API — chiffrée en base) depuis les réglages de l'espace, → *Réglages →
Recherche sémantique* : les recherches web, les agents IA et la
vectorisation des pages l'utilisent alors pour cet espace uniquement. La
sonde à l'enregistrement n'accepte qu'un fournisseur produisant des
vecteurs de la dimension de l'instance (`KNOWLEDGE_EMBEDDINGS_DIMENSIONS`) ;
l'option avancée « dimension demandée » couvre les modèles capables de
réduire leurs vecteurs (ex. `text-embedding-3-small` d'OpenAI demandé en
1024). Après un changement de fournisseur d'un espace, re-vectorisez-le
depuis la page de réglages ou avec
`php artisan knowledge:reembed --workspace={ulid_de_l_espace}`.

**Changer de modèle ou de dimension sur une instance existante**
(PostgreSQL + pgvector) :

1. `php artisan config:clear`, puis mettez à jour le `.env` (nouveaux
   `KNOWLEDGE_EMBEDDINGS_MODEL` et `KNOWLEDGE_EMBEDDINGS_DIMENSIONS`).
2. Sur la base de données, remplacez `N` par la nouvelle dimension et lancez :

   ```sql
   DROP INDEX knowledge_pages_embedding_ivfflat;
   UPDATE knowledge_pages SET embedding = NULL, embedded_at = NULL;
   ALTER TABLE knowledge_pages ALTER COLUMN embedding TYPE vector(N);
   CREATE INDEX knowledge_pages_embedding_ivfflat
       ON knowledge_pages USING ivfflat (embedding vector_cosine_ops);
   ```

3. Revectorisez toutes les pages : `php artisan knowledge:reembed`.

**SQLite + sqlite-vec** : la colonne JSON reste la source de vérité et la
table vec0 est un index secondaire reconstruisable, donc aucun
redimensionnement SQL n'est nécessaire :

1. `php artisan config:clear`, puis mettez à jour le `.env` (nouveaux
   `KNOWLEDGE_EMBEDDINGS_MODEL` et `KNOWLEDGE_EMBEDDINGS_DIMENSIONS`).
2. Swappez l'index et purgez les embeddings calculés à l'ancienne dimension :
   `php artisan knowledge:rebuild-vector-index --alter-dimensions`
   (sans le flag, un écart de dimension est refusé bruyamment, jamais appliqué
   silencieusement).
3. Revectorisez toutes les pages : `php artisan knowledge:reembed`.

**Reconstruction vs ré-vectorisation.** `knowledge:rebuild-vector-index` copie
les embeddings JSON stockés dans l'index vec0 — sans appel au fournisseur, sans
HTTP. La commande crée une table absente, purge les entrées orphelines et
accepte une option `--workspace` pour limiter le travail à un espace. Utilisez-la
après la restauration d'une base SQLite ou lorsque l'index a été perdu.
`knowledge:reembed` recalcule chaque vecteur via le fournisseur d'embeddings
(jobs en file) : utilisez-la après un changement de modèle, de fournisseur ou
de dimensions.
