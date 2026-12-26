---
name: taskr-dev
description: Conventions et pièges de développement TaskR — TDD, vérification locale et CI, PHP/Laravel, SQLite, Inertia/Vite et revue des échecs. À charger pour toute implémentation, correction ou modification de workflow sur ce projet.
---

# TaskR — skill de développement

Ce skill complète `.ai/rules/index.md` et les règles de test du projet. Lire les règles correspondant aux fichiers modifiés avant d’écrire du code. Les commandes et les versions présentes dans le dépôt priment sur les habitudes d’un autre projet.

## 1. Commencer par le contrat du ticket

- Lire les critères d’acceptation et distinguer explicitement un livrable de **tests rouges demandés** d’une implémentation à terminer au vert.
- Ne jamais laisser des tests rouges en affirmant que c’est voulu sans trace dans le ticket ou la PR. Un ticket de caractérisation peut demander des rouges documentés ; une correction ou une fonctionnalité normale doit terminer au vert.
- Inspecter `git status`, la branche, les fichiers voisins et les tests existants avant toute modification. Préserver le travail non lié.

## 2. TDD : prouver l’état observé

1. Écrire le plan de tests à partir du ticket, pas de l’implémentation imaginée.
2. Écrire le test minimal et observer son échec pour la raison attendue.
3. Implémenter le minimum, puis relancer immédiatement le test couvert.
4. Refactorer seulement après un vert observé.
5. Ne jamais supprimer, désactiver ou affaiblir un test pour obtenir un vert. Ne jamais remplacer une commande de test par une commande qui réussit artificiellement.

Classer chaque échec avant de corriger :

- **rouge attendu** : prévu par le ticket, avec la cause et le ticket de correction associés ;
- **régression** : causée par le changement, à corriger dans le changement ;
- **échec préexistant** : à reproduire sur la base et à documenter précisément ;
- **environnement** : extension, build, service ou configuration manquant, à provisionner plutôt qu’à ignorer.

Ne pas utiliser « préexistant » ou « hors périmètre » pour excuser un contrôle que le changement vient d’introduire. Si une PR ajoute un job de lint ou de test, ce job doit être vert ou faire l’objet d’une exemption explicite acceptée.

## 3. Vérification locale obligatoire

Après une modification PHP dans `app/`, `tests/`, `database/`, `routes/`, `bootstrap/` ou `config/` :

```bash
composer lint
```

PHPStan doit être vert. Ne jamais masquer une erreur avec `@phpstan-ignore`, un `@var` inline, un cast, un `assert` ou un élargissement de type. Corriger la cause.

Pour les tests :

```bash
# Périmètre le plus étroit qui couvre le changement
php vendor/bin/pest chemin/vers/LeTest.php

# Suite Unit + Feature avant de terminer
composer test
```

Pour les changements qui touchent les vues, Inertia ou le frontend :

```bash
npm ci --ignore-scripts
npm run build
composer test
```

Le build Vite est un prérequis des tests qui rendent des vues : sans `public/build/manifest.json`, les échecs peuvent être des erreurs d’environnement et non des régressions métier. Réserver `composer test:e2e` au contrôle Browser final et `composer test:pgsql` aux changements qui concernent PostgreSQL/pgvector.

Ne jamais annoncer « vert » sans avoir observé la commande et son nombre de tests exécutés.

## 4. Ne jamais pousser un workflow CI non validé

Avant de modifier `.github/workflows/` :

- exécuter localement chaque étape nouvelle ou modifiée lorsque c’est possible ;
- vérifier les URL externes avec `curl` au lieu de deviner le nom d’un asset ;
- pour un binaire téléchargeable, vérifier la version, l’archive, le checksum publié et le contenu extrait ;
- tester les appels PHP spécifiques à la version installée, pas seulement la syntaxe ;
- vérifier que les prérequis de build et les variables d’environnement sont présents dans le job.

Une CI qui échoue pour une URL 404, une API PHP incorrecte ou un build absent est un défaut de préparation, pas une information utile sur le code.

## 5. SQLite et sqlite-vec

- Les tests sqlite-vec doivent utiliser une vraie extension provisionnée via `SQLITE_VEC_EXTENSION` ; ne jamais ignorer silencieusement son absence.
- En PHP 8.4, obtenir la connexion avec `PDO::connect('sqlite::memory:')`. Ne pas utiliser `new Pdo\Sqlite(':memory:')` : le DSN et l’enregistrement du driver peuvent échouer selon le build PHP.
- Vérifier le chargement par une requête réelle, par exemple `SELECT vec_version()`, avant de conclure que l’extension est disponible.
- Conserver la distinction entre extension chargée, table vec0 présente et dimension compatible. Ces trois états ne sont pas interchangeables.

## 6. Inertia, Vite et sensibilité à la casse

- Les pages du projet sont dans `resources/js/Pages` avec un `P` majuscule. Conserver `config/inertia.php` aligné sur ce chemin ; ne pas revenir au défaut `js/pages`.
- Sur Linux et en CI, les chemins sont sensibles à la casse. Un développement sur macOS ou Windows peut masquer ce type de casse.
- Ne pas désactiver `inertia.testing.ensure_pages_exist` pour faire passer des tests. Vérifier le chemin réel du composant et la configuration du view-finder.
- Si une erreur mentionne le manifest Vite, builder les assets avant de diagnostiquer le composant ou le test.

## 7. Définition de « terminé »

Avant de livrer :

- [ ] les règles `.ai/rules` applicables ont été lues ;
- [ ] le périmètre le plus étroit et les suites pertinentes ont été exécutés et observés ;
- [ ] `composer lint` est vert pour tout changement PHP ;
- [ ] les assets frontend ont été générés lorsque les tests en ont besoin ;
- [ ] les étapes CI nouvelles ont été validées localement ou leur limitation est explicitement documentée ;
- [ ] chaque échec restant est classé et relié à une cause, un ticket ou une exemption acceptée ;
- [ ] aucun test n’a été affaibli ou ignoré silencieusement, aucun secret ou artefact local commité.

## Pièges déjà rencontrés sur TaskR

Ne pas reproduire ces erreurs :

- supposer qu’une release GitHub expose un binaire nu alors qu’elle publie une archive versionnée ;
- écrire `new Pdo\Sqlite()` au lieu de `PDO::connect()` ;
- ajouter un job PHPStan sans corriger les erreurs qu’il révèle ;
- oublier `npm run build` avant les tests de vues ;
- chercher `resources/js/pages` alors que le projet utilise `resources/js/Pages` ;
- confondre des tests rouges explicitement demandés par un ticket avec une implémentation terminée.
